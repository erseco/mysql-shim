# Unicode results

The compact table removes PHP calls from the selected comparisons and preserves the portable bridge's existing order. It costs an additional 4,233 Brotli bytes over the hybrid PHP-WASM extension. **It still differs from MySQL and MariaDB.** Keep it opt-in and keep the original PHP path available. Neither ICU nor utf8proc is a safe substitute for the weights of an existing index.

[Reproduction](README.md) and [pinned revisions and settings](data/context.json) cover these local variants. All installations used the same portable source from revision `7e7cea5` with the same translator.

| Variant | Implementation | Limitation |
| --- | --- | --- |
| A · php | Portable PHP | Calls PHP for each comparison |
| B · hybrid | Original five optimizations including native ASCII and binary comparisons | Calls PHP for non-ASCII folds |
| C · native | Same switches plus compact native weights and native `mysql_fold` with flag 7 | Requires matching PHP case maps. Use flag 6 for schemas with expression indexes |
| D · icu | Native ICU primary collation | Version, padding and order differences |
| E · utf8proc | Native case folding, decomposition and mark removal | Different equality and order, no Spanish tailoring |
| F · stored | A plus a generated STORED key with binary ordering | New schema and write costs. Changing the fold requires recomputing stored values and indexes |
| G · cached | A with the portable named comparators' existing key cache reused for `mysql_fold` | Up to 10,000 keys of at most 200 input bytes, reset at capacity |

## Application collations

The portable SQL scanner counted explicit `COLLATE` occurrences in recorded statements from three applications. Moodle used `utf8mb4_unicode_ci` 1,848 times and `utf8mb4_bin` 93 times. Omeka S used those 193 and three times respectively, plus `utf8_unicode_ci` twice. FacturaScripts used `utf8mb4_unicode_520_ci` 83 times. No explicit Spanish name appeared. The fixture also tests modern and traditional Spanish in two versions each. Source counts do not measure callback frequency.

## Correctness and persisted indexes

Both native flags matched PHP on all ten named collations and `mysql_fold` in the common fixture. The checks include reflexivity, antisymmetry, transitivity, equality, ordering, WHERE, JOIN, DISTINCT, GROUP BY, unique keys, LIKE and indexed lookups. Flag 6 reopened PHP collation and expression indexes in both directions. Flag 7 matched the portable fold over all 1,112,064 Unicode scalar values in chunks, all two-byte prefixes and selected malformed sequences. Both modes passed 2,621 tests and 9,753 assertions on the portable comparison revision. See [parity and reopen checks](data/parity.json).

Replacing only `Expressions.php` with the version in `de9cf49` also gave an identical flag 7 check, including the native counters. This was an extra compatibility check. The installer refuses a different `Accents.php` or `Collations.php` pending a fresh review of its weights.

**Keep the Unicode case map fixed across writers.** A database written with PHP 8.3.38 accepted both U+1C89 and U+1C8A in a unique `mysql_fold` index. Reopening on PHP 8.4.29 with the same SQLite 3.55.0 produced an integrity error. The index returned row 1 and a scan returned rows 1 and 2. `REINDEX` rejected the duplicate with SQLSTATE 23000 and left both rows intact. This happened with portable PHP and with native flag 6. A deployment needs a collision check and an explicit migration when weights change. No automatic repair is attempted.

The native comparator avoids invoking PHP even when the installed PHP comparator would throw. An indexed `INSERT OR REPLACE` ran once in that test. Other callbacks retain the hybrid limitations. In particular, an exception from a comparator cannot guarantee that SQLite rolled back a write.

## Live servers

MySQL 8.4.13 and MariaDB 11.8.10 agreed on the common 67 labels. Each cell below counts equality disagreements / reversed nonzero order among 2,211 unordered pairs. The `utf8_unicode_ci` alias resolved to `utf8mb3_unicode_ci` on both servers and used 2,016 pairs without the three supplementary characters. ICU uses the root or matching Spanish locale at primary strength. A dash means the candidate did not offer that collation. The [full reference](data/reference.json) contains the effective server names, labels, SQL operation mismatches and example label indices with the two signs.

