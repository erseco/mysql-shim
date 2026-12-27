#!/bin/sh
# Standalone browser build. Only temporary copies of the Playground build instructions change.
set -eu
build=$(cd "$1" && pwd)
plugin=$(cd "$2" && pwd)
accelerator=$3
frontend=$4
mode=$5
bridge=$6
case "$frontend" in
  none) mysql=no; test "$bridge" = off ;;
  mysqli|pdo_mysql|both) mysql=yes ;;
  *) exit 2 ;;
esac
case "$mode" in jspi) jspi=yes ;; asyncify) jspi=no ;; *) exit 2 ;; esac
case "$bridge" in off|plugin|plus) ;; *) exit 2 ;; esac
jobs=${WASM_BUILD_JOBS:-1}
case "$jobs" in 1|2|3|4) ;; *) exit 2 ;; esac
playground=${PLAYGROUND_SOURCE:-$build/playground}
if ! test -d "$playground"; then
  git clone --depth 1 --filter=blob:none --sparse --branch v3.1.72 \
    https://github.com/WordPress/wordpress-playground.git "$playground"
  git -C "$playground" sparse-checkout set packages/php-wasm/compile
fi
test "$(git -C "$playground" rev-parse HEAD)" = baf0247dacde173b27df990fe8b7bd1b93588cd6
ctx=$(mktemp -d "$build/context.XXXXXX")
trap 'rm -rf "$ctx"' EXIT
git -C "$playground" archive HEAD:packages/php-wasm/compile -o "$ctx/compile.tar"
mkdir "$ctx/compile"
tar xf "$ctx/compile.tar" -C "$ctx/compile"
mkdir -p "$ctx/web-builds/8-3/$mode"
cp -R "$build/runner/node_modules/@php-wasm/web-8-3/$mode/extensions" "$ctx/web-builds/8-3/$mode/"
if [ "$bridge" != off ]; then
  mkdir "$ctx/plugin"
  cp "$plugin/bridge.c" "$plugin/config.m4" "$ctx/plugin/"
  # PHP's in-tree generator locates the module entry through phpext_*_ptr.
  printf 'extern zend_module_entry mysqlnd_bridge_module_entry;\n#define phpext_mysqlnd_bridge_ptr &mysqlnd_bridge_module_entry\n' > "$ctx/plugin/php_mysqlnd_bridge.h"
fi
if [ "$bridge" = plus ]; then
  mkdir "$ctx/accelerator"
  cp "$accelerator/"*.c "$accelerator/"*.h "$accelerator/config.m4" "$ctx/accelerator/"
fi
cp "$ctx/compile/base-image/"*.sh "$ctx/"
cat "$ctx/compile/base-image/Dockerfile" > "$ctx/Dockerfile"
printf '\n' >> "$ctx/Dockerfile"
awk -v frontend="$frontend" -v plugin="$bridge" -v jobs="$jobs" '
  NR == 1 {
    if ($0 != "FROM playground-php-wasm:base") exit 1
    $0 = "FROM emscripten AS runtime"
  }
  /--with-mysqli=mysqlnd --with-pdo-mysql=mysqlnd/ {
    if (frontend == "mysqli") sub(/ --with-pdo-mysql=mysqlnd/, "")
    if (frontend == "pdo_mysql") sub(/ --with-mysqli=mysqlnd/, "")
    found = 1
  }
  /^RUN cd php-src && .\/buildconf/ && plugin != "off" {
    print "COPY ./plugin/ /root/php-src/ext/mysqlnd_bridge/"
    print "RUN echo \" --enable-mysqlnd --enable-mysqlnd-bridge \" >> /root/.php-configure-flags"
    if (plugin == "plus") {
      print "COPY ./accelerator/ /root/php-src/ext/mysql_sqlite_bridge/"
      print "RUN echo \" --enable-mysql-sqlite-bridge --enable-bridge-wasm \" >> /root/.php-configure-flags"
    }
  }
  /^ARG STACK_SIZE$/ { print "ENV EMCC_CORES=" jobs " BINARYEN_CORES=" jobs }
  { sub(/emmake make -j14/, "emmake make -j" jobs); print }
  END {
    if (!found) exit 1
    print "FROM scratch"
    print "COPY --from=runtime /root/output/php_8_3.js /"
    print "COPY --from=runtime /root/output/8_3_37/ /8_3_37/"
  }
' "$ctx/compile/php/Dockerfile" >> "$ctx/Dockerfile"
set --
if [ -n "${WASM_BUILD_MEMORY:-}" ]; then
  # On BuildKit versions with --resource, cap each RUN step on shared builders.
  set -- --resource "memory=$WASM_BUILD_MEMORY" --resource cpu-period=100000 --resource "cpu-quota=$((jobs * 100000))"
fi
for ext in CLI_SAPI LIBZIP SQLITE CURL FILEINFO ICONV LIBXML SOAP EXIF GD MBSTRING MBREGEX OPENSSL WS_NETWORKING_PROXY OPCACHE; do
  set -- "$@" --build-arg "WITH_$ext=yes"
done
docker build "$ctx" "$@" --build-arg PHP_VERSION=8.3.37 \
  --build-arg "WITH_JSPI=$jspi" --build-arg WITH_SOURCEMAPS=no --build-arg WITH_DEBUG=no \
  --build-arg "WITH_MYSQL=$mysql" --build-arg WITH_IMAGICK=no --build-arg STACK_SIZE=1MB \
  --output "type=local,dest=$build/8.3/static-$frontend-$bridge-$mode" --progress plain
