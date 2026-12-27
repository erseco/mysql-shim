#!/bin/sh
# Build the archive of a release: the installable copy as a ZIP, and its SHA256SUMS.
#
# Usage: bin/build-release.sh <version> <target directory>
#
# The same commit always gives the same bytes: the order of the files, their
# times (those of the commit) and their modes are fixed. Needs git and zip.

set -eu

VERSION=${1:?Usage: $0 <version> <target directory>}
mkdir -p "${2:?Usage: $0 <version> <target directory>}"
TARGET=$(CDPATH= cd -- "$2" && pwd)
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
NAME="mysql-sqlite-bridge-$VERSION"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

sh "$ROOT/bin/build-dist.sh" "$WORK/$NAME"

export TZ=UTC LC_ALL=C
TIME=$(git -C "$ROOT" log -1 --date=format-local:%Y%m%d%H%M.%S --format=%cd)
cd "$WORK"
find "$NAME" -type d -exec chmod 755 {} +
find "$NAME" -type f -exec chmod 644 {} +
find "$NAME" -exec touch -t "$TIME" {} +
rm -f "$TARGET/$NAME.zip"
find "$NAME" -type f | sort | zip -q -X -@ "$TARGET/$NAME.zip"

cd "$TARGET"
if command -v sha256sum >/dev/null; then sha256sum "$NAME.zip"; else shasum -a 256 "$NAME.zip"; fi > SHA256SUMS
cat SHA256SUMS
