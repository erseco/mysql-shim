#!/usr/bin/env bash
# One arm of the comparison: a copy of the FacturaScripts Playground built with one copy of
# the library, served on its own loopback port, and every check against that port.
#
#   WORK=<workspace> ARM=<name> PORT=<port> [BRIDGE_DIR=<library checkout>] arm.sh <step>...
#
#   build      copy the pristine host checkout, npm ci, make bundle (the core and the library)
#   unit       make test, make lint
#   serve      the development server of the arm, in the foreground, on 127.0.0.1:$PORT
#   suite      the host's own tests: mysql-shim.spec.mjs on all browsers, database.spec.mjs on each
#   core       core-flows.mjs on Chromium, Firefox and WebKit
#   firefox    core-flows.mjs on Firefox with the outside network open (the blank page after a save)
#   plugins    run-plugins.mjs on Chromium: every plugin of plugins.json
#   sql        sql-cases.mjs: the minimized statements of sql-cases.json on the arm (Chromium)
#   depth      run-plugins.mjs on Firefox and WebKit: DEPTH, the first plugins by rank and the targeted ones
#   several    several-plugins.mjs: nine plugins in one site, and the browser closed and started again
#   upgrade    upgrade.mjs: ServiceRenewals 1.6 with data, then 1.7 by the upload form (OLD_ZIP)
#   accents    accents.mjs: references and searches with and without accents
#   modelo303  modelo303.mjs: a tax return with amounts, computed with DECIMAL, and its accounting entry
#   connection connection-cases.mjs and long-reference.mjs, on Chromium
#   facts      facts.mjs: commits, checksums and versions of what the arm was built from
#   summary    summarize.mjs: one JSON with everything above, without paths of the machine
#   sizes      what the arm takes on disk
#
# BRIDGE_DIR unset builds with the library that npm installs (the shipped control).
# BROWSERS (default "chromium firefox webkit") limits the suite and core steps.
# HOST_DIR is the built copy of the host when it is not arms/<arm>/facturascripts-playground.
# A check that finds failures does not stop the steps after it: the verdicts are in the results.
# Everything but "serve" needs "serve" running in another terminal. One step at a time: a build
# and a browser never run together, and the browsers use one worker.
#
# WORK holds: hosts/facturascripts-playground (pristine), arms/<arm>/, artifacts/facturascripts/zips
# (the plugin ZIPs of plugins.json) and evidence/facturascripts/<arm>/ (results).
set -euo pipefail
: "${WORK:?the workspace directory}" "${ARM:?the name of the arm}" "${PORT:?the loopback port of the arm}"
HERE=$(cd "$(dirname "$0")" && pwd)
HOST_SRC=${HOST_SRC:-$WORK/hosts/facturascripts-playground}
HOST=${HOST_DIR:-$WORK/arms/$ARM/facturascripts-playground}
OUT=${OUT:-$WORK/evidence/facturascripts/$ARM}
ZIPS=${ZIPS:-$WORK/artifacts/facturascripts/zips}
OLD_ZIP=${OLD_ZIP:-$WORK/artifacts/facturascripts/upgrade-ServiceRenewals-1.6/ServiceRenewals-1.6.zip}
DEPTH=${DEPTH:-Informes,Backup,StockAvanzado,POS,Servicios,QuickCreate,CommandPalette,ServiceRenewals,ModelosIGIC,MultiCompany,fsRepublicaDominicana}
BASE=http://127.0.0.1:$PORT
export CACHE_DIR=${CACHE_DIR:-$WORK/artifacts/facturascripts/core-cache}
if [ -n "${BRIDGE_DIR:-}" ]; then export MYSQL_SQLITE_BRIDGE_DIR=$BRIDGE_DIR; else unset MYSQL_SQLITE_BRIDGE_DIR; fi
BROWSERS=${BROWSERS:-chromium firefox webkit}
export PLAYWRIGHT_EXTERNAL_SERVER=1 PLAYWRIGHT_BASE_URL=$BASE
mkdir -p "$OUT"

served() {
  curl -sf -o /dev/null "$BASE/" || { echo "arm.sh: nothing answers on $BASE: run the serve step first" >&2; exit 1; }
}

# The host's test, once for each browser, and a failing one twice more: every attempt is kept.
suite() {
  served
  cd "$HOST"
  local all=all
  [ "$BROWSERS" = "chromium firefox webkit" ] || all=${BROWSERS%% *}
  PLAYWRIGHT_JSON_OUTPUT_NAME=$OUT/e2e-mysql-shim-all.json npx playwright test --browser="$all" tests/e2e/mysql-shim.spec.mjs \
    --workers=1 --retries=0 --reporter=list,json --output="$OUT/pw-out" > "$OUT/e2e-mysql-shim-all.log" 2>&1 || true
  tail -n 6 "$OUT/e2e-mysql-shim-all.log"
  for browser in $BROWSERS; do
    for attempt in 1 2 3; do
      if PLAYWRIGHT_JSON_OUTPUT_NAME=$OUT/e2e-database-$browser-$attempt.json npx playwright test --browser="$browser" tests/e2e/database.spec.mjs \
        --workers=1 --retries=0 --reporter=list,json --output="$OUT/pw-out" > "$OUT/e2e-database-$browser-$attempt.log" 2>&1; then
        echo "database.spec.mjs $browser attempt $attempt: passed"
        break
      fi
      echo "database.spec.mjs $browser attempt $attempt: FAILED"
    done
  done
  rm -rf "$OUT/pw-out"
}

