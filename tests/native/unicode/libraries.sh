#!/bin/sh
# Use a local utf8proc source checkout. ICU is the existing system library.
set -eu
source_dir=$(cd "$1" && pwd)
test -f "$source_dir/utf8proc.c"
build="$PWD/build/unicode-libraries"
mkdir -p "$build"
cc -O2 -fPIC -c "$source_dir/utf8proc.c" -o "$build/utf8proc.o"
ar rcs "$build/libutf8proc.a" "$build/utf8proc.o"

# The live comparison needs both libraries. Separate builds isolate startup, memory and binary size.
build_extension() {
  target="$PWD/build/unicode-$1"
  mask=$2
  BRIDGE_CFLAGS="-I$source_dir -I$PWD/tests/native/unicode $(pkg-config --cflags sqlite3 $3)"
  BRIDGE_LIBS="$4 $(pkg-config --libs sqlite3 $3)"
  export BRIDGE_CFLAGS BRIDGE_LIBS
  CPPFLAGS="-DBRIDGE_BENCH_LIBRARIES=$mask" make -C tests/native/accelerator build BUILD="$target"
  php -d extension="$target/modules/mysql_sqlite_bridge.so" -r '
    $db = mysql_sqlite_bridge_open("sqlite::memory:", 6);
    $names = $db->query("PRAGMA collation_list")->fetchAll(PDO::FETCH_COLUMN, 1);
    $active = (int) in_array("lab_icu", $names, true) + 2 * in_array("lab_utf8proc", $names, true);
    exit($active === (int) $argv[1] ? 0 : 1);
  ' "$mask"
}
build_extension libraries 3 icu-i18n "-L$build -lutf8proc"
build_extension icu 1 icu-i18n ""
build_extension utf8proc 2 "" "-L$build -lutf8proc"
