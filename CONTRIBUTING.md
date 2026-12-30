# Contributing

Send generic fixes to the [WordPress translator](https://github.com/WordPress/sqlite-database-integration)
first. Track any temporary local patch in [upstream status](docs/upstream-status.md).

## Checks

```sh
composer validate --strict
composer install
composer test             # PHPUnit
composer lint             # check coding standards
composer analyse          # PHPStan
composer mutation         # Infection requires pcov or Xdebug; all the code, see below
composer mutation -- --git-diff-lines --git-diff-base=origin/main   # only the lines that change
```

`composer install` needs PHP 8.4.1 or later: the lock file has three Symfony packages for the linter that ask
for it. With PHP 8.1 to 8.3, leave the tools out as CI does, and do not commit what that changes:

```sh
composer remove --dev --no-update friendsofphp/php-cs-fixer phpstan/phpstan infection/infection
composer update
```

After that, run only `composer test`. `composer analyse` still starts, because another package brings PHPStan,
and with PHP 8.3 it reports nine errors that are not there: it does not know the class `Pdo\Sqlite`.

`composer mutation` without arguments changes all the code, with every core and with no memory limit for
Infection itself. CI splits it in parts, since all of it takes almost three hours in one job, and sets
`memory_limit=512M`, because some mutants never stop asking for memory. For a change, the command with
`--git-diff-lines` is enough.

Pull requests run mutation tests on changed lines in `src/`. Main runs the full matrix.
Use `gh workflow run ci.yml --ref <branch>` for a full pre-merge run. A pull request has to kill 90% of the
mutants of the lines that it changes, and Codecov asks that 90% of those lines are covered. CI runs the command above, with
`HEAD^1` as the base, after `git config diff.renames false`, because Infection leaves out a file with a new name, and with
`--ignore-msi-with-no-mutations`, for a change without PHP in `src/`.

A change in `src/` or `translator/` also runs `native-apps.yml`, which starts FacturaScripts in Chromium with the
library, and `native-profile.yml`, which checks the cursors in PHP and in PHP-WASM, and an index that PHP 8.3
writes and PHP 8.4 reads. The public demo is in `site/`; `pages.yml` has the commands that build it and check
it in Chromium.

## The translator

Regenerate `translator/` from the pinned WordPress release. Edit the patch inputs
and dated notice, run `sh bin/build-translator.sh` and commit the generated tree.
CI checks every byte against a fresh build. See [ADR 0004](docs/adr/0004-distribute-the-patched-translator.md).

## The package

`sh tests/consumer/run.sh` checks ten installations of the current commit in unrelated
projects. It verifies source, dist, optional Doctrine, autoload modes, file reopening
and streaming under a 32 MiB PHP limit. Run it from a full checkout.

## A release

Create a GitHub release with a `vX.Y.Z` tag and the files of `sh bin/build-release.sh X.Y.Z <directory>`. Packagist
reads the tag, and `publish.yml` sends the same PHP files to npm. The Docker images that use the library take
the latest 0.3 the next time that they are built. For another minor version, change the `^0.3` of their `Dockerfile`.

## What a statement answers

Test each behavior on both paths with `passthrough` on and off.
The equivalence corpus lives in `tests/EngineTest.php`.

PHP's Unicode case map affects persisted SQLite indexes using `mysql_fold`.
Run `php8.3 tests/collation-index.php php8.3` as a control, then
`php8.4 tests/collation-index.php php8.3` on a disposable fixture. Those are the names of the two
binaries in Debian and Ubuntu: elsewhere, give their paths. PHP 8.4
considers U+1C89 and U+1C8A equal. An older unique index can miss a row or
return a different order from a scan. Keep the case map consistent across
readers and writers and check for collisions without using the index before
planning any rebuild.

`tests/reference/` holds what a real server answers to the statements of
`cases.php` and to the lists of `scripts.php`, each of which runs on a database
of its own. After adding one, record the answers again, with a PHP that has `pdo_mysql`:

```sh
docker run --rm -d --name shim-reference -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=shim \
  -p 127.0.0.1:33999:3306 mariadb:11.8
php tests/reference/record.php 'mysql:host=127.0.0.1;port=33999;dbname=shim' root x
```

`dates.php` makes thousands of statements that compare dates, in every place where
a column may be. Only what MariaDB and MySQL answer alike counts, so it needs both:

```sh
docker run --rm -d --name shim-reference-mysql -e MYSQL_ROOT_PASSWORD=x -p 127.0.0.1:33998:3306 mysql:8.4
php tests/reference/record-dates.php 'mysql:host=127.0.0.1;port=33999' 'mysql:host=127.0.0.1;port=33998' root x
```

`tests/differential/` holds statements that Moodle, Omeka S and FacturaScripts send, with what MySQL 8.4 and
MariaDB 11.8 answer to each one, and the list of the ones that the library answers in another way. A change
that fixes one of them takes it out of that list, and one that adds a difference has to write it there.
[How to add a scenario and record it](tests/differential/README.md).
