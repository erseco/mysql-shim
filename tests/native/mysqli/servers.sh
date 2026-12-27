#!/bin/sh
# No published ports. The client joins only the disposable server's isolated loopback.
set -eu
src=$(cd "$(dirname "$0")" && pwd)
for image in mysql:8.4 mariadb:11.8; do
    MYSQL_ROOT_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
    test -n "$MYSQL_ROOT_PASSWORD"
    export MYSQL_ROOT_PASSWORD
    id=$(docker run --rm -d --network none --cpus=1 --memory=1g --tmpfs /var/lib/mysql:size=512m \
        -e MYSQL_ROOT_PASSWORD -e MYSQL_DATABASE=lab "$image")
    trap 'docker stop "$id" >/dev/null' EXIT
    docker run --rm --network "container:$id" --read-only --cap-drop=ALL \
        -v "$src:/tests:ro" -e MYSQL_ROOT_PASSWORD -e LAB_SERVER=disposable \
        --entrypoint php wordpress:php8.4-apache /tests/reference.php server
    docker stop "$id" >/dev/null
    trap - EXIT
done
