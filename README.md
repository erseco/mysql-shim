# MySQL SQLite Bridge

[![CI](https://github.com/erseco/mysql-shim/actions/workflows/ci.yml/badge.svg)](https://github.com/erseco/mysql-shim/actions/workflows/ci.yml)

Run MySQL-based PHP applications on SQLite without a MySQL server.

The bridge is written in PHP. It runs compatible statements directly on PDO SQLite
and delegates other MySQL syntax to a patched WordPress translator on the same connection.
Use it for local development, tests, demos and single-user browser environments.

[Moodle](https://github.com/ateeducacion/moodle-playground),
[Omeka S](https://github.com/ateeducacion/omeka-s-playground) and
[FacturaScripts](https://github.com/erseco/facturascripts-playground) use these adapters
in PHP-WASM. [Alpine Omeka S](https://github.com/erseco/alpine-omeka-s) also uses the
library in its SQLite configuration.

## Installation

Use 64-bit PHP 8.1+ with PDO, PDO SQLite, mbstring and ctype. Use SQLite 3.37+
or 3.46+ for month-end `DATE_ADD()` behavior.

**Development preview.** The GitHub repository is still `erseco/mysql-shim`.
The future Composer package `erseco/mysql-sqlite-bridge` is unpublished.
In a project with a `composer.json`, use a single-branch clone so Composer reads
the new identity even while the default branch has the old name.

```sh
git clone --single-branch --no-tags --branch docs/prepare-rename \
  https://github.com/erseco/mysql-shim.git ../bridge-preview
composer config repositories.bridge vcs "$(cd ../bridge-preview && pwd)"
composer require erseco/mysql-sqlite-bridge:dev-docs/prepare-rename
```

Keep the clone available for reinstalls. After publication the planned command
is `composer require erseco/mysql-sqlite-bridge`. The PHP namespace stays `MysqlShim\`.

## Quick start

```php
<?php
require __DIR__ . '/vendor/autoload.php';

$db = MysqlShim\Engine::open(':memory:');
$db->query('CREATE TABLE book (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL)');
$db->query("INSERT INTO book (title) VALUES ('The Odyssey')");
$result = $db->query('SELECT id, title FROM book');
echo $result->rows[0][1]; // The Odyssey
```

For persistence, pass a writable file path instead of `:memory:`. The mysqli and
streaming examples below use this same `$db`.

## mysqli integration

Pass the adapter where the application accepts a mysqli-like connection.
It implements a subset of methods and keeps results buffered. It cannot satisfy
a type hint requiring the native `mysqli` class.

```php
$connection = new MysqlShim\Mysqli\Connection($db, '8.4.0');
$result = $connection->query('SELECT title FROM book WHERE id = 1');
if ($result === false) {
    throw new RuntimeException($connection->error);
}
echo $result->fetch_assoc()['title']; // The Odyssey
```

## Doctrine integration

For a separate DBAL 2 project, install `composer require 'doctrine/dbal:^2.13.9'`.
DBAL 3 and 4 are unsupported. The engine and mysqli adapter work without Doctrine.

```php
<?php
require __DIR__ . '/vendor/autoload.php';

$connection = Doctrine\DBAL\DriverManager::getConnection([
    'driverClass' => MysqlShim\Doctrine\Dbal2\Driver::class,
    'path' => ':memory:',
    'dbname' => 'library',
]);
echo $connection->fetchOne('SELECT ? AS title', ['The Odyssey']); // The Odyssey
```

## Streaming large results

`Engine::query()` buffers rows. Request a forward-only cursor for an eligible
single `SELECT`. Consume each row as it arrives and close the cursor on early exit.

```php
$cursor = $db->cursor('SELECT id, title FROM book ORDER BY id');
try {
    foreach ($cursor as [$id, $title]) {
        echo "$id $title\n";
    }
} finally {
    $cursor->close();
}
```

DBAL 2 can opt in through the wrapped connection. Seeking, metadata answers and
multi-statement requests have [specific limits](docs/experiments/portable-cursors.md).
SQLite may still materialize a sort or temporary table.

## WebAssembly

Run `sh bin/build-dist.sh build/bridge` from a checkout. Mount that directory
in the PHP-WASM filesystem and require its `autoload.php`. Place the database
on a persistent mount if it must survive a reload. The same PHP source works
with the stock runtime and needs no custom native module.

## How it works

The engine scans the SQL, handles metadata, rewrites expressions where needed
and selects a safe execution path. Both paths share the SQLite transaction.
See [connection options and query handling](docs/how-it-works.md) and
[the architecture decision](docs/adr/0003-keep-the-portable-engine.md).

## Performance

- An earlier Node PHP-WASM replay took 24.7 s for Moodle SQL versus 151.4 s
  with the translator alone. The implementations rejected different statements.
- In 32 matched Chromium rounds, the literal optimization saved a median
  126 ms (5.05%) during FacturaScripts installation. None of the three complete
  workflows showed a conclusive speedup.
- Streaming 20,000 rows of 1 KiB reduced the incremental live PHP allocation peak
  from 30,471,552 to 7,224 bytes in the direct CLI case. Process and browser
  memory also include SQLite, runtime and output storage.

[Measurements, controls and limitations](docs/performance.md)

## Known differences from MySQL

The library covers selected MySQL behavior. Check [known differences](docs/known-differences.md)
for decimal types and rounding, collation, locking, metadata and unsupported SQL.
Use a real MySQL server when exact parity or concurrent writers are required.

## WordPress relationship

This independent project bundles [WordPress MySQL on SQLite](https://github.com/WordPress/sqlite-database-integration/tree/6f2eb496b557901d0da05dc8403e6a0e7fd3a944/packages/mysql-on-sqlite)
with [reproducible patches](docs/adr/0004-distribute-the-patched-translator.md).
Avoid loading a separate copy of the translator in the same process.

## Development and testing

From a checkout, run `composer install` and `composer test`. See
[Contributing](CONTRIBUTING.md) for static analysis, mutation testing, installed
consumers and differential fixtures from MySQL 8.4 and MariaDB 11.8.

## Licensing

The project code uses [GPL-2.0-or-later](LICENSE). See the [translator license](translator/LICENSE),
[Workbench notices](THIRD-PARTY-NOTICES.txt) and [distribution review](docs/adr/0004-distribute-the-patched-translator.md)
for the bundled components.
