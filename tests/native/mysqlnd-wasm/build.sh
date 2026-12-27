#!/bin/sh
# Compile the official frontends and the plugin as independent JSPI side modules.
set -eu
build=$(cd "$1" && pwd)
plugin=$(cd "$2" && pwd)
shift 2
compiler="$build/runner/node_modules/.bin/php-wasm-compile-extension"
image=playground-php-wasm:compile-extension-php8-3-jspi
php=ab4b18847bcc7bd11eaafb557ad8ba43410a4dc8
work=$(mktemp -d "$build/sources.XXXXXX")
trap 'rm -rf "$work"' EXIT

"$compiler" --prepare-image --php-versions 8.3 --jobs 1
# Take the pristine extension sources from the exact php-src commit in the pinned compiler.
php_source() {
  docker run --rm --cpus=1 --read-only --network none --entrypoint git "$image" -C /root/php-src "$@"
}
test "$(php_source rev-parse HEAD)" = "$php"
php_source archive HEAD LICENSE ext/mysqlnd ext/mysqli ext/pdo_mysql > "$work/php.tar"
tar xf "$work/php.tar" -C "$work"
mkdir -p "$build/8.3"
cp "$work/LICENSE" "$build/8.3/PHP-LICENSE"
for module in "$@"; do
  case "$module" in mysqlnd|mysqli|pdo_mysql|mysqlnd_bridge) ;; *) exit 2 ;; esac
  src="$work/$module"
  out="$build/8.3/$module"
  mkdir -p "$src/ext/mysqlnd" "$out"
  cp "$work/ext/mysqlnd/"*.h "$src/ext/mysqlnd/"
  version=8.3.37
  cflags=-I/build
  if [ "$module" = mysqlnd_bridge ]; then
    version=0.1.0-dev
    cp "$plugin/bridge.c" "$plugin/config.m4" "$src/"
    flags=--enable-mysqlnd-bridge
  else
    # Keep upstream .c and .h files unchanged. phpize expects a top-level config.m4.
    original="$work/ext/$module"
    cp "$original/"*.c "$original/"*.h "$src/"
    case "$module" in
      mysqlnd)
        # No MySQL wire protocol compression or direct OpenSSL dependency in this in-process backend.
        printf 'PHP_OPENSSL=no\nPHP_OPENSSL_DIR=no\n' > "$src/config.m4"
        cat "$original/config9.m4" >> "$src/config.m4"
        if [ "${MYSQLND_PRISTINE:-0}" = 0 ]; then
          # Match Playground's network wrappers. Pull only missing libc helpers from
          # the compiler's own musl sources, keeping php-src unchanged.
          cflags="$cflags -Dsetsockopt=wasm_setsockopt -Dselect=__wrap_select"
          cp browser-libc.c "$src/"
          # Extract the relevant Emscripten string parser and the browser's
          # process ID. Avoid linking a second complete C library.
          docker run --rm --cpus=1 --read-only --network none --entrypoint tar "$image" \
            -C /root/emsdk/upstream/emscripten -cf - LICENSE system/lib/compiler-rt/LICENSE.TXT \
            -C system/lib/libc musl/COPYRIGHT musl/src/stdlib/strtol.c emscripten_syscall_stubs.c > "$work/libc.tar"
          mv "$work/LICENSE" "$work/PHP-LICENSE"
          tar xf "$work/libc.tar" -C "$work"
          cp "$work/musl/COPYRIGHT" "$build/8.3/MUSL-COPYRIGHT"
          cp "$work/LICENSE" "$build/8.3/EMSCRIPTEN-LICENSE"
          cp "$work/system/lib/compiler-rt/LICENSE.TXT" "$build/8.3/COMPILER-RT-LICENSE"
          sed -n '/^#include <inttypes.h>/,/^long long strtoll/{ /^long long strtoll/!p; }' \
            "$work/musl/src/stdlib/strtol.c" > "$src/unsigned.inc"
          sed -n '/^static int g_pid = /p' "$work/emscripten_syscall_stubs.c" > "$src/pid.inc"
          grep -q '^static int g_pid = ' "$src/pid.inc"
          sed 's/mysqlnd_sources, /mysqlnd_sources browser-libc.c, /' "$src/config.m4" > "$src/config.new"
          mv "$src/config.new" "$src/config.m4"
        fi
        flags='--enable-mysqlnd --disable-mysqlnd-compression-support'
        ;;
      mysqli)
        cp "$original/config.m4" "$src/"
        flags='--with-mysqli=mysqlnd --without-mysql-sock'
        ;;
      pdo_mysql)
        # The in-tree build obtains both the socket macro and default from ext/mysqli.
        sed '/^PHP_ARG_WITH(\[mysqli\]/,$d' "$work/ext/mysqli/config.m4" > "$src/config.m4"
        printf 'PHP_MYSQL_SOCK=no\n' >> "$src/config.m4"
        cat "$original/config.m4" >> "$src/config.m4"
        flags=--with-pdo-mysql=mysqlnd
        ;;
    esac
  fi
  printf '\nPHP_ADD_MAKEFILE_FRAGMENT\n' >> "$src/config.m4"
  printf '.NOTPARALLEL:\n' > "$src/Makefile.frag"
  printf '{"version":"%s"}\n' "$version" > "$src/package.json"
  "$compiler" --source "$src" --name "$module" --out "$work/out-$module" \
    --php-versions 8.3 --jobs 1 --optimize 2 --config-args="$flags" --extra-cflags="$cflags"
  # PHP alphabetizes ini files in each directory. A distinct directory per extension
  # lets PHP_INI_SCAN_DIR preserve mysqlnd before mysqli and both before the plugin.
  node --input-type=module - "$work/out-$module/manifest.json" "$module" <<'JS'
import { readFileSync, writeFileSync } from "node:fs";
import assert from "node:assert/strict";
const [, , file, name] = process.argv;
const manifest = JSON.parse(readFileSync(file));
assert.equal(manifest.name, name);
manifest.extensionDir = "/internal/mysqlnd-lab/" + name;
writeFileSync(file, JSON.stringify(manifest, null, 2) + "\n");
JS
  mv "$work/out-$module/"*.so "$out/"
  mv "$work/out-$module/manifest.json" "$out/"
done
