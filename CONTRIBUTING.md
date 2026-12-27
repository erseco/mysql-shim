# Contributing

A fix that is good for every user of the
[WordPress translator](https://github.com/WordPress/sqlite-database-integration) goes there first. Here it is
a patch until a release has it: see [what is waiting there](docs/upstream-status.md).

What a server does has to be tried on a server, and not remembered.

## Checks

```sh
composer install
composer test             # PHPUnit
composer lint             # coding standard; composer fix applies it
composer analyse          # PHPStan
composer mutation         # Infection; needs pcov or Xdebug
composer mutation -- --git-diff-lines --git-diff-base=origin/main   # only the lines that change, as in a pull request
```

A pull request only has mutants for the lines of `src/` that it changes, and `main` for all the code.
To test all of it before a merge, for example with a new version of Infection, run the
workflow by hand: `gh workflow run ci.yml --ref <branch>`.

## The translator

`translator/` is the pinned release of the WordPress translator with our patches. Nobody edits it by
hand: change `bin/patch-translator.php` and the date in it, or the version in `bin/build-translator.sh`,
run `bin/build-translator.sh` and commit the result. CI builds it again and compares every byte.

## The package

`tests/consumer/run.sh` installs the last commit as an unrelated project does, in nine ways, and uses it.

## What a statement answers

Every change to what a statement does needs a test that runs it on both paths
(`passthrough` on and off) and expects the same rows: see the equivalence
corpus in `tests/EngineTest.php`.

`tests/reference/` holds what a real server answers to the statements of
`cases.php` and to the lists of `scripts.php`, each of which runs on a database
of its own. After adding one, record the answers again:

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
