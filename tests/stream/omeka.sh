#!/bin/sh
# Use only the three pinned, public releases, in a new private installation.
set -eu
umask 077
if [ "$#" -ne 4 ]; then
    echo 'Usage: sh tests/stream/omeka.sh <installed copy> <omeka-s-4.3.0.zip> <Common-3.4.98.zip> <EasyAdmin-3.4.55.zip>' >&2
    exit 2
fi
php_bin=$(command -v "${PHP:-php}")
verify() {
    "$php_bin" -r 'exit(hash_file("sha256", $argv[1]) === $argv[2] ? 0 : 1);' "$1" "$2"
}
verify "$2" b2412ba666acd5de9f6e85508878dfc819e4c202d986b16ea1ca0f8de09a2815
verify "$3" 1a1b8de76f9ec42887732aa2d943df3ca83b24fc0d5ea83b107f0be532802caf
verify "$4" 6ae2d644e7a7bdb993cbb2f24a5ffb7a30bcd884f8a3eea1bc6d3add15bdd66b
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
touch "$work/.mysql-shim-fixture"
unzip -q "$2" -d "$work"
unzip -q "$3" -d "$work/omeka-s/modules"
unzip -q "$4" -d "$work/omeka-s/modules"
unset OMEKA_DB_CONNECTION_URL
password=$("$php_bin" -r 'echo bin2hex(random_bytes(24));')
for phase in install Common EasyAdmin create backup restore reopen; do
    CURSOR_FIXTURE_PASSWORD="$password" "$php_bin" -d memory_limit=512M \
        "$(dirname "$0")/omeka.php" "$1" "$work" "$phase"
done
