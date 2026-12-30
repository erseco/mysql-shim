#!/bin/sh
# Moodle's own database tests (core_dml, core_ddl) in a disposable Moodle tree.
#
# Usage: dml-ddl.sh <moodle-tree> <output-dir> bridge|mysql
#
#   <moodle-tree>  A Moodle source that the Playground build has patched (so it has the
#                  driver and the bridge under lib/dml/mysql_shim), with "composer install"
#                  run in it. It gets a config.php and two test-only driver files.
#   bridge         Moodle's MySQL driver on the bridge, wired as the Playground wires it.
#   mysql          The same tests on a real MySQL server: B8_MYSQL_HOST, B8_MYSQL_PORT,
#                  B8_MYSQL_USER, B8_MYSQL_PASS, B8_MYSQL_NAME. The database must exist
#                  and be for this only: the tests create and drop tables in it.
#
# One PHPUnit process at a time. The totals come from the driver as it is; then three tests
# run once more with a subclass that writes down every statement and its answer.

set -eu

TREE=$(CDPATH= cd -- "${1:?Usage: $0 <moodle-tree> <output-dir> bridge|mysql}" && pwd)
mkdir -p "${2:?}"
OUT=$(CDPATH= cd -- "$2" && pwd)
B8_BACKEND=${3:?bridge or mysql}
HERE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
PHP=${PHP_BIN:-php}
PUB=$([ -d "$TREE/public/lib/dml" ] && echo public/ || echo "")

B8_DATA="$OUT/data"
export B8_BACKEND B8_DATA
mkdir -p "$B8_DATA/moodledata" "$B8_DATA/phpunitdata" "$OUT/php-ini"
# For this PHP and for the ones that Moodle's init starts: what its environment check
# asks for, and the memory limit of the run.
printf 'max_input_vars=5000\nmemory_limit=1G\n' > "$OUT/php-ini/b8.ini"
PHP_INI_SCAN_DIR=":$OUT/php-ini"
export PHP_INI_SCAN_DIR

cp "$HERE/phpunit/config.php" "$TREE/config.php"
cp "$HERE/phpunit/observed.php" "$TREE/${PUB}lib/dml/b8_observed.php"
cp "$HERE/phpunit/mysqli_sqliteobserved_moodle_database.php" "$HERE/phpunit/mysqli_nativeobserved_moodle_database.php" "$TREE/${PUB}lib/dml/"

cd "$TREE"
# B8_OBSERVE_ONLY=1 runs only the observed tests, on the site that an earlier run made.
[ -n "${B8_OBSERVE_ONLY:-}" ] || {
echo "--- init $(date -u +%Y-%m-%dT%H:%M:%SZ)"
"$PHP" -d memory_limit=1G "${PUB}admin/tool/phpunit/cli/init.php" > "$OUT/init.log" 2>&1 || { tail -20 "$OUT/init.log"; exit 1; }
tail -2 "$OUT/init.log"
}

for SUITE in ${B8_OBSERVE_ONLY:+} ${B8_OBSERVE_ONLY:-dml ddl}; do
  [ "$SUITE" != 1 ] || break
  echo "--- $SUITE $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  "$PHP" -d memory_limit=1G vendor/bin/phpunit --log-junit "$OUT/$SUITE.xml" \
    "${PUB}lib/$SUITE/tests/${SUITE}_test.php" > "$OUT/$SUITE.log" 2>&1 || true
  grep -E "^(OK|Tests:|FAILURES|ERRORS)" "$OUT/$SUITE.log" || tail -5 "$OUT/$SUITE.log"
done

observe() {
  rm -f "$OUT/$3.jsonl"
  B8_OBSERVE="$OUT/$3.jsonl" "$PHP" -d memory_limit=1G vendor/bin/phpunit --filter "::$2\$" \
    "${PUB}lib/$1/tests/${1}_test.php" > "$OUT/$3.log" 2>&1 || true
  grep -E "^(OK|Tests:|FAILURES|ERRORS)" "$OUT/$3.log" || tail -5 "$OUT/$3.log"
}
echo "--- observed $(date -u +%Y-%m-%dT%H:%M:%SZ)"
observe dml test_sql_equal sql-equal
observe ddl test_change_field_precision change-field-precision
observe dml test_unique_index_collation_trouble unique-index-collation
echo "--- done $(date -u +%Y-%m-%dT%H:%M:%SZ)"
