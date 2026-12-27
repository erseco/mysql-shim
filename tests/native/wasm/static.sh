#!/bin/sh
# Rebuild the pinned PHP 8.3 runtime in a disposable Docker context.
set -eu
variant=${1:-static}
platform=${2:-web}
mode=${3:-jspi}
case "$variant" in control|static) ;; *) exit 2 ;; esac
case "$platform" in web|node) ;; *) exit 2 ;; esac
case "$mode" in jspi) jspi=yes ;; asyncify) jspi=no ;; *) exit 2 ;; esac
build="$(cd ../../.. && pwd)/build/native-wasm"
mkdir -p "$build"
src="$build/playground"
if ! test -d "$src"; then
  git clone --depth 1 --filter=blob:none --sparse --branch v3.1.72 \
    https://github.com/WordPress/wordpress-playground.git "$src"
  git -C "$src" sparse-checkout set packages/php-wasm/compile
fi
test "$(git -C "$src" rev-parse HEAD)" = baf0247dacde173b27df990fe8b7bd1b93588cd6
context=$(mktemp -d "$build/context.XXXXXX")
trap 'rm -rf "$context"' EXIT
git -C "$src" archive HEAD:packages/php-wasm/compile -o "$context/compile.tar"
mkdir "$context/compile"
tar xf "$context/compile.tar" -C "$context/compile"
dir="$context/$platform-builds/8-3/$mode"
mkdir -p "$dir"
cp -R "node_modules/@php-wasm/$platform-8-3/$mode/extensions" "$dir/"
if [ "$variant" = static ]; then
  mkdir "$context/bridge"
  cp ../accelerator/*.c ../accelerator/*.h ../accelerator/config.m4 "$context/bridge/"
fi
# Use the base Dockerfile as a private build stage. Its three COPY paths are relative to the context.
cp "$context/compile/base-image/"*.sh "$context/"
cat "$context/compile/base-image/Dockerfile" > "$context/Dockerfile"
printf '\n' >> "$context/Dockerfile"
awk -v variant="$variant" '
  NR == 1 {
    if ($0 != "FROM playground-php-wasm:base") exit 1
    $0 = "FROM emscripten AS runtime"
  }
  /^RUN cd php-src && .\/buildconf/ && variant == "static" {
    print "COPY ./bridge/ /root/php-src/ext/mysql_sqlite_bridge/"
    print "RUN echo \" --enable-mysql-sqlite-bridge --enable-bridge-wasm \" >> /root/.php-configure-flags"
  }
  # The first platform-dependent step follows libphp.a. Reuse that archive when linking for Node.
  /^COPY .\/compile\/php\/proc_open/ {
    print "ARG BRIDGE_TARGET=web"
    print "ENV EMSCRIPTEN_ENVIRONMENT=${BRIDGE_TARGET}"
  }
  # The final emcc link can also start a compiler pool for its own system libraries.
  /^ARG STACK_SIZE$/ { print "ENV EMCC_CORES=1 BINARYEN_CORES=1" }
  { sub(/emmake make -j14/, "emmake make -j1"); print }
  END {
    print "FROM scratch"
    print "COPY --from=runtime /root/output/php_8_3.js /"
    print "COPY --from=runtime /root/output/8_3_37/ /8_3_37/"
  }
' "$context/compile/php/Dockerfile" >> "$context/Dockerfile"
set --
if [ -n "${WASM_BUILD_MEMORY:-}" ]; then
  # Optional limits for shared builders with a recent BuildKit.
  set -- --resource "memory=$WASM_BUILD_MEMORY" --resource cpu-period=100000 --resource cpu-quota=100000
fi
for ext in CLI_SAPI LIBZIP SQLITE CURL FILEINFO ICONV LIBXML SOAP EXIF GD MBSTRING MBREGEX OPENSSL WS_NETWORKING_PROXY OPCACHE; do
  set -- "$@" --build-arg "WITH_$ext=yes"
done
docker build "$context" "$@" --build-arg PHP_VERSION=8.3.37 \
  --build-arg "WITH_JSPI=$jspi" --build-arg WITH_SOURCEMAPS=no --build-arg WITH_DEBUG=no \
  --build-arg WITH_MYSQL=no --build-arg WITH_IMAGICK=no \
  --build-arg "BRIDGE_TARGET=$platform" --build-arg STACK_SIZE=1MB \
  --output "type=local,dest=$build/$variant-$platform-$mode" --progress plain
