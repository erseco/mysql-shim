#!/bin/sh
# Copy what an application needs, without Composer:
#
#   <target>/autoload.php
#   <target>/src/            the MysqlShim classes
#   <target>/translator/     the WordPress MySQL-on-SQLite translator, with our fixes
#
# Usage: bin/build-dist.sh <target directory>

set -eu

if [ $# -ne 1 ]; then
  echo "Usage: $0 <target directory>" >&2
  exit 2
fi

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
mkdir -p "$1"
rm -rf "$1/src" "$1/translator"
cp -R "$ROOT/src" "$ROOT/translator" "$ROOT/autoload.php" "$ROOT/LICENSE" "$1/"
