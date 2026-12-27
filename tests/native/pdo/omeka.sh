#!/bin/sh
set -eu
src=$(cd "$(dirname "$0")" && pwd)
module=$1
release=$2
backend=$3
server=
work=$(mktemp -d)
trap 'if test -n "$server"; then kill "$server"; fi; rm -rf "$work"' EXIT
cp -R "$release" "$work/omeka"
export MYSQL_SQLITE_BRIDGE_DBNAME=omeka
export MYSQL_SQLITE_BRIDGE_PATH="$work/omeka.sqlite"
BRIDGE_TEST_PASSWORD=$(php -r 'echo bin2hex(random_bytes(16));')
test -n "$BRIDGE_TEST_PASSWORD"
export BRIDGE_TEST_PASSWORD
unset OMEKA_DB_CONNECTION_URL BRIDGE_TEST_MYSQLND BRIDGE_TEST_ADDONS
modules=
if test "$#" -eq 4; then
  cp -R "$4/modules/." "$work/omeka/modules/"
  cp -R "$4/themes/." "$work/omeka/themes/"
  export BRIDGE_TEST_ADDONS=1
  modules='Common EasyAdmin Mapping'
fi
ini="$work/omeka/config/database.ini"
host=localhost
if test "$backend" = mysqlnd; then
  test -f "$MYSQLND_SESSION"
  export BRIDGE_TEST_MYSQLND=1
  host=bridge.invalid
fi
printf 'user=""\npassword=""\nhost="%s"\ndbname="omeka"\n' "$host" > "$ini"
case "$backend" in
  portable)
    printf 'driverClass="MysqlShim\\Doctrine\\Dbal2\\Driver"\npath="%s"\n' "$MYSQL_SQLITE_BRIDGE_PATH" >> "$ini"
    printf 'driverOptions.mysql_version=80400\ndriverOptions.pragmas[]="journal_mode = WAL"\ndriverOptions.pragmas[]="synchronous = NORMAL"\n' >> "$ini"
    if test -f "$src/../../../vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php"; then
      printf 'driverOptions.translator="%s"\n' "$src/../../../vendor/wordpress/sqlite-database-integration/wp-includes/database/load.php" >> "$ini"
    fi
    ;;
  replacement|mysqlnd) ;;
  *) exit 2 ;;
esac
for phase in install $modules exercise reopen; do
  php -d extension="$module" -d display_errors=stderr -d opcache.enable_cli=0 "$src/omeka.php" "$work/omeka" "$backend" "$phase"
done
: > "$work/server.log"
php -d extension="$module" -d auto_prepend_file="$src/omeka-bootstrap.php" -d opcache.enable_cli=0 \
    -S 127.0.0.1:0 -t "$work/omeka" > "$work/server.log" 2>&1 &
server=$!
i=0
until grep -q 'Development Server' "$work/server.log"; do
  i=$((i + 1))
  test "$i" -lt 100 || exit 1
  sleep 0.1
done
port=$(sed -n 's,.*(http://127\.0\.0\.1:\([0-9][0-9]*\)).*,\1,p' "$work/server.log")
php "$src/http.php" "$port" "$backend" || { tail -40 "$work/server.log" >&2; exit 1; }
