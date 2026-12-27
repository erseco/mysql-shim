#!/bin/sh
# Usage: moodle.sh <backend> <archive.tar> <vendor.tar or -> <dist> [adapter or mysqlnd Session]
set -eu
src=$(cd "$(dirname "$0")" && pwd)
export LAB_BACKEND="$1"
export LAB_DIST="$4"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/data" "$work/site"
site=$work/site
tar --no-same-owner -xf "$2" -C "$site"
public=$site
if test -d "$site/public"; then
    public=$site/public
    tar --no-same-owner -xf "$3" -C "$site"
fi
test ! -e "$site/config.php"
cp "$src/moodle-config.php" "$site/config.php"
case "$LAB_BACKEND" in
    portable)
        cp "$5" "$public/lib/dml/mysqli_sqlite_moodle_database.php"
        ln -s "$LAB_DIST" "$public/lib/dml/mysql_shim"
        ;;
    mysqli)
        export LAB_SESSION="$src/Session.php"
        ;;
    mysqlnd)
        export LAB_SESSION="$5"
        ;;
    *) exit 2 ;;
esac
LAB_PASS=$(php -r 'echo "Q!9" . bin2hex(random_bytes(16));')
export LAB_PASS
start=$(date +%s)
php -d max_input_vars=5000 -d memory_limit=768M "$site/admin/cli/install_database.php" \
    --agree-license --adminuser=admin --adminemail=admin@example.invalid --fullname='Native lab' --shortname=lab \
    --adminpass="$LAB_PASS"
echo "Installer elapsed seconds $(( $(date +%s) - start ))"
for phase in exercise reopen; do
    php -d max_input_vars=5000 -d memory_limit=768M "$src/moodle-workflow.php" "$site" "$phase"
done
