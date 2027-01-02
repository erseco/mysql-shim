# AGENTS.md

MySQL SQLite Bridge: a PHP library that runs MySQL-based applications on SQLite, also in PHP-WASM. The
repository is `erseco/mysql-sqlite-bridge`; an older checkout may still be called `mysql-shim`. Composer
package `erseco/mysql-sqlite-bridge`, npm package `@erseco/mysql-sqlite-bridge` with the same PHP files.

Code, comments, docs, commits and pull requests are in English. No AI attribution in any of them.

## Map

| Path | Role |
|---|---|
| `src/Engine.php` | Entry point: opens the connection and runs each statement |
| `src/PassthroughPolicy.php` | Decides which statements go straight to SQLite; the rest use the translator |
| `src/Rewriter.php`, `src/Expressions.php` | Adapt syntax and types before running |
| `src/SchemaChanges.php`, `src/ColumnLimits.php` | `CREATE` and `ALTER TABLE`, and the limits that MySQL enforces |
| `src/Functions.php`, `src/Collations.php`, `src/collations/` | SQLite callbacks for MySQL functions and collations |
| `src/Mysqli/`, `mysqli.php` | `mysqli`-like adapter, and the global class for a PHP without the extension |
| `src/Doctrine/Dbal2/` | Doctrine DBAL 2 driver |
| `translator/` | Patched WordPress translator. **Generated**: see below |
| `site/` | Public demo in PHP-WASM |
| `tests/reference/`, `tests/differential/` | Recorded answers of real MySQL and MariaDB servers |

Read [how it works](docs/how-it-works.md) before changing the order of execution, and the
[ADRs](docs/adr/) before undoing a decision.

## Commands

```sh
composer install                                    # PHP 8.4.1 or later
composer test                                       # one test: composer test -- --filter Name
composer lint && composer analyse                   # composer fix applies the style
composer mutation -- --git-diff-lines --git-diff-base=origin/main   # when src/ changes
sh tests/consumer/run.sh                            # only for changes to the package or the autoloader
```

With PHP 8.1 to 8.3, see [CONTRIBUTING.md](CONTRIBUTING.md#checks). Do not run `composer mutation`
without arguments: it takes hours. CI asks for 90% of the mutants and of the lines that a pull request
changes.

## Rules

- **MySQL decides what is right.** Do not write an expected answer from memory: record it from real
  servers as CONTRIBUTING explains. Where MySQL and MariaDB differ, `tests/differential/` says so.
- Test each behavior on both paths, with `passthrough` on and off. They must answer the same.
- Widen `PassthroughPolicy` only for shapes that SQLite reads exactly like MySQL. When in doubt, the
  statement goes to the translator.
- Never edit `translator/` by hand. Change the inputs in `bin/` (`patch-translator.php`, the `.diff`
  files), run `sh bin/build-translator.sh` and commit the tree. CI compares every byte. A generic fix goes
  to WordPress first; note the local one in `docs/upstream-status.md`.
- A difference that stays goes in `docs/known-differences.md`. One that is fixed comes out of it and of the
  list in `tests/differential/`.
- No runtime dependencies. `src/` supports PHP 8.1 and runs in PHP-WASM: no extensions beyond
  `pdo_sqlite`, `mbstring` and `ctype`.
- `mysql_fold` affects indexes already stored in users' files. A change in the case map or in a collation can
  leave an index inconsistent: read "What a statement answers" in CONTRIBUTING first.
- Performance claims in the README and `docs/performance.md` come from measurements. Measure again
  before changing a number.
- A file that applications do not need is listed in `.gitattributes` as `export-ignore`.

Moodle, Omeka S and FacturaScripts Playground bundle this library. Their bugs in SQL are fixed here, not
with patches there. Releases are described in CONTRIBUTING; do not publish one unless asked.
