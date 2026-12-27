# mysql-sqlite-bridge

[![CI](https://github.com/erseco/mysql-shim/actions/workflows/ci.yml/badge.svg)](https://github.com/erseco/mysql-shim/actions/workflows/ci.yml)
[![Coverage](https://codecov.io/gh/erseco/mysql-shim/graph/badge.svg)](https://codecov.io/gh/erseco/mysql-shim)
[![Mutation score: 90% or more](https://img.shields.io/badge/mutation%20score-%E2%89%A5%2090%25-brightgreen)](infection.json5)
[![PHPStan level 5](https://img.shields.io/badge/PHPStan-level%205-brightgreen)](phpstan.neon.dist)
[![PHP 8.1 or later](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777bb4)](composer.json)
[![Dependabot](https://img.shields.io/badge/Dependabot-enabled-025e8c?logo=dependabot)](.github/dependabot.yml)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

**Run PHP applications written for MySQL on a SQLite file, without a MySQL server.** It answers their SQL
inside PHP, native or in WebAssembly, through a connection like `mysqli`, a driver for Doctrine DBAL 2.13,
or a class of its own.

It is **unofficial**, and built on the
[WordPress MySQL-on-SQLite translator](https://github.com/WordPress/sqlite-database-integration), which it
includes with fixes. It is for one user at a time: local development, tests, demos, and applications that
run in the browser. It is not a MySQL server.

> This is the new name of **mysql-shim**. The repository still has the old one, and the PHP namespace stays
> `MysqlShim\`. It is not on Packagist yet: see [Installing](#installing).

![Time to run the SQL of a whole session in PHP-WASM. Moodle 5.3: 32.1 s, and 170.7 s with the translator alone. FacturaScripts 2026.85: 13.8 s and 65.4 s. Omeka S 4.3: 21.7 s and 56.7 s.](docs/performance.svg)

It exists because three applications run in the browser with their own MySQL code:
[moodle-playground](https://github.com/ateeducacion/moodle-playground),
[omeka-s-playground](https://github.com/ateeducacion/omeka-s-playground) and
[facturascripts-playground](https://github.com/erseco/facturascripts-playground). The SQLite mode of the
Docker image [alpine-omeka-s](https://github.com/erseco/alpine-omeka-s) uses it too.

## When to use it

| | Choose it when |
|---|---|
| **PDO SQLite**, without a translation | You write the SQL, or your framework already supports SQLite. Nothing is faster or simpler. |
| [**The WordPress component**](https://github.com/WordPress/sqlite-database-integration/tree/trunk/packages/mysql-on-sqlite) | You run WordPress, or an application that uses PDO without prepared statements. More people maintain it. |
| **This library** | The application is written for MySQL, sends its SQL through `mysqli`, Doctrine DBAL 2.13 or one class of its own, and has one user at a time. |
| **MySQL or MariaDB** | Several people write at once, the data matters, or you need an answer that is exactly the one of MySQL. |

It is not for production sites with many users, and it was not tested there.

## Installing

PHP 8.1 or later with integers of 64 bits, which PHP-WASM has, and `pdo_sqlite`, `mbstring` and `ctype`.
SQLite 3.37 or later; the last day of a month in `DATE_ADD()` needs 3.46.

**With Composer.** The package is not on Packagist yet, so Composer has to know the repository:

```sh
composer config repositories.mysql-sqlite-bridge vcs https://github.com/erseco/mysql-shim
composer require erseco/mysql-sqlite-bridge:dev-main
```

Do not ask for a version: every one before 0.3.0 installs without an error, but does not work through
Composer.

Nothing is downloaded or changed after that. The translator is [in the
package](docs/adr/0003-distribute-the-patched-translator.md), and it needs no script, plugin or other package.

**Without Composer**, copy the library from a checkout, or take the ZIP of a [release](../../releases), and
`require` the `autoload.php` of the copy:

```sh
bin/build-dist.sh <directory>
```

With Xdebug on, a long statement can go over `xdebug.max_nesting_level` (256) and fails with error 1105.
Raise it, or set `xdebug.mode=off`.

## Using it

```php
require 'vendor/autoload.php';

$engine = MysqlShim\Engine::open('/path/to/app.sqlite'); // or ':memory:'
$engine->query('CREATE TABLE example (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL)');
$engine->query("INSERT INTO example (title) VALUES ('Hello')");

$result = $engine->query('SELECT * FROM example');
$result->columns; // the names
$result->rows;    // [[1, 'Hello']]
```

A statement that fails throws `MysqlShim\QueryException`, with the `errno` and the `SQLSTATE` of MySQL.

`Engine::open()` takes these options in its second argument: `database` (the name that the application
expects), `mysql_version` (an integer, such as `80400`), `sql_mode`, `variables` (answers for
`SHOW VARIABLES` and `@@name`), `pragmas` (for SQLite), `passthrough` (`false` sends every statement through
the translator) and `translator` (the path of another `load.php`).

**Like `mysqli`:**

```php
$db = new MysqlShim\Mysqli\Connection($engine, '8.4.0');
$row = $db->query('SELECT title FROM example WHERE id = 1')->fetch_assoc();
```

It has the part of `mysqli` that the driver of Moodle uses. It is not the extension: it does not extend its
classes, and has no `prepare()`.

**With Doctrine DBAL 2.13**, which Omeka S uses. Not with DBAL 3 or 4: their interfaces are others.

```php
$connection = Doctrine\DBAL\DriverManager::getConnection([
    'driverClass' => MysqlShim\Doctrine\Dbal2\Driver::class,
    'path' => '/path/to/app.sqlite',
    'dbname' => 'app',
]);
$connection->fetchOne('SELECT title FROM example WHERE id = ?', [1]);
```

**In PHP-WASM**, put the copy that `bin/build-dist.sh` makes in the file system of PHP and `require` its
`autoload.php`. The playgrounds do it when they build their bundle: see the
[script of moodle-playground](https://github.com/ateeducacion/moodle-playground/blob/main/scripts/fetch-mysql-shim.sh).

## What was tested

| | |
|---|---|
| PHP | 8.1 to 8.5: the whole suite on Ubuntu, and the installation with Composer on Ubuntu and Alpine, in every pull request |
| PHP-WASM | 8.1 to 8.4, by hand: the recorded answers, in Node. The playgrounds run their own tests in Chromium, Firefox and WebKit |
| Answers | More than 1,300 statements, in two ways of running them, against those of MySQL 8.4 and MariaDB 11.8 |
| Applications | A recorded session of Moodle 5.3, Omeka S 4.3 and FacturaScripts 2026.85, from the installation on. They leave the same data as on a real server, apart from the ids in one table of statistics |
| Doctrine DBAL | 2.13.9 |
| Not tested | Other applications, several users at once, and PHP with integers of 32 bits |

Next to the WordPress component, release 3.2.1, in the same three sessions. They are the applications that
this library was made for:

| | This library | The component alone |
|---|---|---|
| Interface | `mysqli`-like, Doctrine DBAL 2.13, its own | PDO; `prepare()` is not there |
| Statements that it refuses more than the other, of 245,380 | None | 12,287 |
| Tables with other data at the end, of 615 | 0, without counting those ids | 14 |
| Time in PHP-WASM | 14 to 32 s | 57 to 171 s |

## How it works

```mermaid
flowchart TD
  M["Mysqli\Connection"] --> E[Engine]
  D["Doctrine\Dbal2\Driver"] --> E
  E --> R["Rewrite what SQLite reads in another way"]
  R -->|"SQLite reads it like MySQL"| S[(SQLite file)]
  R -->|"DDL, information_schema, the rest"| T["WordPress translator, with fixes"]
  T --> S
```

Most statements go straight to SQLite, and that is why it is fast: in PHP-WASM a `SELECT` by primary key
takes 57 µs, instead of 981 with the translator. [Every step](docs/how-it-works.md), and [all the
numbers](docs/performance.md), also where it is slower.

It is a transitional library. Generic fixes go to WordPress first, and leave this repository when a release
has them: see [why it exists](docs/adr/0001-keep-a-small-transitional-library.md) and [what is waiting
there](docs/upstream-status.md).

## Known differences from MySQL

The ones that matter most. [The complete list](docs/known-differences.md) is long: read it before you trust
an application to it.

- There is one connection. Locks are always granted, and nothing waits.
- `=`, `IN`, `GROUP BY`, `DISTINCT` and unique keys only ignore the case of ASCII letters: `name = 'Jose'`
  does not find `José`. `LIKE` and `ORDER BY` do ignore the accents.
- The length of a `VARCHAR` and the range of a number are not enforced, and there are no unsigned numbers.
- `DATETIME`, `TIMESTAMP` and `TIME` columns do not keep the fraction of a second.
- There are no views, triggers, routines or events, and a generated column is an error.
- `MATCH … AGAINST` finds the words that InnoDB finds, but has no relevance order and ignores parentheses.
- `WITH ROLLUP`, `= ANY (…)`, an `UPDATE` that writes to two tables, and most spatial functions are errors.
- Affected rows count what a statement matched, and not only what it changed.

## Versions

Below 1.0, a new minor version may break things. `Engine`, `Result`, `QueryException` and the classes in
`Mysqli` and `Doctrine\Dbal2` are for applications. The other classes may change in any version.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Report a wrong answer with the statements that give it and what MySQL
answers, in the [issues](../../issues).

## Licence

[GPL-2.0-or-later](LICENSE), like the translator, so that a fix can move there. The translator is a separate
work by the WordPress contributors, and `translator/` holds it with our changes. Its
[README.txt](translator/README.txt) says the version, the authors and where its grammar comes from.

This project has no relation with WordPress, Oracle, MariaDB or SQLite.
