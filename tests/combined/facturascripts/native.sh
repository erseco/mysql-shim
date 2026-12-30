#!/usr/bin/env bash
# The control of the Playground runs: the same FacturaScripts core on PHP-FPM with a real
# MySQL 8.4, in two containers that hold nothing worth keeping. One stack at a time, and a new
# one for every run: a run starts from a server that was never set up.
#
#   native.sh up          a network, MySQL on 127.0.0.1:33385 (its data in memory) and the
#                         application on 127.0.0.1:8389, both capped at 1 GB
#   native.sh down        removes the three
#   native.sh sql         runs the statements of the standard input on the database
#   native.sh core <host checkout> <output json>
#                         a new stack, core-flows.mjs on Chromium, and the stack is removed
#   native.sh plugins <host checkout> <zip dir> <output dir> <Plugin>...
#                         for each plugin a new stack and run-plugins.mjs on Chromium
#   native.sh log on|off  the general log of MySQL, in a table (mysql.general_log)
#   native.sh log read    the statements logged so far, one per line, in order
#
# Then, with FS_NATIVE=b8-fs-app, the runners of this directory drive that server:
#
#   FS_NATIVE=b8-fs-app node core-flows.mjs <host checkout> http://127.0.0.1:8389 native <output json>
#
# The host checkout is only read: the Playground's own wizard and blueprint installer set the
# new server up (see native.mjs). User root with password x is a placeholder: MySQL listens
# on loopback only and the data is made up. The application's container resolves no name
# outside its network (--dns 127.0.0.1), so FacturaScripts reaches no remote service.
set -euo pipefail
NET=b8-fs-net DB=b8-fs-mysql APP=b8-fs-app
HERE=$(cd "$(dirname "$0")" && pwd)
BASE=http://127.0.0.1:8389
IMAGE=${FS_IMAGE:-erseco/alpine-facturascripts:main}
client() { docker exec -i "$DB" mysql -uroot -px --default-character-set=utf8mb4 "$@" 2> >(grep -v "Using a password" >&2); }

case "${1:-}" in
  up)
    docker network create "$NET" > /dev/null
    docker run -d --name "$DB" --network "$NET" --memory 1g --tmpfs /var/lib/mysql:rw,size=768m \
      -p 127.0.0.1:33385:3306 -e MYSQL_ROOT_PASSWORD=x -e MYSQL_DATABASE=facturascripts -e TZ=Europe/Madrid \
      mysql:8.4 --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_520_ci --skip-log-bin > /dev/null
    # The constants that the Playground writes in its config.php and the image does not.
    # FS_FOLDER is for the set-up scripts, which do not start from index.php.
    extra="defined('FS_FOLDER') || define('FS_FOLDER', '/var/www/html'); define('FS_SESSION_TIMEOUT', 86400); define('FS_DISABLE_ADDONS_UPDATE', true); define('FS_DISABLE_CORE_UPDATE', true);"
    docker run -d --name "$APP" --network "$NET" --dns 127.0.0.1 --memory 1g -p 127.0.0.1:8389:8080 \
      -e DB_HOST="$DB" -e DB_PORT=3306 -e DB_NAME=facturascripts -e DB_USER=root -e DB_PASSWORD=x \
      -e FS_LANG=es_ES -e FS_TIMEZONE=Europe/Madrid -e date_timezone=Europe/Madrid -e client_max_body_size=64M \
      -e POST_CONFIGURE_COMMANDS="echo \"$extra\" >> /var/www/html/config.php" "$IMAGE" > /dev/null
    for _ in $(seq 1 120); do
      curl -s -o /dev/null http://127.0.0.1:8389/ && { echo "native: the application answers on http://127.0.0.1:8389"; exit 0; }
      sleep 1
    done
    echo "native: the application did not answer in 120 s" >&2
    docker logs --tail 30 "$APP" >&2
    exit 1
    ;;
  down)
    docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true
    docker network rm "$NET" > /dev/null 2>&1 || true
    ;;
  sql)
    client facturascripts
    ;;
  core)
    bash "$0" down
    bash "$0" up
    FS_NATIVE=$APP node "$HERE/core-flows.mjs" "$2" "$BASE" native "$3" chromium || true
    bash "$0" down
    ;;
  plugins)
    host=$2 zips=$3 out=$4
    shift 4
    mkdir -p "$out"
    for name in "$@"; do
      bash "$0" down
      bash "$0" up > /dev/null
      FS_NATIVE=$APP node "$HERE/run-plugins.mjs" "$host" "$BASE" native "$HERE/plugins.json" "$zips" "$out" "$name" chromium 2>> "$out.log" | tail -1 || true
    done
    bash "$0" down
    ;;
  log)
    case "${2:-}" in
      on) echo "SET GLOBAL log_output = 'TABLE'; TRUNCATE mysql.general_log; SET GLOBAL general_log = 1;" | client ;;
      off) echo "SET GLOBAL general_log = 0;" | client ;;
      read) echo "SELECT thread_id, command_type, REPLACE(REPLACE(CONVERT(argument USING utf8mb4), '\n', ' '), '\t', ' ') FROM mysql.general_log;" | client --batch --raw --skip-column-names ;;
      *) echo "usage: native.sh log on|off|read" >&2; exit 2 ;;
    esac
    ;;
  *)
    sed -n '2,24p' "$0" >&2
    exit 2
    ;;
esac
