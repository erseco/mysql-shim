#!/bin/sh
# Copy what an application needs, without Composer:
#
#   <target>/autoload.php
#   <target>/mysqli.php      the global mysqli class, for a PHP without the extension
#   <target>/src/            the MysqlSqliteBridge classes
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
if [ "$(cd "$1" && pwd -P)" = "$(cd "$ROOT" && pwd -P)" ]; then
  echo "Choose a target other than the library root." >&2
  exit 2
fi
rm -rf "$1/src" "$1/translator"
cp -R "$ROOT/src" "$ROOT/translator" "$ROOT/autoload.php" "$ROOT/mysqli.php" "$ROOT/LICENSE" "$1/"
# The Playgrounds expect the standalone notices at this path.
cp "$ROOT/THIRD-PARTY-NOTICES.txt" "$1/README.txt"