for step in "$@"; do
  case $step in
    build)
      [ -d "$HOST" ] || { mkdir -p "$(dirname "$HOST")" && cp -R "$HOST_SRC" "$HOST"; }
      cd "$HOST"
      npm ci > "$OUT/npm-ci.log" 2>&1
      make bundle > "$OUT/make-bundle.log" 2>&1
      echo "library in the bundle: $(cat .cache/build-facturascripts/stage/facturascripts/mysql-shim/SOURCE.json)"
      ;;
    unit)
      cd "$HOST"
      make test > "$OUT/unit-tests.log" 2>&1 && grep -E '(tests|pass|fail) [0-9]+$' "$OUT/unit-tests.log"
      make lint > "$OUT/lint.log" 2>&1 && tail -n 3 "$OUT/lint.log"
      ;;
    serve)
      cd "$HOST"
      PORT=$PORT exec node scripts/dev-server.mjs
      ;;
    suite) suite ;;
    core)
      served
      mkdir -p "$OUT/core"
      for browser in $BROWSERS; do
        node "$HERE/core-flows.mjs" "$HOST" "$BASE" "$ARM" "$OUT/core/core-flows-$browser.json" "$browser" 2>&1 | tail -n 6 || true
      done
      ;;
    firefox)
      served
      mkdir -p "$OUT/core"
      PLAYGROUND_OPEN_NETWORK=1 node "$HERE/core-flows.mjs" "$HOST" "$BASE" "$ARM" "$OUT/core/core-flows-firefox-open-network.json" firefox 2>&1 | tail -n 8 || true
      ;;
    plugins)
      served
      node "$HERE/run-plugins.mjs" "$HOST" "$BASE" "$ARM" "$HERE/plugins.json" "$ZIPS" "$OUT/plugins" "${PLUGINS:-}" chromium 2> "$OUT/plugins.log" | tee "$OUT/plugins.tsv" || true
      ;;
    sql)
      served
      mkdir -p "$OUT/sql"
      node "$HERE/sql-cases.mjs" "$HOST" "$BASE" "$ARM" "$OUT/sql/sql-cases.json" || true
      ;;
    depth)
      served
      for browser in $BROWSERS; do
        [ "$browser" != chromium ] || continue
        node "$HERE/run-plugins.mjs" "$HOST" "$BASE" "$ARM" "$HERE/plugins.json" "$ZIPS" "$OUT/plugins-$browser" "$DEPTH" "$browser" 2> "$OUT/plugins-$browser.log" | tee "$OUT/plugins-$browser.tsv" || true
      done
      ;;
    several | upgrade | accents | modelo303)
      served
      mkdir -p "$OUT/more"
      for browser in $BROWSERS; do
        case $step in
          several) node "$HERE/several-plugins.mjs" "$HOST" "$BASE" "$ARM" "$HERE/plugins.json" "$ZIPS" "$OUT/more/several-$browser.json" "$browser" 2> "$OUT/more/several-$browser.log" || true ;;
          upgrade) node "$HERE/upgrade.mjs" "$HOST" "$BASE" "$ARM" "$OLD_ZIP" "$ZIPS/ServiceRenewals-1.7.zip" "$OUT/more/upgrade-$browser.json" "$browser" 2> "$OUT/more/upgrade-$browser.log" || true ;;
          modelo303) node "$HERE/modelo303.mjs" "$HOST" "$BASE" "$ARM" "$ZIPS/Modelo303-3.7.zip" "$OUT/more/modelo303-$browser.json" "$browser" 2> "$OUT/more/modelo303-$browser.log" || true ;;
          accents) node "$HERE/accents.mjs" "$HOST" "$BASE" "$ARM" "$OUT/more/accents-$browser.json" "$browser" 2> "$OUT/more/accents-$browser.log" || true ;;
        esac
      done
      ;;
    connection)
      served
      node "$HERE/connection-cases.mjs" "$HOST" "$BASE" "$ARM" "$OUT/connection-cases.json" || true
      node "$HERE/long-reference.mjs" "$HOST" "$BASE" "$ARM" "$OUT/long-reference.json" || true
      ;;
    facts) node "$HERE/facts.mjs" "$HOST" ${BRIDGE_DIR:+"$BRIDGE_DIR"} > "$OUT/facts.json" && echo "$OUT/facts.json" ;;
    summary) node "$HERE/summarize.mjs" "$OUT" "$ARM" "${SUMMARY:-$OUT/summary.json}" ;;
    sizes) du -sh "$HOST" "$OUT" ;;
    *) echo "arm.sh: unknown step $step" >&2; exit 2 ;;
  esac
done
