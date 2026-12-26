# 1. Keep a small, transitional library

Date: 2026-12-26. Status: accepted.

## Context

Three playgrounds run PHP applications in the browser with the MySQL dialect on
a SQLite file. The library was a folder of moodle-playground, and the other two
downloaded a pinned commit of that whole repository. The WordPress translator
that it builds on is maintained, and accepts fixes.

## Options

1. **Use the translator directly.** Its release 3.2.1 has no `mysqli` class and
   no Doctrine driver, and gives wrong results in cases that these applications
   use: on 29 statements chosen from this library's patches, trunk differed from
   MySQL 8.4 in 23.
2. **Copy the code into each playground.** That is about 6,000 lines, three times.
3. **A library that shrinks.** One repository, one version pinned by commit.
4. **An independent engine.** It would repeat the work of the translator.

## Decision

Option 3. Generic fixes are proposed upstream first. What stays here is the
adapters (`Mysqli`, `Doctrine`), the direct path for statements that SQLite
reads as MySQL does, and patches that wait for an upstream release.

## Evidence

Median time per statement, PHP 8.4 CLI without opcache, SQLite 3.55, Apple
silicon, 16 rounds, translator trunk `13cf432`:

| | Translator | This library |
|---|--:|--:|
| `SELECT` by primary key | 355 µs | 9 µs |
| `INSERT` of one row | 130 µs | 26 µs |
| `UPDATE` by primary key | 190 µs | 15 µs |
| `INSERT` of 500 rows | 21.3 ms | 0.8 ms |
| `CREATE TABLE` | 659 µs | 749 µs |

Parsing takes 85% of a `SELECT` in the translator. A prototype that caches the
syntax tree by the shape of the statement took that `SELECT` to 48 µs. If
upstream gets such a cache, the direct path may no longer be worth its code.

These numbers are from native PHP, not from PHP-WASM.

## Consequences

- The direct path is code that can disagree with MySQL. Every statement of the
  test corpus runs on both paths and must give the same rows.
- `docs/upstream-status.md` says why each patch exists. Review it with every
  release of the translator.
- When only the adapters are left, move them into the playgrounds or upstream,
  and archive this repository.
