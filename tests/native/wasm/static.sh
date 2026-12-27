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
  cp ../accelerator/*.c ../accelerator/php_mysql_sqlite_bridge.h ../accelerator/config.m4 "$context/bridge/"
fi
awk -v variant="$variant" '
  NR == 1 { $0 = $0 " AS runtime" }
  /^RUN cd php-src && .\/buildconf/ && variant == "static" {
    print "COPY ./bridge/ /root/php-src/ext/mysql_sqlite_bridge/"
    print "RUN echo \" --enable-mysql-sqlite-bridge --enable-bridge-wasm \" >> /root/.php-configure-flags"
  }
  # The first platform-dependent step follows libphp.a. Reuse that archive when linking for Node.
  /^COPY .\/compile\/php\/proc_open/ {
    print "ARG BRIDGE_TARGET=web"
    print "ENV EMSCRIPTEN_ENVIRONMENT=${BRIDGE_TARGET}"
  }
  { sub(/emmake make -j14/, "emmake make -j1"); print }
  END { print "FROM scratch\nCOPY --from=runtime /root/output/ /" }
' "$context/compile/php/Dockerfile" > "$context/Dockerfile"
docker build -t playground-php-wasm:base "$context/compile/base-image"
set --
for ext in CLI_SAPI LIBZIP SQLITE CURL FILEINFO ICONV LIBXML SOAP EXIF GD MBSTRING MBREGEX OPENSSL WS_NETWORKING_PROXY OPCACHE; do
  set -- "$@" --build-arg "WITH_$ext=yes"
done
docker build "$context" "$@" --build-arg PHP_VERSION=8.3.37 \
  --build-arg "WITH_JSPI=$jspi" --build-arg WITH_SOURCEMAPS=no --build-arg WITH_DEBUG=no \
  --build-arg WITH_MYSQL=no --build-arg WITH_IMAGICK=no \
  --build-arg "BRIDGE_TARGET=$platform" --build-arg STACK_SIZE=1MB \
  --output "type=local,dest=$build/$variant-$platform-$mode" --progress plain
