#!/bin/sh
# Install the package as an unrelated project does, and use it.
#
# Usage: tests/consumer/run.sh [commit or tag] [mode ...]      (default: HEAD, and every mode)
#
# It makes what Packagist and GitHub give: the metadata in composer.json, the ZIP of `git archive` (GitHub makes
# its own in the same way, with .gitattributes) and the repository. Then each mode is a new project, with a home
# and a cache of its own. Without Doctrine, Packagist is off: nothing else may be needed.
# Needs git, PHP and Composer. PHP=<binary> and COMPOSER_BIN=<file> choose them. KEEP=1 leaves the projects there.

set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
REF=${1:-HEAD}
[ $# -eq 0 ] || shift
[ $# -gt 0 ] || set -- plain no-dev no-scripts no-dev-no-scripts dist source optimized authoritative lock doctrine
PHP=${PHP:-php}
COMPOSER_BIN=${COMPOSER_BIN:-$(command -v composer)}
# COMPOSER names another composer.json.
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR COMPOSER_AUTH COMPOSER_ROOT_VERSION
# In a container the checkout may belong to another user.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="$ROOT" COMPOSER_ALLOW_SUPERUSER=1

# In two steps: without a directory, `cd ""` stays here, and the trap would delete it.
WORK=$(mktemp -d "${TMPDIR:-/tmp}/consumer.XXXXXX")
WORK=$(CDPATH= cd -- "$WORK" && pwd -P)
if [ -z "${KEEP:-}" ]; then
  trap 'chmod -R u+w "$WORK"; rm -rf "$WORK"' EXIT
else
  echo "External projects in $WORK"
fi

SHA=$(git -C "$ROOT" rev-parse "$REF^{commit}")
git -C "$ROOT" archive --format=zip --prefix="package-$SHA/" -o "$WORK/dist.zip" "$SHA"
git -C "$ROOT" show "$SHA:composer.json" > "$WORK/composer.json"
cp "$ROOT/tests/consumer/check.php" "$WORK/check.php"
NAME=$("$PHP" -r '
    [, $work, $sha, $root] = $argv;
    $package = json_decode(file_get_contents("$work/composer.json"), true, 512, JSON_THROW_ON_ERROR);
    $package += ["version" => "99.0.0", "dist" => ["type" => "zip", "url" => "file://$work/dist.zip", "reference" => $sha], "source" => ["type" => "git", "url" => $root, "reference" => $sha]];
    mkdir("$work/repository");
    file_put_contents("$work/repository/packages.json", json_encode(["packages" => [$package["name"] => ["99.0.0" => $package]]], JSON_THROW_ON_ERROR));
    echo $package["name"];
' "$WORK" "$SHA" "$ROOT")
if [ "$REF" = HEAD ] && [ "$NAME" != "erseco/mysql-sqlite-bridge" ]; then
  echo "Expected the bridge package in the candidate archive, found $NAME." >&2
  exit 1
fi

composer() {
  COMPOSER_HOME="$PROJECT.home" COMPOSER_CACHE_DIR="$PROJECT.cache" "$PHP" "$COMPOSER_BIN" --no-interaction --working-dir="$PROJECT" "$@" >> "$PROJECT.log" 2>&1 \
    || { cat "$PROJECT.log"; echo "FAIL $MODE: composer $*"; exit 1; }
}
files() { (cd "$PROJECT/vendor" && find . -type f -exec cksum {} + | sort); }

for MODE in "$@"; do
  PROJECT="$WORK/$MODE"
  mkdir -p "$PROJECT" "$PROJECT.home" "$PROJECT.away"
  : > "$PROJECT.log"
  OTHERS=', {"packagist.org": false}'
  [ "$MODE" != doctrine ] || OTHERS=
  printf '{"name": "stranger/project", "version": "1.0.0", "repositories": [{"type": "composer", "url": "file://%s/repository"}%s]}\n' "$WORK" "$OTHERS" > "$PROJECT/composer.json"

  KIND=dist
  case $MODE in
    plain) composer require "$NAME"; composer install ;;
    no-dev) composer require --no-install "$NAME"; composer install --no-dev ;;
    no-scripts) composer require --no-install "$NAME"; composer install --no-scripts ;;
    no-dev-no-scripts) composer require --no-install "$NAME"; composer install --no-dev --no-scripts ;;
    dist) composer require --no-install "$NAME"; composer install --prefer-dist ;;
    source) composer require --no-install "$NAME"; composer install --prefer-source; KIND=source ;;
    optimized) composer require "$NAME"; composer dump-autoload --optimize ;;
    authoritative) composer require "$NAME"; composer dump-autoload --classmap-authoritative ;;
    lock) composer require "$NAME"; rm -rf "$PROJECT/vendor" "$PROJECT.cache"; composer install --no-plugins ;;
    doctrine) composer require "$NAME" 'doctrine/dbal:^2.13.9' ;;
    *) echo "There is no mode $MODE." >&2; exit 2 ;;
  esac
  "$PHP" -r '
    [, $project, $name, $kind, $sha] = $argv;
    $installed = json_decode(file_get_contents("$project/vendor/composer/installed.json"), true, 512, JSON_THROW_ON_ERROR);
    $package = array_column($installed["packages"], null, "name")[$name];
    if ($package["installation-source"] !== $kind || $package[$kind]["reference"] !== $sha) {
        throw new RuntimeException("Expected $name from $kind at $sha");
    }
  ' "$PROJECT" "$NAME" "$KIND" "$SHA"
  if [ "$KIND" = dist ]; then
    test ! -e "$PROJECT/vendor/$NAME/tests"
    test ! -e "$PROJECT/vendor/$NAME/.github"
    test ! -e "$PROJECT/vendor/$NAME/site"
  fi
  test -s "$PROJECT/vendor/$NAME/translator/LICENSE"
  test -s "$PROJECT/vendor/$NAME/THIRD-PARTY-NOTICES.txt"

  files > "$PROJECT.before"
  chmod -R a-w "$PROJECT"
  # From another directory, in two processes, and without a way to the network.
  for RUN in 1 2; do
    printf '%s, process %s: ' "$MODE" "$RUN"
    (cd "$PROJECT.away" && "$PHP" -d memory_limit=32M -d allow_url_fopen=0 -d disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client \
      "$WORK/check.php" "$PROJECT" "$PROJECT.away/app.sqlite" "$MODE") || { echo "FAIL $MODE"; exit 1; }
  done
  files | cmp - "$PROJECT.before" || { echo "FAIL $MODE: vendor changed"; exit 1; }
done
echo "PASS $NAME $SHA: $*"
