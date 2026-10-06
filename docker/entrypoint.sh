#!/bin/bash
# Container start-up (Render).
#
# Without DB_HOST the app brings its own database: MariaDB runs inside this container and is filled from the demo
# seed on every start. Render's free disk is wiped on each restart anyway, so the demo always begins from the same
# state. The web server starts FIRST (so Render sees the port open and the site goes live straight away) while the
# database loads in the background; until it is ready the app shows database errors for a short while.
# Set DB_HOST (+ DB_PORT, DB_NAME, DB_USER, DB_PASS) to use an external database instead; nothing here runs then.
#
# Every database call goes over TCP (127.0.0.1) as the app's own account, with a hard timeout: a call that hangs
# turns into a logged error instead of a silent stall. The account is created by the server itself at start-up
# (--init-file), so nothing has to log in to set it up.
set -eEu

DATADIR="${MARIADB_DATADIR:-/var/lib/mysql}"
RUNDIR="${MARIADB_RUNDIR:-/run/mysqld}"
SEEDDIR="${FFMS_SEED_DIR:-/opt/ffms}"
READY="${FFMS_READY_FILE:-/tmp/ffms-db-ready}"
INITFILE="${FFMS_INIT_FILE:-/tmp/ffms-init.sql}"
BOOTLOG="${FFMS_BOOT_LOG:-/tmp/ffms-boot.log}"
DBPORT="${FFMS_DB_PORT:-3306}"

rand() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }

T0="$(date +%s)"
log() { echo "[ffms +$(( $(date +%s) - T0 ))s] $*"; }

# The mariadb client as the app's account over TCP; never waits longer than $DBQ_TIMEOUT s (default 10 min).
dbq() { MYSQL_PWD="$DBPASS" timeout "${DBQ_TIMEOUT:-600}" mariadb --protocol=tcp -h127.0.0.1 -P"$DBPORT" -uffms --connect-timeout=10 "$@"; }

# What the container looks like, printed when MariaDB will not start so the Render log says why.
diag() {
    {
        echo "[ffms] --- diagnostics ---"
        uname -a
        echo "memory limit: $(cat /sys/fs/cgroup/memory.max 2> /dev/null || cat /sys/fs/cgroup/memory/memory.limit_in_bytes 2> /dev/null || echo unknown)"
        grep -E 'MemTotal|MemAvailable' /proc/meminfo || true
        ulimit -a || true
        ls -la "$DATADIR" "$RUNDIR" 2>&1 | head -25
        echo "[ffms] --- end diagnostics ---"
    } >&2
}

# SQL the server runs itself at start-up: a clean `ffms` database and the app's account, reachable over TCP only.
write_init_file() {
    {
        echo "DROP DATABASE IF EXISTS ffms;"
        echo "CREATE DATABASE ffms CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
        echo "CREATE USER IF NOT EXISTS 'ffms'@'127.0.0.1' IDENTIFIED BY '$DBPASS';"
        echo "ALTER USER 'ffms'@'127.0.0.1' IDENTIFIED BY '$DBPASS';"
        echo "GRANT ALL PRIVILEGES ON ffms.* TO 'ffms'@'127.0.0.1';"
    } > "$INITFILE"
    chmod 640 "$INITFILE"
    chown root:mysql "$INITFILE" 2> /dev/null || chmod 644 "$INITFILE"
}

# Start mariadbd with the given extra options and wait until the app's account can run a query.
# Returns 1 if it dies or never answers.
# innodb_use_native_aio=0 keeps InnoDB off io_uring/libaio, which sandboxed container runtimes often refuse.
# The data is rebuilt from the seed on every start, so durability is worthless here: no fsync, no doublewrite, no
# per-commit log flush. That makes loading the seed fast even on a disk where fsync is very slow.
start_db() {
    label="$1"; shift
    log "starting MariaDB ($label)"
    write_init_file
    mariadbd --user=mysql --datadir="$DATADIR" --bind-address=127.0.0.1 --port="$DBPORT" --skip-name-resolve \
        --init-file="$INITFILE" \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci \
        --max-connections=40 --performance-schema=OFF --loose-innodb-snapshot-isolation=OFF --loose-log-warnings=1 \
        --innodb-use-native-aio=0 --innodb-flush-method=nosync --innodb-flush-log-at-trx-commit=0 \
        --innodb-doublewrite=0 "$@" &
    DBPID=$!
    tries=0
    lasterr=""
    until lasterr="$(DBQ_TIMEOUT=15 dbq -N -e 'SELECT 1' 2>&1)"; do
        if ! kill -0 "$DBPID" 2> /dev/null; then
            code=0; wait "$DBPID" 2> /dev/null || code=$?
            echo "[ffms] MariaDB ($label) exited with status $code (137 = killed, usually out of memory; 139 = crashed)" >&2
            return 1
        fi
        tries=$((tries + 1))
        # Show the first few errors straight away, then every 10th, so a rejected login is visible within seconds.
        if [ "$tries" -le 3 ] || [ $((tries % 10)) -eq 0 ]; then
            log "  ...waiting for MariaDB ($label), try $tries: $(printf '%s' "$lasterr" | head -c 200)"
        fi
        # Is anything answering on the port at all? A MariaDB server sends a greeting that contains its version.
        if [ "$tries" -eq 5 ]; then
            log "  probe of 127.0.0.1:$DBPORT: $(timeout 5 bash -c "exec 3<>/dev/tcp/127.0.0.1/$DBPORT && head -c 70 <&3" 2>&1 | tr -c '[:print:]' '.')"
        fi
        if [ "$tries" -gt 90 ]; then
            echo "[ffms] MariaDB ($label) was not usable after 90 s; last error: $lasterr" >&2
            kill "$DBPID" 2> /dev/null || true
            return 1
        fi
        sleep 1
    done
    log "MariaDB ($label) is accepting connections"
    return 0
}

