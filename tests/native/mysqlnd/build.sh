#!/bin/sh
set -eu
src=$(cd "$(dirname "$0")" && pwd)
mkdir "$1"
cp "$src"/bridge.c "$src"/config.m4 "$1/"
cd "$1"
phpize
CFLAGS="-O2 -g -Wall -Wextra -Werror -Wno-unused-parameter" ./configure --enable-mysqlnd-bridge
make -j2
