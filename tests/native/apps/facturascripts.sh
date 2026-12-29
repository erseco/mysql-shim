#!/bin/sh
# The standard application job uses only portable PHP. An isolated experiment
# can supply its own modules to the same assertions, without a branch checkout.
set -eu
source_dir=$(cd "$1" && pwd)
app=$(cd "$(dirname "$0")" && pwd)
root=$(cd "${BRIDGE_ROOT:-$app/../../..}" && pwd)
library=$(git -C "$root" rev-parse HEAD)
revision=6c99723e57d2859622ae6ecc010426ee53b34312
test "$(git -C "$source_dir" rev-parse HEAD)" = "$revision"
if [ -n "${MODULE:-}${ENABLE:-}" ]; then
  test -d "$MODULE"
  test -f "$ENABLE"
fi
if [ -n "${MYSQLND_MODULES:-}${MYSQLND_SESSION:-}" ]; then
  test -d "$MYSQLND_MODULES"
  test -f "$MYSQLND_SESSION"
fi
mkdir "$2"
work=$(cd "$2" && pwd)
host=$work/playground
git init --quiet -b feature/app-probe "$host"
git -C "$host" fetch --quiet --no-tags --depth 1 "$source_dir" "$revision"
git -C "$host" checkout --quiet --detach "$revision"
# This revision has the global mysqli class that is now part of the library.
cp "$root/mysqli.php" "$host/php/mysqli.php"
perl -pi -e 's/ && \$path !== .\.\/mysqli\.php.//' "$host/tests/e2e/fixtures/MysqlShimProbe/probe.php"
(
  cd "$host"
  npm ci --ignore-scripts --no-audit --no-fund
  if [ "${BRIDGE_INSTALL_CHROMIUM:-0}" = "1" ]; then
    node_modules/.bin/playwright install --with-deps chromium
  fi
  npm run build:version
  npm run sync-browser-deps
  npm run prepare-runtime
  # The host normally discovers the latest stable version from response headers.
  # Pin only this copy, then use its standard bundler and source directory.
  curl --fail --silent --show-error --location \
    https://facturascripts.com/DownloadBuild/1/2026.85 --output core.zip
  echo 'e14bc202babcc58896282b0897745399036a8312831e6c6e55da1eca038512d2  core.zip' | shasum -a 256 -c -
  unzip -q core.zip -d .cache/facturascripts-source
  mv .cache/facturascripts-source/facturascripts .cache/facturascripts-source/release-2026.85
  printf '%s\n' '#!/bin/sh' 'echo 2026.85' > scripts/detect-official-versions.sh
  MYSQL_SHIM_DIR="$root" npm run bundle
)
check_frontend() {
  node "$app/qualify.mjs" "$work/$1" "$work/$1-ready" "$1" "$library" 2026.85
  node "$app/run.mjs" "$work/$1-ready" chromium suite
}

features=${BRIDGE_FEATURES:-}
unset BRIDGE_PROFILE BRIDGE_FEATURES BRIDGE_PACKAGE_STAGE BRIDGE_EXPRESSIONS_REVISION
export BRIDGE_DIST="$work/dist" BRIDGE_LINK_PACKAGES=1
sh "$root/bin/build-dist.sh" "$BRIDGE_DIST"
node "$app/prepare.mjs" facturascripts "$host" "$work/control"
check_frontend control
if [ -n "${MODULE:-}" ]; then
  BRIDGE_FEATURES="$features" BRIDGE_PACKAGE_STAGE="$work/control" \
    node "$app/prepare.mjs" facturascripts "$host" "$work/native" "$MODULE" "$ENABLE"
  check_frontend native
fi
if [ -n "${MYSQLND_MODULES:-}" ]; then
  node "$app/driver.mjs" "$work/control" "$work/official" mysqlnd "$MYSQLND_MODULES" "$MYSQLND_SESSION"
  check_frontend official
fi