| Requested name | Server distinct | C | D | E |
| --- | ---: | ---: | ---: | ---: |
| utf8mb4_general_ci | 41 | 20 / 36 | 33 / 251 | 32 / 33 |
| utf8mb4_unicode_ci | 36 | 26 / 62 | 11 / 195 | 10 / 57 |
| utf8mb4_0900_ai_ci | 39 | 17 / 257 | 0 / 0 | 1 / 252 |
| utf8mb4_unicode_520_ci | 37 | 24 / 68 | 7 / 189 | 8 / 63 |
| utf8mb4_bin | 65 | 3 / 3 | — | — |
| utf8_unicode_ci | 35 | 23 / 62 | — | — |
| utf8mb4_spanish_ci | 38 | 26 / 62 | 11 / 195 | — |
| utf8mb4_spanish2_ci | 39 | 26 / 62 | 11 / 195 | — |
| utf8mb4_es_0900_ai_ci | 41 | 17 / 257 | 0 / 0 | — |
| utf8mb4_es_trad_0900_ai_ci | 42 | 17 / 257 | 0 / 0 | — |

C preserves existing PHP differences. For example, the server's `utf8mb4_bin` ties `a` and `a `, while byte comparison keeps the space. Both 0900 implementations tie `ß` with `ss`, while PHP and C distinguish them.

**The 0900 name alone does not determine the order.** Five extra pairs, including one control, were tested separately. MySQL placed 🫠 and 🫶 after A. MariaDB placed them before A. Both placed 🫨 after A, while ICU placed it before A. Both servers distinguished U+1C89 and U+1C8A. ICU 79.1 on the host treated these as equal, while ICU 74.2 in PHP-WASM distinguished them. This breaks the apparent 0900 match on the common fixture.

Raw SQLite LIKE bypasses the selected comparator. For `LIKE '%cion'` the bridge rewrite returned the same five IDs as both servers, or two with `utf8mb4_bin`. The rewrite also agreed for `LIKE 'ss'`. Under all four Spanish names `LIKE 'ano'` matched both `ano` and `año` in the bridge, while each server matched only `ano`. `LIKE 'a'` also matched a prefix before an embedded NUL in the bridge, including `a\0b` in binary mode. Changing the comparator alone cannot correct these cases.

## Runtime footprint

The new table occupies 9,610 bytes on PHP 8.4 and 9,482 on PHP 8.3. On this ARM64 Mach-O build, both B and C fit the same 32,768-byte text segment. Its code grew from 12,336 to 13,600 bytes and its constants from 192 to 9,768. File size alone hides this growth.

| Component | Raw bytes | gzip 9 | Brotli 6 |
| --- | ---: | ---: | ---: |
| CLI B | 72,552 | 12,153 | 11,389 |
| CLI C | 72,744 | 16,966 | 15,926 |
| CLI D | 73,064 | 17,576 | 16,438 |
| CLI E | 422,040 | 101,341 | 84,160 |
| JSPI B | 13,727 | 6,496 | 6,237 |
| JSPI C | 25,598 | 11,070 | 10,470 |
| JSPI D wrapper | 26,324 | 11,397 | 10,828 |
| JSPI Intl | 5,511,013 | 1,517,273 | 1,331,971 |
| Shared ICU data | 30,782,896 | 12,092,641 | 9,643,685 |
| JSPI D including Intl and data | 36,320,233 | 13,621,311 | 10,986,484 |
| JSPI E | 370,155 | 90,524 | 73,572 |

D and E are diagnostic builds on top of C. Homebrew PHP was already linked to ICU 79.1. In [PHP-WASM 3.1.72](data/wasm.json), neither the Node nor the web host exported any of the four required ICU collation functions in JSPI or Asyncify. Their optional Intl modules exported all four, including `ucol_strcollUTF8_74`. Loading Intl first allowed D to call them directly under Node JSPI. With Intl already loaded, D adds 358 Brotli bytes over C. Without Intl, the side module and data add another 10,975,656 Brotli bytes. These are independently compressed payloads, excluding manifests, existing loaders and network headers. Browser execution was outside this microbenchmark.

In the [three application loaders](data/context.json), Moodle and Omeka S requested Intl with `withIntl: true` in `src/runtime/php-loader.js`. FacturaScripts omitted it. Versions 3.1.71 and 3.1.72 of the web packages had identical SHA-256 digests for the PHP 8.3 Intl binaries in both modes and the shared ICU data. The incremental ICU cost therefore depends on which application loads the module.
