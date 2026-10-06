#!/bin/bash
# Container start-up (Render).
#
# Without DB_HOST the app brings its own database: MariaDB runs inside this container and is filled from the demo
# seed on every start. Render's free disk is wiped on each restart anyway, so the demo always begins from the same
# state. The web server starts FIRST (so Render sees the port open and the site goes live straight away) while the
# database loads in the background; until it is ready the app shows database errors for a short while.
# Set DB_HOST (+ DB_PORT, DB_NAME, DB_USER, DB_PASS) to use an external database instead; nothing here runs then.
#
# This script only starts mariadbd. The account the app uses is created by the server itself at start-up
# (--init-file), and docker/bringup.php (PDO over TCP, the same path the app uses) waits for the server, loads the
# seed, sets the demo password and reports progress.
set -eEu

DATADIR="${MARIADB_DATADIR:-/var/lib/mysql}"
RUNDIR="${MARIADB_RUNDIR:-/run/mysqld}"
READY="${FFMS_READY_FILE:-/tmp/ffms-db-ready}"
INITFILE="${FFMS_INIT_FILE:-/tmp/ffms-init.sql}"
BOOTLOG="${FFMS_BOOT_LOG:-/tmp/ffms-boot.log}"
BRINGUP="${FFMS_BRINGUP:-/opt/ffms/bringup.php}"
DBPORT="${FFMS_DB_PORT:-3306}"

rand() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }

T0="$(date +%s)"
export FFMS_T0="$T0"
log() { echo "[ffms +$(( $(date +%s) - T0 ))s] $*"; }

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

# Start mariadbd with the given extra options, then let bringup.php wait for it and fill it.
# Returns bringup.php's status: 0 = ready, 10 = server died or never usable (retry), anything else = loading failed.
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
    code=0
    php "$BRINGUP" "$DBPID" || code=$?
    if [ "$code" -eq 10 ]; then
        # Say how the server ended (137 = killed, usually out of memory; 139 = crashed), then make sure it is gone.
        if kill -0 "$DBPID" 2> /dev/null; then
            echo "[ffms] MariaDB ($label) is still running but not usable; stopping it" >&2
            kill "$DBPID" 2> /dev/null || true
        fi
        st=0; wait "$DBPID" 2> /dev/null || st=$?
        echo "[ffms] MariaDB ($label) ended with status $st" >&2
    fi
    return "$code"
}

# Runs in the background while the web server starts. Needs $DBPASS (the app's database password).
bringup_db() {
    mkdir -p "$RUNDIR"
    chown mysql:mysql "$RUNDIR"
    [ -d "$DATADIR/mysql" ] || mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db > /dev/null

    # Attempt 1: the data directory the package created, modest memory (512 MB has to hold Apache, PHP and this).
    rc=0
    start_db "attempt 1" --innodb-buffer-pool-size=32M --loose-innodb-buffer-pool-size-max=64M \
        --innodb-log-buffer-size=2M --key-buffer-size=8M --aria-pagecache-buffer-size=8M || rc=$?
    if [ "$rc" -eq 10 ]; then
        diag
        # Attempt 2: throw that directory away and build a minimal one (small redo log, tiny caches).
        log "retrying from a fresh, minimal data directory"
        rm -rf "${DATADIR:?}"/* "${DATADIR:?}"/.[!.]* 2> /dev/null || true
        mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db --skip-name-resolve \
            --innodb-use-native-aio=0 --innodb-flush-method=nosync --innodb-doublewrite=0 \
            --innodb-log-file-size=8M --innodb-buffer-pool-size=16M > /dev/null
        rc=0
        start_db "attempt 2" --innodb-buffer-pool-size=16M --loose-innodb-buffer-pool-size-max=32M \
            --innodb-log-file-size=8M --innodb-log-buffer-size=1M --key-buffer-size=2M --aria-pagecache-buffer-size=2M \
            --skip-innodb-adaptive-hash-index || rc=$?
        [ "$rc" -eq 10 ] && diag
    fi
    rm -f "$INITFILE"
    if [ "$rc" -ne 0 ]; then
        echo "[ffms] The built-in database could not be prepared (status $rc). Set DB_HOST/DB_NAME/DB_USER/DB_PASS to use an external database." >&2
        exit 1
    fi
}

# Sign-in tokens need one secret shared by every Apache worker. Render's Blueprint generates JWT_SECRET; a service
# created by hand may not have it, and without it each request would invent its own secret and reject the last one's token.
if [ -z "${JWT_SECRET:-}" ]; then
    if [ -n "${DB_HOST:-}" ] && [ -n "${DB_PASS:-}" ]; then
        # An external database keeps its data across restarts, so keep people signed in too: derive the secret from the
        # database password (the same value config.php falls back to), so it is identical on every start.
        export JWT_SECRET="$(printf 'ffms-jwt|%s' "$DB_PASS" | sha256sum | cut -d' ' -f1)"
        log "JWT_SECRET is not set: derived a stable one from DB_PASS (sign-ins survive restarts)"
    else
        export JWT_SECRET="$(rand 32)"
        log "JWT_SECRET is not set: generated one for this container (everyone is signed out when the container restarts)"
    fi
fi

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
