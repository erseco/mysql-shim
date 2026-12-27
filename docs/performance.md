# Performance

Version 0.2.0 of this library, as fast in these sessions as 0.2.1, and release 3.2.1 of the
[WordPress translator](https://github.com/WordPress/sqlite-database-integration) alone, on an Apple M4.

![Time to run the SQL of a whole session in PHP-WASM. Moodle 5.3: 32.1 s, and 170.7 s with the translator alone. FacturaScripts 2026.85: 13.8 s and 65.4 s. Omeka S 4.3: 21.7 s and 56.7 s.](performance.svg)

## Whole sessions

The SQL that each application sent, from its installation on, was recorded and run again. Each request of
the application is a request of PHP here too: it loads the classes, opens the file, runs its statements and
forgets everything.

| Session | Statements, requests | PHP-WASM: this library | Translator alone | Native: this library | Translator alone | It refuses more than this library |
|---|--:|--:|--:|--:|--:|--:|
| Moodle 5.3 | 116,386 in 122 | 32.1 s | 170.7 s | 14.1 s | 70.3 s | 271 |
| FacturaScripts 2026.85 | 94,837 in 8 | 13.8 s | 65.4 s | 5.6 s | 30.1 s | 10,163 |
| Omeka S 4.3 | 34,157 in 271 | 21.7 s | 56.7 s | 11.8 s | 28.3 s | 1,853 |

A statement that is refused is quick, so the translator alone looks faster here than it is. PHP-WASM is
PHP 8.3 in `@php-wasm/node`, with OPcache, the median of two rounds. Native is PHP 8.4 CLI without OPcache,
the median of three.

The sessions are not in the repository, so this table cannot be repeated from here.
[`tests/workload/instrument.php`](../tests/workload/instrument.php) records others.

## Each kind of statement

Simple statements gain the most, because parsing them takes longer than running them. Reading many rows
takes the same.

| Statement | Translator, WASM | This library, WASM | | Translator, native | This library, native | |
|---|--:|--:|--:|--:|--:|--:|
| information_schema.columns | 1.5 ms | 24 µs | 64× | 505 µs | 4 µs | 126× |
| INSERT of 500 rows | 109.7 ms | 4.5 ms | 24× | 37.4 ms | 1.3 ms | 30× |
| SELECT by primary key | 981 µs | 57 µs | 17× | 321 µs | 14 µs | 23× |
| UPDATE by primary key | 765 µs | 63 µs | 12× | 257 µs | 20 µs | 13× |
| SELECT with a join | 1.3 ms | 109 µs | 12× | 432 µs | 29 µs | 15× |
| SELECT by a text, sorted | 1.7 ms | 167 µs | 10× | 573 µs | 35 µs | 16× |
| INSERT of one row | 696 µs | 82 µs | 8.5× | 239 µs | 33 µs | 7.3× |
| DELETE by primary key | 254 µs | 54 µs | 4.7× | 88 µs | 19 µs | 4.7× |
| INSERT with a DATETIME | 530 µs | 132 µs | 4.0× | 185 µs | 45 µs | 4.1× |
| GROUP BY of 5,000 rows | 3.2 ms | 1.8 ms | 1.8× | 947 µs | 463 µs | 2.0× |
| CREATE TABLE | 1.5 ms | 1.1 ms | 1.4× | 557 µs | 400 µs | 1.4× |
| SELECT of 10,000 rows | 3.8 ms | 3.2 ms | 1.2× | 1.6 ms | 1.5 ms | 1.1× |
| ORDER BY of 20,000 numbers | 3.7 ms | 3.5 ms | 1.1× | 862 µs | 699 µs | 1.2× |
| ALTER TABLE | 2.0 ms | 2.0 ms | 1.0× | 673 µs | 672 µs | 1.0× |
| ORDER BY of 20,000 texts | 3.8 ms | 10.1 ms | 0.4× | 881 µs | 3.6 ms | 0.2× |

The median of nine rounds, each in a new process or PHP instance, with the order changed between
rounds and the same SQLite journal for both. The translator is its release 3.2.1. WASM is PHP
8.3 with SQLite 3.51 in `@php-wasm/node`, not in a browser. Native is PHP 8.4 CLI with SQLite
3.55, without opcache. Both on an Apple M4. The answers about the last tables that were asked for
are remembered until a table changes: that is why `information_schema.columns` is so fast here.

To repeat it: [`tests/workload/bench.php`](../tests/workload/bench.php), and
[`bench.mjs`](../tests/workload/bench.mjs) for PHP-WASM.

## Where it is slower

- **`ORDER BY` a text** and **`LIKE '%x%'`** ignore the accents, as MySQL does, and PHP looks at each text
  for that. With 20,000 and 5,000 rows they take 2.5 and 4.3 times as long as in the translator alone
  (PHP-WASM), which puts `Álvaro` after `Zamora` and does not find `canción` with `cancion`.
- **`DROP TABLE`** takes 0.5 ms instead of 0.2, because it also forgets the names of the constraints.
- **PDO on SQLite**, without a translation, answers a `SELECT` by primary key in 15 µs in PHP-WASM, and this
  library in 57.

## Limits

One computer. PHP-WASM ran in Node and not in a browser.
