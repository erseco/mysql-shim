#!/bin/sh
# Use fresh synthetic databases. Never accept a server address from the environment.
set -eu
case "$#" in
  1) test -f build/under-test/src/Engine.php; pull=missing ;;
  2) test -f "$2/autoload.php"; pull=never ;;
  *) echo "Usage: reference.sh extension.so [unicode-installation]" >&2; exit 2 ;;
esac
extension=$1
test -f "$extension"
umask 077
mkdir -p build
work=$(mktemp -d "$PWD/build/servers.XXXXXX")
printf 'Synthetic results directory %s\n' "$work"
mysql=
maria=
cleanup() {
  test -z "$mysql" || docker stop "$mysql" >/dev/null
  test -z "$maria" || docker stop "$maria" >/dev/null
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
MYSQL_ROOT_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
export MYSQL_ROOT_PASSWORD
export MARIADB_ROOT_PASSWORD="$MYSQL_ROOT_PASSWORD"
mysql=$(docker run --pull="$pull" --rm -d --memory=1g --cpus=1 -p 127.0.0.1::3306 -e MYSQL_ROOT_PASSWORD -e MYSQL_DATABASE=shim mysql:8.4)
maria=$(docker run --pull="$pull" --rm -d --memory=1g --cpus=1 -p 127.0.0.1::3306 -e MARIADB_ROOT_PASSWORD -e MARIADB_DATABASE=shim mariadb:11.8)
port() {
  host=$(docker port "$1" 3306/tcp)
  case "$host" in 127.0.0.1:*) echo "${host##*:}";; *) exit 1;; esac
}
MYSQL_PORT=$(port "$mysql")
MARIADB_PORT=$(port "$maria")
export MYSQL_PORT MARIADB_PORT
if test "$#" -eq 2; then
  php -d extension="$extension" tests/native/unicode/reference.php "$2" >"$work/unicode.json"
  exit
fi
for server in MYSQL MARIADB; do
  mkdir "$work/$server"
  cp tests/MysqlReferenceTest.php "$work/$server/"
  cp -R tests/reference "$work/$server/"
  export server
  (
    cd "$work/$server/reference"
    php -r "$(cat <<'PHP'
      $dsn="mysql:host=127.0.0.1;port=".getenv(getenv("server")."_PORT").";dbname=shim";
      for($i=0;$i<240;++$i) {
        try {$db = new PDO($dsn, "root", getenv("MYSQL_ROOT_PASSWORD"));break;} catch(PDOException) {usleep(500000);}
      }
      if (!isset($db)) throw new RuntimeException("Disposable database did not start");
      echo getenv("server")," ",$db->query("SELECT VERSION()")->fetchColumn(),"\n";
      $argv=["record.php",$dsn,"root",getenv("MYSQL_ROOT_PASSWORD")];require "record.php";
PHP
    )" 2>record-errors.log
  )
done
(
  cd "$work/MARIADB/reference"
  php -r "$(cat <<'PHP'
    $dsn="mysql:host=127.0.0.1;port=";
    $argv=["record-dates.php",$dsn.getenv("MARIADB_PORT"),$dsn.getenv("MYSQL_PORT"),"root",getenv("MYSQL_ROOT_PASSWORD")];
    require "record-dates.php";
PHP
  )" >date-summary.log
)
cp tests/DatesReferenceTest.php "$work/MARIADB/"
php -d extension="$extension" tests/native/accelerator/reference.php >"$work/unicode.json"

cleanup
trap - EXIT
unset MYSQL_ROOT_PASSWORD MARIADB_ROOT_PASSWORD
status=0
for server in MYSQL MARIADB; do
  for backend in php native; do
    printf '%s versus %s\n' "$backend" "$server"
    log="$work/$server/$backend.log"
    if test "$backend" = php; then
      set -- vendor/bin/phpunit --bootstrap tests/bootstrap.php
    else
      set -- -d "extension=$extension" vendor/bin/phpunit --bootstrap tests/native/accelerator/bootstrap.php
    fi
    if ! php -d opcache.enable_cli=0 "$@" --no-configuration --fail-on-skipped "$work/$server/"*Test.php >"$log" 2>&1; then
      status=1
    fi
    tail -n 2 "$log"
  done
  if test -s "$work/$server/reference/record-errors.log"; then
    printf 'Server rejected queries. See %s/%s/reference/record-errors.log\n' "$work" "$server" >&2
    status=1
  fi
done
exit "$status"
