#!/bin/sh
# Every Moodle step for one arm, one after another, never two heavy processes at once.
#
# Usage: run-arm.sh <arm> <bridge-dir> <port> <step> [<step> ...]
#
#   <arm>         A name: b0, candidate, shipped. Results are written under it.
#   <bridge-dir>  The checkout of the bridge that the arm is built and tested with.
#   <port>        Where this script serves the arm on 127.0.0.1 (8185 b0, 8186 candidate,
#                 8187 shipped). It refuses a port that something else is using.
#
# Steps, in the order they are meant to run:
#   build      copy the host checkout, npm ci, browsers, both bundles (MOODLE_REFS pins)
#   suites     the host's unit tests, lint and e2e suites, three browsers
#   nosnap     a second checkout built with MYSQL_SNAPSHOT=0, and its e2e on Chromium
#   phpunit    core_dml and core_ddl through the bridge (and on MySQL with B8_MYSQL_*)
#   identity   what the running sites say they run on
#   plugins    every plugin of plugins.json on a fresh site
#   core       login, enrolment, quiz, gradebook, search, backup and restore, upgrade
#   depth      in Firefox and WebKit: the core flows and the plugins of DEPTH, each on a site
#              of its own
#   together   in the three browsers: several plugins on one site, and the whole browser
#              closed and opened again
#   cases      the statements of sql-cases.md, in the site (Chromium)
#   baseline   baseline-<arm>.json from all of the above
#
# Environment:
#   ROOT         The work directory: hosts/moodle-playground (pristine clone),
#                arms/, artifacts/moodle (archives), evidence/moodle (logs).
#   OUT          Where the JSON results go (default: the directory of this script).
#   MOODLE_REFS  "MOODLE_503_STABLE=<commit> MOODLE_405_STABLE=<commit>" to build
#                every arm from the same Moodle revisions as the first.
#   DEPTH        The plugins of the depth step: the first five by rank that install, the ones
#                chosen for their use of the database, and any whose verdict changed.
#   BROWSERS     Of the identity (after Chromium) and depth steps (default "firefox webkit") and of the together step
#                (default "chromium firefox webkit").
#   B8_MYSQL_HOST, _PORT, _USER, _PASS, _NAME   a MySQL server and a database that is
#                for this only; without them the phpunit step runs through the bridge only.

set -eu

ARM=${1:?Usage: $0 <arm> <bridge-dir> <port> <step> ...}
BRIDGE=$(CDPATH= cd -- "${2:?}" && pwd)
PORT=${3:?}
shift 3
: "${ROOT:?Set ROOT to the work directory}"
HERE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
OUT=${OUT:-$HERE}
PLAY="$ROOT/arms/$ARM/moodle-playground"
EVIDENCE="$ROOT/evidence/moodle/$ARM"
PATH="${PHP83_DIR:-/opt/homebrew/opt/php@8.3/bin}:$PATH"
export PATH
mkdir -p "$EVIDENCE"

# A clone where the file system can (APFS), a copy elsewhere.
copy() {
  cp -Rc "$1" "$2" 2>/dev/null || cp -R "$1" "$2"
}
SERVER=""
serve() {
  if lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
    echo "run-arm: port $PORT is in use; this script serves the arm itself" >&2
    exit 1
  fi
  (cd "$1" && exec npx http-server . -p "$PORT" -a 127.0.0.1 -c-1 -s) &
  SERVER=$!
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    curl -s -o /dev/null "http://127.0.0.1:$PORT/assets/manifests/latest.json" && return 0
    sleep 1
  done
  echo "run-arm: the server did not start" >&2
  exit 1
}
unserve() {
  [ -z "$SERVER" ] || kill "$SERVER" 2>/dev/null || true
  SERVER=""
}
trap unserve EXIT
checksum() {
  node -e 'const d=JSON.parse(require("fs").readFileSync(process.argv[1],"utf8"));process.stdout.write(d.sha256)' \
    "$PLAY/.cache/moodle/MOODLE_503_STABLE/public/lib/dml/mysql_shim/SOURCE.json"
}

