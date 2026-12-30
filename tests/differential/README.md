# The statements of the Playgrounds, on real servers and on the engine

`cases/` holds statements that Moodle, Omeka S and FacturaScripts send, in the order they send them, with
where each one comes from. `answers/` holds what MySQL 8.4 and MariaDB 11.8 answered to them, each in its own
file, so that what the two do not agree on stays in sight. `tests/DifferentialTest.php` runs the same
statements on the engine, with and without its direct path, and compares.

The engine does not answer all of them like the servers. `baseline.json` tells every statement where it does
not, with what it gives instead and which server gives something else, and `BASELINE.md` is the same list for
a reader, under the reasons of `gaps.php`. The test fails when the engine differs where the baseline does not
tell, and also when it no longer differs where the baseline tells: a fix removes its lines from the baseline,
and from then on the recorded answer of the servers is what the test asks for.

`collations.json` is the same list for an engine that is opened with the option `mysql_collations`, which the
test also runs every scenario with. `BASELINE.md` ends with what the option changes: the statements that it
answers like the servers, and the ones that it answers in another way that is still not theirs.

## What is compared

For each statement, what a client sees:

| Part | What it is |
| --- | --- |
| `columns` | The names of the columns of a result. |
| `types` | Whether PHP gets an `int`, a `float` or a `string` for each column from `pdo_mysql`, which gives a `DECIMAL` as a string. A column of the engine with nothing but `NULL` has no type to compare. |
| `rows` | The values as text, as mysqli gives them, with `NULL` apart and bytes that are not UTF-8 as `x'…'`. In the order of the statement when it has an `ORDER BY`, and sorted otherwise, so that rows that repeat count. |
| `affected`, `id` | What `mysqli::$affected_rows` and `$insert_id`, or `PDOStatement::rowCount()` and `PDO::lastInsertId()`, give after a write. |
| `error`, `state` | The number and the SQLSTATE of an error. Its text is recorded, and not compared: the two servers do not write the same one. |
| `tx` | Whether a transaction is open after the statement. |
| `answer` | The whole of it, when one side fails or gives rows and the other one does not. |

A warning is compared where a scenario asks for it with `SHOW WARNINGS`, as an application would.

The engine gives a number as the text that its mysqli adapter writes. A second test runs every scenario
through that adapter and through the one for Doctrine DBAL 2, and asks both for what the engine gave.

## A scenario

```php
'name of the scenario' => [
    'origin' => 'The application, its version, and the code that sends these statements',
    'gaps' => ['column-limits'],          // The reasons of gaps.php, when the engine differs.
    'mode' => 'NO_ENGINE_SUBSTITUTION',   // The sql_mode. By default, the strict one of harness.php.
    'found_rows' => true,                 // Connects with PDO::MYSQL_ATTR_FOUND_ROWS, and the engine with "found_rows".
    'variants' => ['scan' => ['{key}' => ''], 'indexed' => ['{key}' => ', KEY name_ix (name)']],
    'steps' => [
        'CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(10){key})',
        ['INSERT INTO t (id, name) VALUES (?, ?)', [1, 'one']],
        '-- reconnect',
        'SELECT name FROM t',
    ],
],
```

- A step with parameters is prepared as `pdo_mysql` does by default, which writes them into the statement: a
  text unless it is an integer, as Doctrine DBAL 2 binds them. Give a decimal as a text.
- `-- reconnect` closes the connection and opens another one. The engine then runs on a file, and reads it
  from the disk again.
- Each variant is a scenario of its own, with its texts replaced in every step: the same statements with an
  index and without one have to give the same answer.
- Every scenario starts on an empty database with `utf8mb4_unicode_ci`, the collation of Moodle and Omeka S,
  at `+00:00`. Do not write `NOW()` or anything else whose answer changes.
- PDO with `charset=utf8mb4` gets the connection collation `utf8mb4_general_ci` from MySQL 8.4, and
  `utf8mb4_0900_ai_ci` only after a `SET NAMES utf8mb4`: that is the one of a comparison of two literals.
- Never write a coordinate that is not a finite number, or that overflows to one: `ST_Buffer()` of a line with
  one ended the server of MariaDB 11.8.10. What the engine does with it is for `tests/GeometryTest.php`.

## Recording

After adding or changing a scenario, record both servers and write the baseline again:

```sh
docker run -d --rm --name differential-mysql -p 127.0.0.1:33984:3306 --tmpfs /var/lib/mysql \
    -e MYSQL_ROOT_PASSWORD=x mysql:8.4
docker run -d --rm --name differential-mariadb -p 127.0.0.1:33118:3306 --tmpfs /var/lib/mysql \
    -e MARIADB_ROOT_PASSWORD=x mariadb:11.8
php tests/differential/record.php mysql-8.4 'mysql:host=127.0.0.1;port=33984' root x
php tests/differential/record.php mariadb-11.8 'mysql:host=127.0.0.1;port=33118' root x
php tests/differential/baseline.php --write
```

The recorder needs `pdo_mysql`, which the library does not. It creates and drops the database
`bridge_differential` and touches nothing else. The answers in this folder are those of
`mysql@sha256:40cbe63f35f4ebcf8261d4bf3eceabce8a7d0043fef38b36315206a0c91a60ea` (8.4.13) and
`mariadb@sha256:2b25eed044d8a905fc485627cd479a424b44561ae5f5a39b63cc3e89edbb20d8` (11.8.10), both for arm64.

Read the change in `baseline.json` and in `collations.json` before committing it: a line that appears is a
statement that the engine now answers in another way than a server.

## Trying statements

`probe.php` runs statements that are in no scenario yet on both servers and on the engine, and prints the ones
that are not answered alike with each answer. It is the way to look at a larger set than the one that is kept:

```sh
php tests/differential/probe.php < statements.sql
```

## Without a server

The test needs no server: it reads `answers/`. Neither does `php tests/differential/baseline.php`, which
prints the statements that are not as the baseline tells, and runs without Composer. `wasm.mjs` runs it in
PHP-WASM, where SQLite and PCRE are the ones of a Playground:

```sh
npm install --no-save --ignore-scripts --no-package-lock @php-wasm/node@3.1.72 @php-wasm/universal@3.1.72
node tests/differential/wasm.mjs 8.3
```
