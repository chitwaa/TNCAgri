#!/bin/sh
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

if [ -z "${DB_HOST:-}" ]; then
    echo "[ffms] DB_HOST not set: starting the built-in MariaDB and loading the demo data"

    mkdir -p "$RUNDIR"
    chown mysql:mysql "$RUNDIR"
    [ -d "$DATADIR/mysql" ] || mariadb-install-db --user=mysql --datadir="$DATADIR" --skip-test-db > /dev/null

    # Small memory footprint: Render's free instance has 512 MB for Apache, PHP and this database together.
    mariadbd --user=mysql --datadir="$DATADIR" --bind-address=127.0.0.1 --skip-name-resolve \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci \
        --innodb-buffer-pool-size=48M --max-connections=60 --performance-schema=OFF \
        --loose-innodb-snapshot-isolation=OFF &
    DBPID=$!

    tries=0
    until mariadb-admin ping --silent > /dev/null 2>&1; do
        kill -0 "$DBPID" 2> /dev/null || { echo "[ffms] MariaDB stopped unexpectedly" >&2; exit 1; }
        tries=$((tries + 1))
        [ "$tries" -le 90 ] || { echo "[ffms] MariaDB was not ready after 90 s" >&2; exit 1; }
        sleep 1
    done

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
