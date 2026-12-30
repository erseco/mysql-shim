#!/bin/sh
# Build one arm of Moodle Playground against a given checkout of the bridge.
#
# Usage: build-arm.sh <playground-dir> <bridge-dir> [branch ...]
#   Branches default to MOODLE_503_STABLE (the default bundle) and MOODLE_405_STABLE.
#
# Environment:
#   PHP83_DIR       Directory of the PHP 8.3 CLI (default: Homebrew's php@8.3).
#   MYSQL_SNAPSHOT  0 builds a bundle without the MySQL dialect snapshot, so the
#                   installer runs in the browser through the bridge.
#   MOODLE_REFS     "BRANCH=commit ..." pins the Moodle source of a branch, so that
#                   every arm is built from the same revision as the first one.
#
# One heavy process at a time: the branches are built one after another.

set -eu

ARM=${1:?Usage: $0 <playground-dir> <bridge-dir> [branch ...]}
BRIDGE=${2:?Usage: $0 <playground-dir> <bridge-dir> [branch ...]}
shift 2
[ $# -gt 0 ] || set -- MOODLE_503_STABLE MOODLE_405_STABLE

if [ ! -f "$BRIDGE/translator/load.php" ]; then
  echo "build-arm: $BRIDGE is not a checkout of the bridge" >&2
  exit 1
fi

# The same variable for the build and, later, for the tests: the spec compares
# what runs in the browser with the checksum of this directory.
export MYSQL_SQLITE_BRIDGE_DIR="$BRIDGE"
# Composer and the build scripts must see PHP 8.3 (make check-php).
PATH="${PHP83_DIR:-/opt/homebrew/opt/php@8.3/bin}:$PATH"
export PATH

cd "$ARM"
php -r 'echo "php ", PHP_VERSION, PHP_EOL;'
npm run build:version
npm run build-worker
for BRANCH in "$@"; do
  echo "--- bundle $BRANCH $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  unset GIT_REF
  for PIN in ${MOODLE_REFS:-}; do
    [ "${PIN%%=*}" = "$BRANCH" ] && export GIT_REF="${PIN#*=}"
  done
  # The host clones by a branch's name, which a commit is not; in a repository that is
  # already there it fetches, and that takes a commit. So a pinned build starts with one.
  SOURCE=".cache/moodle/$BRANCH"
  if [ -n "${GIT_REF:-}" ] && [ ! -d "$SOURCE/.git" ]; then
    git init -q "$SOURCE"
    git -C "$SOURCE" remote add origin https://github.com/moodle/moodle.git
  fi
  if [ "$BRANCH" = MOODLE_503_STABLE ]; then
    make bundle
  else
    make "bundle-$BRANCH"
  fi
done
echo "--- done $(date -u +%Y-%m-%dT%H:%M:%SZ)"
