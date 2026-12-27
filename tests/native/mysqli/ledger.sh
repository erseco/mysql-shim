#!/bin/sh
# Usage: ledger.sh <official release.tar> <wizard.php>. No hosts or credentials are accepted.
set -eu
src=$(cd "$(dirname "$0")" && pwd)
test -s "$1" && test -s "$2" || exit 2
case "$1:$2" in /*:/*) ;; *) echo 'Use absolute paths to both files' >&2; exit 2 ;; esac
for image in \
    mysql:8.4@sha256:40cbe63f35f4ebcf8261d4bf3eceabce8a7d0043fef38b36315206a0c91a60ea \
    mariadb:11.8@sha256:2b25eed044d8a905fc485627cd479a424b44561ae5f5a39b63cc3e89edbb20d8; do
    MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
    test -n "$MYSQL_PASSWORD"
    export MYSQL_PASSWORD
    id=$(docker run --rm -d --network none --cpus=1 --memory=1g --tmpfs /var/lib/mysql:size=512m \
        -e MYSQL_RANDOM_ROOT_PASSWORD=yes -e MYSQL_USER=ledger -e MYSQL_PASSWORD \
        -e MYSQL_DATABASE=facturascripts "$image")
    trap 'docker stop "$id" >/dev/null' EXIT
    docker run --rm --network "container:$id" --read-only --cap-drop=ALL \
        --tmpfs /tmp:size=512m --memory=768m --cpus=1 -e LAB_SERVER=disposable -e MYSQL_PASSWORD \
        -v "$src:/tests:ro" -v "$1:/release.tar:ro" -v "$2:/wizard.php:ro" \
        --entrypoint sh wordpress:php8.4-apache@sha256:0e2cddfaa14243973d6954a01d82f73e6c493cb350b4458a1a9230694118b311 -ec '
            cd /tmp
            sh /tests/facturascripts.sh /release.tar server /wizard.php
        '
    docker stop "$id" >/dev/null
    trap - EXIT
done
