#!/bin/sh
# The native control in two disposable containers: the Omeka S of the
# alpine-omeka-s image (nginx and PHP-FPM) and a MySQL server with its data in
# memory. Nothing is pulled: both images must be on this computer.
#
#   sh stack.sh up <arm directory> [directory of captured catalogs]
#                                     start both and write the site's configuration
#   sh stack.sh down                  remove both and their network
#
# Then the workflow scripts, with the PHP of the container:
#
#   PHP="docker exec -i b8-omeka-app php" node core-workflows.mjs --arm <arm> \
#       --native /var/www/html --base http://127.0.0.1:8289 --name native-mysql --out <directory>
#
# The module archives (the arm's dist/local-inputs) and the directory above
# this one are mounted read-only at the paths they have here, so that site.php
# finds them inside the container. Ports on 127.0.0.1 only, placeholder
# credentials, at most 1 GB of memory for each container. The database is
# b8_omeka, which site.php drops and creates for every run.
#
# Nothing outside is reached. Omeka's HTTP client is the double of
# CapturedHttp.php (captured answers, the rest refused and counted). For what
# PHP would fetch by itself, the containers resolve no outside name (their
# DNS server is an address where none listens): such a request fails and is
# not counted. An address given as numbers would still leave.
set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
STAGING=$(dirname "$HERE")
APP_IMAGE=${APP_IMAGE:-ghcr.io/erseco/alpine-omeka-s:4.3}
DB_IMAGE=${DB_IMAGE:-mysql:8.4}
APP_PORT=${APP_PORT:-8289}
DB_PORT=${DB_PORT:-33285}

# Wait until a command succeeds, two seconds between tries.
wait_for() {
  what=$1
  shift
  tries=0
  until "$@" >/dev/null 2>&1; do
    tries=$((tries + 1))
    if [ "$tries" -ge 90 ]; then
      echo "stack: $what did not start" >&2
      exit 1
    fi
    sleep 2
  done
}

case ${1:?up or down} in
up)
  INPUTS=$(cd "${2:?arm directory}/dist/local-inputs" && pwd)
  CAPTURED=$(cd "${3:-$STAGING/captured}" && pwd)
  docker network create b8-omeka-net >/dev/null
  # The data are in memory and count for the cap: no binary log, which would
  # only grow, and no performance schema, which takes some 400 MB. Neither
  # changes what a statement answers; every other setting is the image's.
  docker run -d --name b8-omeka-mysql --network b8-omeka-net --dns 127.0.0.1 -p "127.0.0.1:$DB_PORT:3306" --memory 1g \
    --tmpfs /var/lib/mysql -e MYSQL_ROOT_PASSWORD=x "$DB_IMAGE" --skip-log-bin --performance-schema=OFF >/dev/null
  # The image starts a first server without a port: wait for the one that listens.
  wait_for "MySQL" docker exec b8-omeka-mysql mysqladmin --protocol=tcp -uroot -px ping
  # No OMEKA_ADMIN_* variables: the image writes database.ini and installs
  # nothing; site.php installs Omeka with the values of the Playground.
  # PHP without APCu (an empty file over its ini), as in the Playground: with
  # it Omeka keeps Doctrine's class metadata between requests, and a module
  # that adds an entity to the resources (Annotate) fails after its install
  # with "has to be part of the discriminator map" until PHP is started again.
  docker run -d --name b8-omeka-app --network b8-omeka-net --dns 127.0.0.1 -p "127.0.0.1:$APP_PORT:8080" --memory 1g \
    -e DB_HOST=b8-omeka-mysql -e DB_NAME=b8_omeka -e DB_USER=root -e DB_PASSWORD=x \
    -e OPCACHE_ENABLE=0 -e fastcgi_read_timeout=300s -e BRIDGE_OBSERVER_DIR=/tmp/bridge-observer \
    -e BRIDGE_CAPTURED_DIR="$CAPTURED" -v "$CAPTURED:$CAPTURED:ro" \
    -v /dev/null:/etc/php84/conf.d/apcu.ini:ro \
    -v "$STAGING:$STAGING:ro" -v "$INPUTS:$INPUTS:ro" "$APP_IMAGE" >/dev/null
  wait_for "the site" curl -s -o /dev/null "http://127.0.0.1:$APP_PORT/"
  docker exec b8-omeka-app sh "$HERE/setup.sh" config /var/www/html
  echo "MySQL $(docker exec b8-omeka-mysql mysql -uroot -px -N -e 'SELECT VERSION()' 2>/dev/null) on 127.0.0.1:$DB_PORT, the site on http://127.0.0.1:$APP_PORT"
  ;;
down)
  docker rm -f b8-omeka-app b8-omeka-mysql >/dev/null 2>&1 || true
  docker network rm b8-omeka-net >/dev/null 2>&1 || true
  echo "removed b8-omeka-app, b8-omeka-mysql and b8-omeka-net"
  ;;
*)
  echo "stack: up <arm directory> or down" >&2
  exit 2
  ;;
esac
