#!/bin/sh
# Build the JSPI side module against the headers used by this PHP.wasm release.
set -eu

versions=${1:-8.3}
level=${2:-2}
case $level in
  2|3|s|z) lto= ;;
  3-lto) lto=-flto ;;
  *) echo "Use optimization level 2, 3, s, z or 3-lto." >&2; exit 2 ;;
esac
build="$(cd ../../.. && pwd)/build/native-wasm"
config='--enable-mysql-sqlite-bridge --enable-bridge-wasm'
variant=${3:-full}
case $variant in
  full) out="$build/O$level" ;;
  scanner)
    if [ "$level" != 2 ]; then echo "The scanner comparison requires O2." >&2; exit 2; fi
    out="$build/scanner"
    config="$config --disable-bridge-sqlite"
    ;;
  *) echo "Use full or scanner." >&2; exit 2 ;;
esac
mkdir -p "$build/include"
work=$(mktemp -d "$build/side.XXXXXX")
trap 'rm -rf "$work"' EXIT
src="$work/src"
mkdir "$src"
cp ../accelerator/*.c ../accelerator/*.h ../accelerator/config.m4 "$src/"
# The upstream --jobs limit applies to PHP versions. Keep the inner make serial too.
printf '\nPHP_ADD_MAKEFILE_FRAGMENT\n' >> "$src/config.m4"
printf '.NOTPARALLEL:\n' > "$src/Makefile.frag"
if [ "$variant" = full ]; then (
  cd "$build/include"
  for header in sqlite3.h sqlite3ext.h; do
    if [ ! -f "$header" ]; then
      curl -fsSL "https://raw.githubusercontent.com/WordPress/wordpress-playground/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/compile/libsqlite3/jspi/dist/root/lib/include/$header" -o "$header.part"
      mv "$header.part" "$header"
    fi
  done
  shasum -a 256 -c <<'HASHES'
05c48cbf0a0d7bda2b6d0145ac4f2d3a5e9e1cb98b5d4fa9d88ef620e1940046  sqlite3.h
ea81fb7bd05882e0e0b92c4d60f677b205f7f1fbf085f218b12f0b5b3f0b9e48  sqlite3ext.h
HASHES
  cp sqlite3.h sqlite3ext.h "$src/"
)
fi
sed -n 's/^#define BRIDGE_VERSION "\([^" ]*\)"/{"version":"\1"}/p' "$src/php_mysql_sqlite_bridge.h" > "$src/package.json"
node_modules/.bin/php-wasm-compile-extension \
  --source "$src" --name mysql_sqlite_bridge --out "$work/out" \
  --php-versions "$versions" --jobs 1 --optimize "${level%-lto}" \
  --config-args="$config" \
  --extra-cflags="-I/build $lto" --extra-ldflags="$lto"
# The compiler rewrites each .so in place. Expose only complete artifacts to the test loader.
mkdir -p "$out"
mv "$work/out/"*.so "$out/"
mv "$work/out/manifest.json" "$out/"
