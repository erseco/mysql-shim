#!/bin/sh
# Usage: facturascripts.sh <archive.tar> <dist> <wizard.php> [mysqlnd Session.php]
set -eu
src=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/site"
tar --no-same-owner -xf "$1" -C "$work/site"
test ! -e "$work/site/config.php"
export MYSQL_SQLITE_BRIDGE_PATH="$work/ledger.sqlite"
export MYSQL_SQLITE_BRIDGE_DBNAME=facturascripts
for phase in install wizard init reopen; do
    php -d memory_limit=768M "$src/facturascripts.php" "$work/site" "$2" "$phase" "$3" "${4:-}"
done
