#!/bin/sh
# Optional cross-check against a separate, trusted experimental driver checkout.
set -eu
variant=${1:-}
source_dir=${2:-}
test -f "$source_dir/config.m4" || { echo "Pass the experiment's source directory." >&2; exit 2; }
case "$variant" in
  mysqli)
    module=mysqli_sqlite
    flags=--enable-mysqli-sqlite
    files="mysqli.c api.h"
    tests="check.php Session.php reference.php"
    ;;
  pdo|pdo-mysql)
    module=pdo_mysql_sqlite
    flags=--enable-pdo-mysql-sqlite
    if [ "$variant" = pdo-mysql ]; then flags="$flags --enable-mysql-replacement"; fi
    files=driver.c
    tests="check.php Session.php bootstrap.php"
    ;;
  *) echo "Use mysqli, pdo or pdo-mysql." >&2; exit 2 ;;
esac
build="$(cd ../../.. && pwd)/build/native-wasm"
mkdir -p "$build"
work=$(mktemp -d "$build/driver.XXXXXX")
trap 'rm -rf "$work"' EXIT
mkdir "$work/src" "$work/tests"
for name in config.m4 $files; do cp "$source_dir/$name" "$work/src/"; done
for name in $tests; do cp "$source_dir/$name" "$work/tests/"; done
printf '\nPHP_ADD_MAKEFILE_FRAGMENT\n' >> "$work/src/config.m4"
printf '.NOTPARALLEL:\n' > "$work/src/Makefile.frag"
sed -En 's/^#define (VERSION_SQLITE|BRIDGE_VERSION) "([^" ]*)"/{"version":"\2"}/p' "$work/src/"*.c > "$work/src/package.json"
node_modules/.bin/php-wasm-compile-extension \
  --source "$work/src" --name "$module" --out "$work/out" \
  --php-versions 8.3 --jobs 1 --optimize 2 --config-args="$flags"
mkdir -p "$build/$variant/tests"
mv "$work/tests/"*.php "$build/$variant/tests/"
mv "$work/out/"*.so "$build/$variant/"
mv "$work/out/manifest.json" "$build/$variant/"
