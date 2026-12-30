#!/bin/sh
# Build one arm of the Omeka S Playground against a chosen MySQL SQLite Bridge.
#
# Usage: build-arm.sh <pristine host clone> <arm directory> [<bridge checkout>]
#
# Without a bridge checkout the arm bundles the npm package pinned by the
# host's lockfile (the shipped control). The arm directory is created as a
# copy of the pristine clone; the clone itself is never built in.
# One heavy process at a time: run nothing else while this runs.
set -eu
HOST=${1:?pristine host clone}
ARM=${2:?arm directory}
BRIDGE=${3:-}

# Resolve every path before changing directory: the arguments may be relative.
if [ -n "$BRIDGE" ]; then
  BRIDGE=$(cd "$BRIDGE" && pwd)
fi
if [ ! -d "$ARM" ]; then
  mkdir -p "$(dirname "$ARM")"
  cp -R "$HOST" "$ARM"
fi
ARM=$(cd "$ARM" && pwd)
LOG="$ARM.build.log"
cd "$ARM"
if [ -n "$BRIDGE" ]; then
  MYSQL_SQLITE_BRIDGE_DIR=$BRIDGE
  export MYSQL_SQLITE_BRIDGE_DIR
else
  unset MYSQL_SQLITE_BRIDGE_DIR || true
fi
{
  echo "== $(date -u +%Y-%m-%dT%H:%M:%SZ) host $(git rev-parse HEAD) bridge ${MYSQL_SQLITE_BRIDGE_DIR:-npm package}"
  echo "== node $(node -v) npm $(npm -v)"
  echo "== lockfile $(shasum -a 256 package-lock.json | cut -d ' ' -f 1)"
  npm ci
  npx playwright install chromium firefox webkit
  make bundle
  echo "== lockfile after $(shasum -a 256 package-lock.json | cut -d ' ' -f 1)"
  echo "== done $(date -u +%Y-%m-%dT%H:%M:%SZ)"
} >"$LOG" 2>&1
echo "built $ARM (log: $LOG)"