# Load a .sql file and say every 10 s that it is still going (and how many tables exist so far), so a slow disk is
# visible in the log instead of looking like a hang.
load_sql() {
    log "loading $(basename "$1")"
    dbq --default-character-set=utf8mb4 ffms < "$1" &
    loader=$!
    waited=0
    while kill -0 "$loader" 2> /dev/null; do
        sleep 1
        waited=$((waited + 1))
        if [ $((waited % 10)) -eq 0 ] && kill -0 "$loader" 2> /dev/null; then
            log "  ...still loading $(basename "$1"): $(DBQ_TIMEOUT=15 dbq -N ffms -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'ffms'" 2> /dev/null || echo '?') tables so far"
        fi
    done
    wait "$loader"
    log "loaded $(basename "$1")"
}

# Runs in the background while the web server starts. Needs $DBPASS (the app's database password).
bringup_db() {
    mkdir -p "$RUNDIR"
    chown mysql:mysql "$RUNDIR"
    [ -d "$DATADIR/mysql" ] || mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db > /dev/null

    # Attempt 1: the data directory the package created, modest memory (512 MB has to hold Apache, PHP and this).
    if ! start_db "attempt 1" --innodb-buffer-pool-size=32M --loose-innodb-buffer-pool-size-max=64M \
            --innodb-log-buffer-size=2M --key-buffer-size=8M --aria-pagecache-buffer-size=8M; then
        diag
        # Attempt 2: throw that directory away and build a minimal one (small redo log, tiny caches).
        log "retrying from a fresh, minimal data directory"
        rm -rf "${DATADIR:?}"/* "${DATADIR:?}"/.[!.]* 2> /dev/null || true
        mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db --skip-name-resolve \
            --innodb-use-native-aio=0 --innodb-flush-method=nosync --innodb-doublewrite=0 \
            --innodb-log-file-size=8M --innodb-buffer-pool-size=16M > /dev/null
        if ! start_db "attempt 2" --innodb-buffer-pool-size=16M --loose-innodb-buffer-pool-size-max=32M \
                --innodb-log-file-size=8M --innodb-log-buffer-size=1M --key-buffer-size=2M --aria-pagecache-buffer-size=2M \
                --skip-innodb-adaptive-hash-index; then
            diag
            echo "[ffms] The built-in database could not start. Set DB_HOST/DB_NAME/DB_USER/DB_PASS to use an external database." >&2
            exit 1
        fi
    fi
    rm -f "$INITFILE"

    load_sql "$SEEDDIR/deploy_all.sql"
    load_sql "$SEEDDIR/demo_seed.sql"

    # Every demo account signs in with DEMO_PASSWORD (set it in the Render dashboard). The seed holds no real hashes.
    PW="${DEMO_PASSWORD:-}"
    if [ "${#PW}" -lt 8 ] || ! printf '%s' "$PW" | grep -q '[0-9]'; then
        [ -z "$PW" ] || echo "[ffms] DEMO_PASSWORD needs at least 8 characters and a digit; using a generated one instead" >&2
        PW="$(rand 6)x7"
        echo "[ffms] Demo password for every demo account (valid until the next restart): $PW"
    fi
    log "setting the demo password"
    HASH="$(DEMO_PASSWORD="$PW" php -r 'echo password_hash(getenv("DEMO_PASSWORD"), PASSWORD_BCRYPT);')"
    dbq ffms -e "UPDATE users SET password_hash = '$HASH'"

    : > "$READY"
    log "Demo database ready: $(dbq -N ffms -e 'SELECT COUNT(*) FROM users') accounts, $(dbq -N ffms -e 'SELECT COUNT(*) FROM farms') farms. You can sign in now."
}

if [ -z "${DB_HOST:-}" ]; then
    rm -f "$READY"
    DBPASS="$(rand 18)"
    export DB_HOST=127.0.0.1 DB_PORT="$DBPORT" DB_NAME=ffms DB_USER=ffms DB_PASS="$DBPASS"
    : > "$BOOTLOG"
    log "DB_HOST not set: the built-in MariaDB loads in the background while the web server starts" | tee -a "$BOOTLOG"
    # Everything the database start-up prints also goes to $BOOTLOG, which healthz.php?log=1 can show.
    (
        trap 'log "ERROR: the built-in database failed at line $LINENO of entrypoint.sh (the site will show database errors)" >&2' ERR
        bringup_db
    ) > >(tee -a "$BOOTLOG") 2>&1 &
fi

log "starting the web server"
exec "$@"
