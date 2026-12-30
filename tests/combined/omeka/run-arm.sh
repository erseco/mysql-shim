#!/bin/sh
# Every Omeka S step for one arm, in order, one heavy process at a time.
#
# Usage: run-arm.sh <work root> <arm name> <port> [<bridge checkout>] [<step>...]
#
#   <work root>        holds hosts/omeka-s-playground (pristine clone),
#                      artifacts/omeka (module ZIPs, captured/), arms/, evidence/
#   <arm name>         b0, candidate, p, ...: the arm is arms/<name>/omeka-s-playground
#   <port>             the arm is served on 127.0.0.1:<port> by this script
#   <bridge checkout>  the bridge to bundle; "-" or nothing for the npm package
#   <step>             build unit lint serve suites proof baseline core spatial
#                      breadth stop; none means all of them
#
# EXPECT_SHA256=<checksum of the bridge's PHP files> makes the proof step fail
# when the site runs another library.
#
# Results go to results/<arm name>/ beside this script, raw logs to
# <work root>/evidence/omeka/<arm name>/. The breadth step resumes: a module
# that already has a line in the evidence journal is not run again.
set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "${1:?work root}" && pwd)
NAME=${2:?arm name}
PORT=${3:?port}
BRIDGE=${4:--}
[ "$#" -ge 4 ] && shift 4 || shift 3
[ "$#" -gt 0 ] || set -- build unit lint serve suites proof baseline core spatial breadth stop

HOST=$ROOT/hosts/omeka-s-playground
ARM=$ROOT/arms/$NAME/omeka-s-playground
EVIDENCE=$ROOT/evidence/omeka/$NAME
RESULTS=$HERE/results/$NAME
ARTIFACTS=$ROOT/artifacts/omeka
BASE=http://127.0.0.1:$PORT
mkdir -p "$EVIDENCE" "$RESULTS"
if [ "$BRIDGE" != "-" ]; then BRIDGE=$(cd "$BRIDGE" && pwd); fi
common="--arm $ARM --base $BASE --name $NAME"

for step in "$@"; do
  echo "--- $NAME: $step ($(date -u +%H:%M:%SZ))"
  case $step in
    build)
      if [ "$BRIDGE" = "-" ]; then env -u MYSQL_SQLITE_BRIDGE_DIR sh "$HERE/build-arm.sh" "$HOST" "$ARM"; else sh "$HERE/build-arm.sh" "$HOST" "$ARM" "$BRIDGE"; fi ;;
    unit) (cd "$ARM" && npm test) > "$EVIDENCE/unit.log" 2>&1 || echo "unit tests failed: see $EVIDENCE/unit.log" ;;
    lint) (cd "$ARM" && npx @biomejs/biome check) > "$EVIDENCE/lint.log" 2>&1 || echo "lint failed: see $EVIDENCE/lint.log" ;;
    serve) sh "$HERE/serve-arm.sh" start "$ARM" "$PORT" ;;
    suites)
      if [ "$BRIDGE" = "-" ]; then sh "$HERE/run-suites.sh" "$ARM" "$PORT" "$EVIDENCE" || true; else sh "$HERE/run-suites.sh" "$ARM" "$PORT" "$EVIDENCE" "$BRIDGE" || true; fi ;;
    proof) node "$HERE/runtime-proof.mjs" $common --out "$EVIDENCE" --browsers chromium,firefox,webkit ${EXPECT_SHA256:+--expect "$EXPECT_SHA256"} || true ;;
    baseline)
      if [ "$BRIDGE" = "-" ]; then node "$HERE/collect-baseline.mjs" --name "$NAME" --arm "$ARM" --evidence "$EVIDENCE" --out "$HERE/baseline.json"; else node "$HERE/collect-baseline.mjs" --name "$NAME" --arm "$ARM" --evidence "$EVIDENCE" --out "$HERE/baseline.json" --bridge "$BRIDGE"; fi ;;
    core) node "$HERE/core-workflows.mjs" $common --out "$RESULTS" > "$EVIDENCE/core-workflows.log" 2>&1 || echo "core workflows stopped: see $EVIDENCE/core-workflows.log" ;;
    spatial) node "$HERE/mapping-workflows.mjs" $common --manifest "$HERE/modules.json" --artifacts "$ARTIFACTS" --out "$RESULTS" > "$EVIDENCE/mapping-workflows.log" 2>&1 || echo "spatial workflows stopped: see $EVIDENCE/mapping-workflows.log" ;;
    breadth) node "$HERE/module-breadth.mjs" $common --manifest "$HERE/modules.json" --artifacts "$ARTIFACTS" --out "$RESULTS" --evidence "$EVIDENCE" >> "$EVIDENCE/module-breadth.log" 2>&1 || echo "breadth run stopped: see $EVIDENCE/module-breadth.log" ;;
    stop) sh "$HERE/serve-arm.sh" stop "$ARM" "$PORT" ;;
    *) echo "unknown step: $step" >&2; exit 2 ;;
  esac
done
