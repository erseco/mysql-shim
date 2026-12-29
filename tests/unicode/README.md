# Unicode comparison experiment

The scripts behind [the experiment](../../docs/experiments/unicode-comparison.md) and
[decision record 6](../../docs/adr/0006-give-text-columns-their-collation-on-request.md): how `=`, `<>`, `IN`,
joins, `GROUP BY`, `DISTINCT`, `UNION` and unique keys on a text column could follow the MySQL collation of the
column.

The library loads nothing from here, and no file is a test case. `pack.php` writes the tables of keys that the
library ships, `src/collations`, from the ones of `keys/`, and `tests/CollationsTest.php` checks them with the
texts of `lib.php`. The scripts need no Composer package. Each one says in its first comment how to run it.

## Strategies

| Id | Schema of a text column | What a statement has to say |
| --- | --- | --- |
| S0 | `COLLATE NOCASE`: the release | nothing |
| S1 | the same, and the connection replaces `NOCASE` with a comparator in PHP | nothing |
| S2 | `COLLATE mysql_<family>`, a comparator in PHP for each family | nothing |
| S3 | the same as S0, with an index on `mysql_key_<family>(column)` | every comparison is one of keys |
| S3g | S3 with the key in a generated `STORED` column | every comparison is one of that column |
| S4 | S3, and the function is only called for a text that is not printable ASCII or ends in a space | every comparison is one of that expression |

`lib.php` has them, as the `Strategy` class, and the key of a text.

## The key of a text

Two texts are the same one for a collation when their keys are the same bytes. `weights.php` writes the tables of
`keys/` from `WEIGHT_STRING()` of a real MySQL, for every code point, so a key does not depend on the mbstring of
the PHP that runs it. The other key, `mb`, is the folding of the release.

## Scripts

| Script | What it tells | Needs |
| --- | --- | --- |
| `weights.php` | writes `keys/`, or compares it with another server | a MySQL or a MariaDB |
| `correctness.php templates` | statements of `statements.php` that each strategy answers like MySQL 8.4 | nothing |
| `correctness.php engine` | the same through the engine, with every scenario of `tests/differential`: `S0`, `S1`, `S2`, or `S2r` where a `_bin` column is `RTRIM` | nothing |
| `corpus.php` | whether the keys put 5,000 texts in the classes of a server | a MySQL or a MariaDB |
| `bench.php`, `rounds.php`, `report.php` | time, calls of PHP, plan and size for each shape of query | a quiet machine |
| `digest.php` | whether two PHP give every text the same key, and what a table costs to read | nothing |
| `persist.php cross` | a database written by one PHP and read by another | two PHP, as 8.3 and 8.4 |
| `persist.php plain` | a database of each strategy opened by `sqlite3`, by PDO alone and by the release | `sqlite3` |
| `existing.php` | what each strategy does with a database of the release, and how long it takes | a quiet machine |
| `pack.php` | writes `src/collations` from `keys/`: what each table has that the one it starts from has not | nothing |
| `connect.php` | what a connection that never uses the collations pays for having them, in two checkouts | a quiet machine |
| `wasm.mjs` | runs `bench.php`, `digest.php`, `existing.php` or `connect.php` in PHP-WASM | Node and `@php-wasm/node` |

```bash
php tests/unicode/correctness.php templates
php tests/unicode/correctness.php engine S2
php tests/unicode/corpus.php 'mysql:host=127.0.0.1;port=3306' root secret
php tests/unicode/rounds.php 5 native.jsonl php tests/unicode/bench.php
php tests/unicode/rounds.php 3 wasm.jsonl node tests/unicode/wasm.mjs 8.3 bench.php
php tests/unicode/report.php native.jsonl wasm.jsonl
php8.4 tests/unicode/persist.php cross "$(command -v php8.3)"
php tests/unicode/persist.php plain
php tests/unicode/existing.php
php tests/unicode/pack.php
php tests/unicode/connect.php
```

`rounds.php`, `existing.php` and `connect.php` measure time: run one at a time, and not on a machine that is doing something else.
`weights.php` and `corpus.php` create and drop a database of their own, `bridge_unicode` and `bridge_unicode_corpus`.