for STEP in "$@"; do
  echo "=== $STEP $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  case "$STEP" in
    build)
      [ -d "$PLAY" ] || { mkdir -p "$ROOT/arms/$ARM" && copy "$ROOT/hosts/moodle-playground" "$PLAY"; }
      (cd "$PLAY" && npm ci && npx playwright install chromium firefox webkit) > "$EVIDENCE/npm-ci.log" 2>&1
      "$HERE/build-arm.sh" "$PLAY" "$BRIDGE" > "$EVIDENCE/build.log" 2>&1
      du -sh "$PLAY/assets/moodle"/*
      ;;
    suites)
      # Starts and stops its own server on the port.
      node "$HERE/suites.mjs" "$PLAY" "$BRIDGE" "$PORT" "$EVIDENCE/suites" ||
        echo "run-arm: not every suite passed; see $EVIDENCE/suites/suites.json"
      ;;
    nosnap)
      NOSNAP="$ROOT/arms/$ARM/moodle-playground-nosnap"
      [ -d "$NOSNAP" ] || copy "$PLAY" "$NOSNAP"
      MYSQL_SNAPSHOT=0 "$HERE/build-arm.sh" "$NOSNAP" "$BRIDGE" MOODLE_503_STABLE > "$EVIDENCE/build-nosnap.log" 2>&1
      node "$HERE/suites.mjs" "$NOSNAP" "$BRIDGE" "$PORT" "$EVIDENCE/suites-nosnap" --only mysql --browsers chromium ||
        echo "run-arm: not every test passed; see $EVIDENCE/suites-nosnap/suites.json"
      serve "$NOSNAP"
      # As the host is, and then with the host's installer helped over its missing
      # require (see identity.mjs): the second result is a diagnostic and says so.
      node "$HERE/identity.mjs" --base "http://127.0.0.1:$PORT" --playground "$NOSNAP" --arm "$ARM-nosnap" --sites 5.3:mysql > "$EVIDENCE/identity-nosnap.json"
      node "$HERE/identity.mjs" --base "http://127.0.0.1:$PORT" --playground "$NOSNAP" --arm "$ARM-nosnap" --sites 5.3:mysql --load-ddllib > "$EVIDENCE/identity-nosnap-diagnostic.json"
      unserve
      ;;
    phpunit)
      TREE="$ROOT/arms/$ARM/moodle-phpunit-503"
      if [ ! -d "$TREE" ]; then
        copy "$PLAY/.cache/moodle/MOODLE_503_STABLE" "$TREE"
        (cd "$TREE" && composer install --no-interaction --no-progress) > "$EVIDENCE/phpunit-composer.log" 2>&1
      fi
      "$HERE/dml-ddl.sh" "$TREE" "$EVIDENCE/dml-ddl-bridge" bridge
      if [ -n "${B8_MYSQL_NAME:-}" ]; then
        "$HERE/dml-ddl.sh" "$TREE" "$EVIDENCE/dml-ddl-mysql" mysql
        node "$HERE/dml-ddl-report.mjs" "$TREE" "bridge=$EVIDENCE/dml-ddl-bridge" "mysql=$EVIDENCE/dml-ddl-mysql" > "$OUT/dml-ddl-$ARM.json"
      else
        node "$HERE/dml-ddl-report.mjs" "$TREE" "bridge=$EVIDENCE/dml-ddl-bridge" > "$OUT/dml-ddl-$ARM.json"
      fi
      ;;
    identity)
      serve "$PLAY"
      node "$HERE/identity.mjs" --base "http://127.0.0.1:$PORT" --playground "$PLAY" --arm "$ARM" > "$EVIDENCE/identity.json"
      for BROWSER in ${BROWSERS:-firefox webkit}; do
        node "$HERE/identity.mjs" --browser "$BROWSER" --base "http://127.0.0.1:$PORT" --playground "$PLAY" --arm "$ARM" > "$EVIDENCE/identity-$BROWSER.json"
      done
      unserve
      ;;
    plugins)
      serve "$PLAY"
      node "$HERE/plugins.mjs" --base "http://127.0.0.1:$PORT" --arm "$ARM" --playground "$PLAY" --bridge-sha "$(checksum)" \
        --plugins "$HERE/plugins.json" --artifacts "$ROOT/artifacts/moodle" --out "$EVIDENCE/plugins" 2> "$EVIDENCE/plugins.log"
      unserve
      node "$HERE/summary.mjs" "$EVIDENCE/plugins/plugins-$ARM.json" > "$OUT/plugins-$ARM.json"
      ;;
    core)
      serve "$PLAY"
      node "$HERE/core-flows.mjs" --base "http://127.0.0.1:$PORT" --arm "$ARM" --playground "$PLAY" --bridge-sha "$(checksum)" \
        --plugins "$HERE/plugins.json" --artifacts "$ROOT/artifacts/moodle" --out "$EVIDENCE/core" 2> "$EVIDENCE/core.log"
      unserve
      node "$HERE/summary.mjs" "$EVIDENCE/core/core-$ARM.json" > "$OUT/core-$ARM.json"
      ;;
    depth)
      serve "$PLAY"
      for BROWSER in ${BROWSERS:-firefox webkit}; do
        echo "--- core $BROWSER $(date -u +%Y-%m-%dT%H:%M:%SZ)"
        node "$HERE/core-flows.mjs" --browser "$BROWSER" --base "http://127.0.0.1:$PORT" --arm "$ARM" --playground "$PLAY" --bridge-sha "$(checksum)" \
          --plugins "$HERE/plugins.json" --artifacts "$ROOT/artifacts/moodle" --out "$EVIDENCE/core-$BROWSER" 2> "$EVIDENCE/core-$BROWSER.log" || echo "run-arm: core flows in $BROWSER ended with an error"
        [ ! -f "$EVIDENCE/core-$BROWSER/core-$ARM.json" ] || node "$HERE/summary.mjs" "$EVIDENCE/core-$BROWSER/core-$ARM.json" > "$OUT/core-$ARM-$BROWSER.json"
        echo "--- plugins $BROWSER $(date -u +%Y-%m-%dT%H:%M:%SZ)"
        node "$HERE/plugins.mjs" --browser "$BROWSER" --base "http://127.0.0.1:$PORT" --arm "$ARM" --playground "$PLAY" --bridge-sha "$(checksum)" \
          --only "${DEPTH:-qtype_coderunner,theme_moove,qtype_stack,block_xp,mod_vpl,mod_customcert,block_configurable_reports,mod_checklist,block_completion_progress,mod_surveypro,mod_moodleoverflow,qtype_formulas,mod_coursecertificate,report_coursesize}" \
          --plugins "$HERE/plugins.json" --artifacts "$ROOT/artifacts/moodle" --out "$EVIDENCE/plugins-$BROWSER" 2> "$EVIDENCE/plugins-$BROWSER.log" || echo "run-arm: plugins in $BROWSER ended with an error"
        [ ! -f "$EVIDENCE/plugins-$BROWSER/plugins-$ARM.json" ] || node "$HERE/summary.mjs" "$EVIDENCE/plugins-$BROWSER/plugins-$ARM.json" > "$OUT/plugins-$ARM-$BROWSER.json"
      done
      unserve
      ;;
    together)
      serve "$PLAY"
      for BROWSER in ${BROWSERS:-chromium firefox webkit}; do
        node "$HERE/together.mjs" --browser "$BROWSER" --base "http://127.0.0.1:$PORT" --arm "$ARM" --playground "$PLAY" --bridge-sha "$(checksum)" \
          --plugins "$HERE/plugins.json" --artifacts "$ROOT/artifacts/moodle" --out "$EVIDENCE/together-$BROWSER" 2> "$EVIDENCE/together-$BROWSER.log" || echo "run-arm: together in $BROWSER ended with an error"
        [ ! -f "$EVIDENCE/together-$BROWSER/together-$ARM.json" ] || node "$HERE/summary.mjs" "$EVIDENCE/together-$BROWSER/together-$ARM.json" > "$OUT/together-$ARM-$BROWSER.json"
      done
      unserve
      ;;
    cases)
      # The statements of sql-cases.md, in the site; sql-cases.php sends them natively.
      serve "$PLAY"
      node "$HERE/sql-cases.mjs" --base "http://127.0.0.1:$PORT" --playground "$PLAY" --bridge-sha "$(checksum)" > "$OUT/sql-cases-$ARM.json" 2> "$EVIDENCE/sql-cases.log" ||
        echo "run-arm: the SQL cases ended with an error; see $EVIDENCE/sql-cases.log"
      unserve
      ;;
    baseline)
      SUITES="$EVIDENCE/suites/suites.json"
      [ ! -f "$EVIDENCE/suites-nosnap/suites.json" ] || SUITES="$SUITES,$EVIDENCE/suites-nosnap/suites.json"
      IDENTITY="$EVIDENCE/identity.json"
      [ ! -f "$EVIDENCE/identity-nosnap.json" ] || IDENTITY="$IDENTITY,$EVIDENCE/identity-nosnap.json"
      [ ! -f "$EVIDENCE/identity-nosnap-diagnostic.json" ] || IDENTITY="$IDENTITY,$EVIDENCE/identity-nosnap-diagnostic.json"
      NOSNAP="$ROOT/arms/$ARM/moodle-playground-nosnap"
      if [ -d "$NOSNAP" ]; then
        node "$HERE/baseline.mjs" --playground "$PLAY" --bridge "$BRIDGE" --arm "$ARM" --nosnap "$NOSNAP" --suites "$SUITES" --identity "$IDENTITY" > "$OUT/baseline-$ARM.json"
      else
        node "$HERE/baseline.mjs" --playground "$PLAY" --bridge "$BRIDGE" --arm "$ARM" --suites "$SUITES" --identity "$IDENTITY" > "$OUT/baseline-$ARM.json"
      fi
      ;;
    *)
      echo "run-arm: unknown step $STEP" >&2
      exit 2
      ;;
  esac
done
echo "=== done $(date -u +%Y-%m-%dT%H:%M:%SZ)"
