#!/bin/bash
# Container start-up (Render).
#
# Without DB_HOST the app brings its own database: MariaDB runs inside this container and is filled from the demo
# seed on every start. Render's free disk is wiped on each restart anyway, so the demo always begins from the same
# state. Set DB_HOST (+ DB_PORT, DB_NAME, DB_USER, DB_PASS) to use an external database instead; nothing here runs then.
set -eu

DATADIR="${MARIADB_DATADIR:-/var/lib/mysql}"
RUNDIR="${MARIADB_RUNDIR:-/run/mysqld}"
SEEDDIR="${FFMS_SEED_DIR:-/opt/ffms}"

rand() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }

# What the container looks like, printed when MariaDB will not start so the Render log says why.
diag() {
    {
        echo "[ffms] --- diagnostics ---"
        uname -a
        echo "memory limit: $(cat /sys/fs/cgroup/memory.max 2> /dev/null || cat /sys/fs/cgroup/memory/memory.limit_in_bytes 2> /dev/null || echo unknown)"
        grep -E 'MemTotal|MemAvailable' /proc/meminfo || true
        ulimit -a || true
        ls -la "$DATADIR" 2>&1 | head -15
        echo "[ffms] --- end diagnostics ---"
    } >&2
}

# Start mariadbd with the given extra options and wait until it answers. Returns 1 if it dies or never answers.
# innodb_use_native_aio=0 keeps InnoDB off io_uring/libaio, which sandboxed container runtimes often refuse.
start_db() {
    label="$1"; shift
    echo "[ffms] starting MariaDB ($label)"
    mariadbd --user=mysql --datadir="$DATADIR" --bind-address=127.0.0.1 --skip-name-resolve \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci \
        --max-connections=40 --performance-schema=OFF --loose-innodb-snapshot-isolation=OFF \
        --innodb-use-native-aio=0 --innodb-flush-method=fsync "$@" &
    DBPID=$!
    tries=0
    until mariadb-admin ping --silent > /dev/null 2>&1; do
        if ! kill -0 "$DBPID" 2> /dev/null; then
            code=0; wait "$DBPID" 2> /dev/null || code=$?
            echo "[ffms] MariaDB ($label) exited with status $code (137 = killed, usually out of memory; 139 = crashed)" >&2
            return 1
        fi
        tries=$((tries + 1))
        if [ "$tries" -gt 90 ]; then
            echo "[ffms] MariaDB ($label) was not ready after 90 s" >&2
            kill "$DBPID" 2> /dev/null || true
            return 1
        fi
        sleep 1
    done
    return 0
}

if [ -z "${DB_HOST:-}" ]; then
    echo "[ffms] DB_HOST not set: starting the built-in MariaDB and loading the demo data"

    mkdir -p "$RUNDIR"
    chown mysql:mysql "$RUNDIR"
    [ -d "$DATADIR/mysql" ] || mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db > /dev/null

    # Attempt 1: the data directory the package created, modest memory (512 MB has to hold Apache, PHP and this).
    if ! start_db "attempt 1" --innodb-buffer-pool-size=32M --loose-innodb-buffer-pool-size-max=64M \
            --innodb-log-buffer-size=2M --key-buffer-size=8M --aria-pagecache-buffer-size=8M; then
        diag
        # Attempt 2: throw that directory away and build a minimal one (small redo log, tiny caches).
        echo "[ffms] retrying from a fresh, minimal data directory"
        rm -rf "${DATADIR:?}"/* "${DATADIR:?}"/.[!.]* 2> /dev/null || true
        mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db --skip-name-resolve \
            --innodb-use-native-aio=0 --innodb-log-file-size=8M --innodb-buffer-pool-size=16M > /dev/null
        if ! start_db "attempt 2" --innodb-buffer-pool-size=16M --loose-innodb-buffer-pool-size-max=32M \
                --innodb-log-file-size=8M --innodb-log-buffer-size=1M --key-buffer-size=2M --aria-pagecache-buffer-size=2M \
                --skip-innodb-adaptive-hash-index; then
            diag
            echo "[ffms] The built-in database could not start. Set DB_HOST/DB_NAME/DB_USER/DB_PASS to use an external database." >&2
            exit 1
        fi
    fi

    # The app's own database account gets a random password that only this container knows.
    DBPASS="$(rand 18)"
    mariadb <<SQL
DROP DATABASE IF EXISTS ffms;
CREATE DATABASE ffms CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS 'ffms'@'127.0.0.1' IDENTIFIED BY '$DBPASS';
ALTER USER 'ffms'@'127.0.0.1' IDENTIFIED BY '$DBPASS';
GRANT ALL PRIVILEGES ON ffms.* TO 'ffms'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    mariadb --default-character-set=utf8mb4 ffms < "$SEEDDIR/deploy_all.sql"
    mariadb --default-character-set=utf8mb4 ffms < "$SEEDDIR/demo_seed.sql"

    # Every demo account signs in with DEMO_PASSWORD (set it in the Render dashboard). The seed holds no real hashes.
    PW="${DEMO_PASSWORD:-}"
    if [ "${#PW}" -lt 8 ] || ! printf '%s' "$PW" | grep -q '[0-9]'; then
        [ -z "$PW" ] || echo "[ffms] DEMO_PASSWORD needs at least 8 characters and a digit; using a generated one instead" >&2
        PW="$(rand 6)x7"
        echo "[ffms] Demo password for every demo account (valid until the next restart): $PW"
    fi
    HASH="$(DEMO_PASSWORD="$PW" php -r 'echo password_hash(getenv("DEMO_PASSWORD"), PASSWORD_BCRYPT);')"
    mariadb ffms -e "UPDATE users SET password_hash = '$HASH'"

    export DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=ffms DB_USER=ffms DB_PASS="$DBPASS"
    echo "[ffms] Demo database ready: $(mariadb -N ffms -e 'SELECT COUNT(*) FROM users') accounts, $(mariadb -N ffms -e 'SELECT COUNT(*) FROM farms') farms"
fi

exec "$@"
