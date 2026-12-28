#!/bin/sh
# Stage the three portable controls and only explicitly supplied alternatives.
# Use separate absolute input paths, as documented in VARIANTS.md.
set -eu
app=$1
host=$2
output=$3
case "$app" in
    moodle) versions="4.5 5.3" ;;
    facturascripts) versions=2026.85 ;;
    omeka-s) versions=4.3.0 ;;
    *) exit 2 ;;
esac
test -d "$DIST_PUBLISHED"
test -d "$DIST_P33"
test -d "$DIST_EXPR"
if [ -n "${MODULE:-}${ENABLE:-}" ]; then
    test -d "$MODULE"
    test -f "$ENABLE"
fi
if [ -n "${MYSQLND_MODULES:-}${MYSQLND_SESSION:-}" ]; then
    test -d "$MYSQLND_MODULES"
    test -f "$MYSQLND_SESSION"
fi
mkdir "$output"
here=$(cd "$(dirname "$0")" && pwd)
unset BRIDGE_PROFILE BRIDGE_PACKAGE_STAGE BRIDGE_FEATURES BRIDGE_EXPRESSIONS_REVISION
export BRIDGE_LINK_PACKAGES=1

prepare() {
    label=$1
    dist=$2
    expected=$3
    shift 3
    BRIDGE_DIST="$dist" node "$here/prepare.mjs" "$app" "$host" "$output/$label" "$@"
    node -e '
      const meta = JSON.parse(require("node:fs").readFileSync(process.argv[1]));
      for (const stage of [meta,meta.legacy].filter(Boolean))
        require("node:assert/strict").equal(stage.installed_sha256,process.argv[2]);
    ' "$output/$label/bridge.json" "$expected"
}

driver() {
    node "$here/driver.mjs" "$output/$1" "$output/$2" mysqlnd "$MYSQLND_MODULES" "$MYSQLND_SESSION"
}

qualify() {
    for version in $versions; do
        node "$here/qualify.mjs" "$output/$1" "$output/$version/$1" "$1" "$2" "$version"
    done
}

prepare published "$DIST_PUBLISHED" 905f6b0dc67176a1b94353139c3a5c3493dc26916b5ef2e2cff6d0b83f7a0790
export BRIDGE_PACKAGE_STAGE="$output/published"
prepare p33 "$DIST_P33" d8ca1af1cc55d30d7b716b5550cdf1e23f1ea97d4e8b06328ed1f91fd48fd7f6
prepare expressions "$DIST_EXPR" 98804be4df6a5b592d327a902b65e2ab99c6b51a188b494e02bcaf0abc22b1fa
if [ -n "${MODULE:-}" ]; then
    export BRIDGE_FEATURES=scan,classify,expressions,functions,collations,unicode
    prepare p33-c "$DIST_P33" 88c2244f832754ddbd23f6cf6abbb1337a322a7e8fd5c18b1aedd86c45e4fddf "$MODULE" "$ENABLE"
    prepare accel "$DIST_EXPR" 3664157ce534e9b0f67360deb352ff8bb141a165a89905b173b439502450e533 "$MODULE" "$ENABLE"
fi
if [ -n "${MYSQLND_MODULES:-}" ]; then
    driver p33 p33-mysqlnd
    driver expressions mysqlnd
    if [ -n "${MODULE:-}" ]; then
        driver p33-c p33-combined
        driver accel combined
    fi
fi
for version in $versions; do mkdir "$output/$version"; done
qualify published 3c08a10e6c434af2dc368ac6776fbc926cb02e3d
base=b853f94f8cda19acdaca62733eefdd01264a355a
for arm in p33 p33-c p33-mysqlnd p33-combined; do
    if [ -d "$output/$arm" ]; then qualify "$arm" "$base"; fi
done
export BRIDGE_EXPRESSIONS_REVISION=de9cf49628d90cc8becedead74855171f4bc58aa
for arm in expressions accel mysqlnd combined; do
    if [ -d "$output/$arm" ]; then qualify "$arm" "$base"; fi
done
