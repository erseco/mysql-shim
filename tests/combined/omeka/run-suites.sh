#!/bin/sh
# Run the host's own database specs against an arm that is already served.
#
# Usage: run-suites.sh <arm directory> <port> <output directory> [<bridge checkout>] [-- <playwright arguments>]
#
# Default: the three database specs on every browser, one worker, no retries.
# Pass the same bridge checkout that the arm was built with, or none for the
# shipped npm package: the host's spec derives the expected version from it.
set -eu
ARM=$(cd "${1:?arm directory}" && pwd)
PORT=${2:?port}
mkdir -p "${3:?output directory}"
OUT=$(cd "$3" && pwd)
shift 3
BRIDGE=
if [ "$#" -gt 0 ] && [ "$1" != "--" ]; then
  BRIDGE=$(cd "$1" && pwd)
  shift
fi
if [ "$#" -gt 0 ] && [ "$1" = "--" ]; then
  shift
fi
if [ "$#" -eq 0 ]; then
  set -- --browser=all tests/e2e/mysql-shim.spec.mjs tests/e2e/database.spec.mjs tests/e2e/legacy-database.spec.mjs
fi
NAME=${SUITE_NAME:-suites}

cd "$ARM"
if [ -n "$BRIDGE" ]; then
  export MYSQL_SQLITE_BRIDGE_DIR="$BRIDGE"
else
  unset MYSQL_SQLITE_BRIDGE_DIR || true
fi
export PLAYWRIGHT_EXTERNAL_SERVER=1
export PLAYWRIGHT_BASE_URL="http://127.0.0.1:$PORT"
export PLAYWRIGHT_JSON_OUTPUT_NAME="$OUT/$NAME.json"
status=0
npx playwright test "$@" --workers=1 --retries=0 --reporter=list,json >"$OUT/$NAME.log" 2>&1 || status=$?
# Traces of failures are kept next to the results; everything else is removed.
if [ -d test-results ]; then
  rm -rf "$OUT/$NAME-traces"
  if [ "$status" -ne 0 ]; then mv test-results "$OUT/$NAME-traces"; else rm -rf test-results; fi
fi
echo "playwright exit $status (log: $OUT/$NAME.log)"
exit "$status"
