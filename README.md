# MySQL SQLite Bridge

[![CI](https://github.com/erseco/mysql-sqlite-bridge/actions/workflows/ci.yml/badge.svg)](https://github.com/erseco/mysql-sqlite-bridge/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/erseco/mysql-sqlite-bridge)](https://packagist.org/packages/erseco/mysql-sqlite-bridge)
[![npm](https://img.shields.io/npm/v/@erseco/mysql-sqlite-bridge)](https://www.npmjs.com/package/@erseco/mysql-sqlite-bridge)
[![PHP 8.1 or later](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777bb4)](composer.json)
[![Coverage](https://codecov.io/gh/erseco/mysql-sqlite-bridge/graph/badge.svg)](https://codecov.io/gh/erseco/mysql-sqlite-bridge)
[![Mutation score: 90% or more](https://img.shields.io/badge/mutation%20score-%E2%89%A5%2090%25-brightgreen)](infection.json5)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

**Run MySQL-based PHP applications on SQLite, even in the browser.** The bridge sends compatible SQL
directly to SQLite and translates queries when needed. Use it with PHP, a mysqli-compatible adapter
or Doctrine DBAL 2.

[**Try the SQL playground**](https://erseco.github.io/mysql-sqlite-bridge/) · [Install](#installation) · [Benchmarks](docs/performance.md) · [Compatibility limits](#known-differences-from-mysql)

![Time to run all the SQL of a session of Moodle, FacturaScripts and Omeka S in PHP-WASM: Moodle, 24.7 s with MySQL SQLite Bridge and 151.4 s with the WordPress translator alone; FacturaScripts, 11.5 s and 49.8 s; Omeka S, 16.5 s and 52.0 s](docs/performance.svg)

- ⚡️ **3 to 6 times faster** than the WordPress translator alone, in an earlier measurement of the SQL of
  three applications, of which the translator alone refused a part. What SQLite reads like MySQL goes
  straight to it: in PHP-WASM, a `SELECT` by primary key took 37 µs instead of 856.
  [All the numbers](docs/performance.md), also where it is slower.
- 🎯 **The answers of MySQL.** Every pull request compares more than 1,900 statements with what
  MariaDB 11.8 answers, on collations, rounding, `ENUM`, insert ids and errors, and nearly 13,000 comparisons of
  dates with what MariaDB 11.8 and MySQL 8.4 answer alike.
- 🧩 **Fits in what you have.** A `mysqli`-like connection, a Doctrine DBAL 2 driver, or the engine itself.
- 📦 **Only PHP.** One Composer package with nothing to compile and no other package. The same files run in the
  command line, in PHP-FPM and in the browser with WebAssembly.
- 🌊 **Large results in little memory.** A cursor reads 20,000 rows of 1 KiB with 7 KB more of PHP memory,
  and not 30 MB.

Use it for development, tests, demos and applications of one user.
It is [not a MySQL server](#known-differences-from-mysql).

## Try it

These run whole applications in your browser, with nothing to install:
[**Moodle**](https://ateeducacion.github.io/moodle-playground/?db=mysql) ·
[**Omeka S**](https://ateeducacion.github.io/omeka-s-playground/) ·
[**FacturaScripts**](https://erseco.github.io/facturascripts-playground/)

## Installation

```sh
composer require erseco/mysql-sqlite-bridge
```

It needs 64-bit PHP 8.1 or later with `pdo_sqlite`, `mbstring` and `ctype`, and SQLite 3.44 or later.
It opens with an older one, from 3.37, but `GROUP_CONCAT(… ORDER BY …)` and `CONCAT_WS()` are errors before
3.44, `OCTET_LENGTH()` before 3.43, `RIGHT JOIN` and a `HAVING` without `GROUP BY` before 3.39, and
`JSON_EXTRACT()` and `->` with 3.37.
From 3.46, `DATE_ADD()` also gives the last day of a month as MySQL does.

Without Composer, each [release](https://github.com/erseco/mysql-sqlite-bridge/releases) has a ZIP with
everything. Load its `autoload.php`.

## Usage

```php
require 'vendor/autoload.php';

$db = MysqlSqliteBridge\Engine::open('library.sqlite'); // or ':memory:'

$db->query('CREATE TABLE book (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL)');
$db->query("INSERT INTO book (title) VALUES ('The Odyssey')");

echo $db->query('SELECT title FROM book WHERE id = 1')->rows[0][0]; // The Odyssey
```

An error is a `QueryException` with the `errno` and the `sqlState` of MySQL. One that the library does not
know keeps the code of SQLite: a `CHECK` that fails is 19, and in MySQL 3819.
[Options of `Engine::open()`](docs/how-it-works.md).

### Like mysqli

Give the application this connection where it expects one of `mysqli`:

```php
$mysqli = new MysqlSqliteBridge\Mysqli\Connection($db, '8.4.0');

$result = $mysqli->query('SELECT title FROM book WHERE id = 1');
echo $result->fetch_assoc()['title']; // The Odyssey
```

The second argument is what `server_info` gives. `SELECT VERSION()` gives the version of the `mysql_version`
option of the engine, which is 8.0.38 unless it is given.

It has the part of `mysqli` that Moodle and FacturaScripts use. As with reporting off, a statement that
fails returns `false`, and the reason is in `error`, `errno` and `sqlstate`. A function that declares the
type `mysqli` does not accept it, nor one that declares `mysqli_result` its results.

When the application itself writes `new mysqli(…)`, load `mysqli.php` before it, in a PHP without the
`mysqli` extension, such as the official Docker images: with the extension, the file throws a `LogicException`.
It defines the global class, and the host is then the path of the SQLite file:

```ini
; php.ini
auto_prepend_file = /path/to/vendor/erseco/mysql-sqlite-bridge/mysqli.php
```

To give its connections more options of `Engine::open()`, load a file of your own that requires `mysqli.php` and
then sets them: `mysqli::$options = ['mysql_collations' => true];`.

### With Doctrine DBAL 2

```php
$connection = Doctrine\DBAL\DriverManager::getConnection([
    'driverClass' => MysqlSqliteBridge\Doctrine\Dbal2\Driver::class,
    'path' => 'library.sqlite',
    'dbname' => 'library',
]);

echo $connection->fetchOne('SELECT title FROM book WHERE id = ?', [1]); // The Odyssey
```

It needs `doctrine/dbal` 2.13.9 or later. DBAL 3 and 4 do not work with it.

### Large results

```php
foreach ($db->cursor('SELECT id, title FROM book ORDER BY id') as [$id, $title]) {
    echo "$id $title\n";
}
```

A cursor reads one row at a time, once, from one `SELECT`. [What it cannot read, and how to use it with
Doctrine](docs/experiments/portable-cursors.md).

### In PHP-WASM

For PHP-WASM builds, the [npm package](https://www.npmjs.com/package/@erseco/mysql-sqlite-bridge) ships the same PHP files as Composer. Supply your own PHP runtime:

```sh
npm install @erseco/mysql-sqlite-bridge
```

Put them in the file system of PHP and load `autoload.php`, or `mysqli.php` for the global class. It needs
no WebAssembly module of its own. `mysqli.php` is for the build for browsers: the one for Node has the `mysqli`
extension.

## Who uses it

| Project | How | When |
|---|---|---|
| [Moodle Playground](https://github.com/ateeducacion/moodle-playground) | Moodle's own MySQL driver on `Mysqli\Connection`, in the browser | With `?db=mysql`, experimental |
| [Omeka S Playground](https://github.com/ateeducacion/omeka-s-playground) | The Doctrine driver, in the browser | Always |
| [FacturaScripts Playground](https://github.com/erseco/facturascripts-playground) | The global `mysqli` class, in the browser | Always |
| [Alpine Moodle](https://github.com/erseco/alpine-moodle) | Moodle's own MySQL driver, for a container without a database service | With `DB_TYPE=sqlite`, for development, demos and CI |
| [Alpine Omeka S](https://github.com/erseco/alpine-omeka-s) | The Doctrine driver, for a container without a database service | With `DB_DRIVER=pdo_sqlite`, for development, demos and CI |
| [Alpine FacturaScripts](https://github.com/erseco/alpine-facturascripts) | The global `mysqli` class, for a container without a database service | With `DB_TYPE=sqlite`, for development, demos and CI |

## How it works

The engine scans each statement, and again when it has rewritten it. It answers by itself what needs no database, such as a configured server variable. It
rewrites the expressions that SQLite evaluates in another way. A `SELECT`, `INSERT`, `UPDATE` or `DELETE`
that SQLite then reads like MySQL runs directly. The rest, with most of the DDL and `information_schema`, goes
through the [WordPress MySQL-on-SQLite translator](https://github.com/WordPress/sqlite-database-integration),
which is inside the package with [our fixes](docs/adr/0004-distribute-the-patched-translator.md). Both
share the connection and the transaction.

[More about each step](docs/how-it-works.md) · [Architecture decisions](docs/adr) ·
[What is waiting upstream](docs/upstream-status.md)

## Known differences from MySQL

There is one writer at a time, and nothing waits for a lock of a row. `=` and unique keys do not ignore
the accents, numbers have 64 bits with a sign and their range is not enforced, and there are no views,
triggers or routines. [The complete list](docs/known-differences.md) also has the SQL that is refused.

## Coming from mysql-shim

It is the same library: this was its name until version 0.2. Change `erseco/mysql-shim` to
`erseco/mysql-sqlite-bridge`, and the namespace `MysqlShim\` to `MysqlSqliteBridge\`. With the
`autoload.php` of the package, instead of Composer's, the old names of the classes still work.
Databases do not change.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the tests, and how to record what a real server answers.

## License

[GPL-2.0-or-later](LICENSE). The package includes the translator of WordPress, with
[its license](translator/LICENSE) and [the notices of MySQL Workbench](THIRD-PARTY-NOTICES.txt).
