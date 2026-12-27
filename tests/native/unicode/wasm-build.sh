#!/bin/sh
# Stage the side module next to a copy of the #36 compiler wrapper.
set -eu
compiler=$(cd "$1" && pwd)
mode=$2
case "$mode" in
  tables|icu) ;;
  utf8proc) utf8proc=$(cd "$3" && pwd) ;;
  *) echo "Use tables, icu or utf8proc." >&2; exit 2 ;;
esac
test -x "$compiler/node_modules/.bin/php-wasm-compile-extension"
stage="$PWD/build/wasm-$mode/tests/native"
source_dir=tests/native/accelerator
extension="$stage/accelerator"
mkdir -p "$stage/wasm" "$stage/unicode" "$extension"
# Older compiler wrappers copied only the original public header.
sed 's|[.][.]/accelerator/php_mysql_sqlite_bridge\.h|../accelerator/*.h|g' "$compiler/build.sh" > "$stage/wasm/build.sh"
for dir in wasm unicode; do
  if test ! -e "$stage/$dir/node_modules"; then ln -s "$compiler/node_modules" "$stage/$dir/node_modules"; fi
done
cp tests/native/unicode/*.mjs tests/native/unicode/check.php tests/native/unicode/corpus.php tests/native/unicode/bench.php "$stage/unicode/"
cp "$source_dir"/*.c "$source_dir"/*.h "$extension/"
"${PHP83:-php}" tests/native/unicode/generate.php > "$extension/weights.h"
if test "$mode" != tables; then cp tests/native/unicode/libraries.h "$extension/"; fi
if test "$mode" = utf8proc; then
  cp "$utf8proc/utf8proc.c" "$utf8proc/utf8proc_data.c" "$utf8proc/utf8proc.h" "$extension/"
fi
awk -v mode="$mode" '
  mode == "utf8proc" {sub(/callbacks.c\]/, "callbacks.c utf8proc.c]")}
  {print}
  /AC_DEFINE\(\[BRIDGE_WASM\]/ && mode != "tables" {
    print "    AC_DEFINE([BRIDGE_BENCH_LIBRARIES], [" (mode == "icu" ? 1 : 2) "], [Experimental library comparison])"
  }
' "$source_dir/config.m4" > "$extension/config.m4"
cd "$stage/wasm"
sh build.sh 8.3 2
