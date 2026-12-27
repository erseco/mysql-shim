#!/bin/sh
# Usage: sample.sh <path/to/mysqli_sqlite.so> <absolute path to dist>
set -eu
src=$(cd "$(dirname "$0")" && pwd)
module=$1
dist=$2
portable() {
    php -d opcache.enable_cli=0 "$src/bench.php" "$dist" portable
}
native() {
    php -d opcache.enable_cli=0 -d extension="$module" "$src/bench.php" "$dist" "$@"
}
for _ in 1 2 3 4 5; do
    portable
    native mysqli
    native mysqli
    portable
done
native
