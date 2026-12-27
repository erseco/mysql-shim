#!/bin/sh
# Build in a separate directory so no phpize output enters the checkout's test tree.
set -eu
source_dir=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
build=$1
if php -r 'exit(extension_loaded("mysqli") ? 0 : 1);'; then
    echo "Use a separate PHP environment without the official mysqli" >&2
    exit 1
fi
mkdir -p "$build"
cp "$source_dir/config.m4" "$source_dir/api.h" "$source_dir/mysqli.c" "$build/"
cd "$build"
phpize
./configure --enable-mysqli-sqlite CFLAGS="${CFLAGS:--O2 -Wall -Wextra -Werror -Wno-unused-parameter}"
make
