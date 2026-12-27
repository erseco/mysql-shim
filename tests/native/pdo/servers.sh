#!/bin/sh
set -eu
src=$(cd "$(dirname "$0")" && pwd)
MYSQL_ROOT_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
test -n "$MYSQL_ROOT_PASSWORD"
export MYSQL_ROOT_PASSWORD
for image in mysql:8.4 mariadb:11.8; do
  container=$(docker run --rm -d --cpus=1 -p 127.0.0.1::3306 -e MYSQL_ROOT_PASSWORD -e MYSQL_DATABASE=bench "$image")
  trap 'docker stop "$container" >/dev/null' EXIT
  BRIDGE_TEST_PORT=$(docker port "$container" 3306/tcp | cut -d: -f2)
  test -n "$BRIDGE_TEST_PORT"
  export BRIDGE_TEST_PORT
  i=0
  until php -r 'try { new PDO("mysql:host=127.0.0.1;dbname=bench;port=" . getenv("BRIDGE_TEST_PORT"), "root", getenv("MYSQL_ROOT_PASSWORD")); } catch (PDOException) { exit(1); }'; do
    i=$((i + 1))
    test "$i" -lt 90 || exit 1
    sleep 1
  done
  php -d opcache.enable_cli=0 "$src/bench.php" server
  docker stop "$container" >/dev/null
  trap - EXIT
done
