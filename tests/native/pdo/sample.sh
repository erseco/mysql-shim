#!/bin/sh
set -eu
src=$(cd "$(dirname "$0")" && pwd)
kind=$1
module=$2
root=$3
test -f "$module"
case "$kind" in
  sql) forward="sqlite portable mysql_sqlite wordpress"; reverse="wordpress mysql_sqlite portable sqlite" ;;
  omeka) forward="portable replacement"; reverse="replacement portable" ;;
  *) exit 2 ;;
esac
for round in 1 2 3 4 5 6 7 8 9 10; do
  if test $((round % 2)) -eq 1; then order=$forward; else order=$reverse; fi
  for backend in $order; do
    if test "$kind" = omeka; then
      sh "$src/omeka.sh" "$module" "$root" "$backend"
    elif test "$backend" = mysql_sqlite; then
      php -d opcache.enable_cli=0 -d extension="$module" "$src/bench.php" "$backend"
    else
      php -d opcache.enable_cli=0 "$src/bench.php" "$backend" "$root"
    fi
  done
done
