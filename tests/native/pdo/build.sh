#!/bin/sh
set -eu
src=$(cd "$(dirname "$0")" && pwd)
build=$1
shift
mkdir -p "$build"
cp "$src/config.m4" "$src/driver.c" "$build/"
cd "$build"
phpize
./configure --enable-pdo-mysql-sqlite "$@"
make
