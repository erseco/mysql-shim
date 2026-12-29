# 4. Ship the pinned translator with the library

Date: 2026-12-28. Status: proposed.

## Context

An external project could install earlier revisions and then fail on `Engine::open()`.
Composer [uses the root project's development requirements and repositories](https://getcomposer.org/doc/04-schema.md)
and [only runs root scripts](https://getcomposer.org/doc/articles/scripts.md). The old
installation depended on all three to obtain and patch the WordPress code.
A separate release ZIP cannot fix installs from Git source or GitHub commit archives.

## Decision

Track a single generated `translator/` tree for Composer and the standalone build.
Consumers need no install hook, plugin or runtime download. Doctrine DBAL 2.13.9
remains optional. Composer conflicts with `wordpress/mysql-on-sqlite` because both
load the same global classes. The engine checks the loaded file on first use.

[WordPress 3.2.1](https://github.com/WordPress/sqlite-database-integration/blob/6f2eb496b557901d0da05dc8403e6a0e7fd3a944/packages/mysql-on-sqlite/composer.json)
declares PHP 7.2+, 64-bit integers, PDO and PDO SQLite. Its component has no independent
Packagist release as of this review. Its `src/` matches the database directory in the
plugin release byte for byte. Substituting unmodified sources in disposable checkouts
gave the following results on PHP 8.4.29 across 2,775 PHPUnit tests, including the patch
inventory check.

| Translator | Errors | Failures |
|---|---:|---:|
| Unmodified 3.2.1 | 120 | 175 |
| [Unmodified trunk](https://github.com/WordPress/sqlite-database-integration/tree/13cf432a976f8ef3e28e5058a3b8363a037b1fe4/packages/mysql-on-sqlite) | 121 | 186 |
| Patched 3.2.1 | 0 | 0 |

A separate translator package would introduce a circular dependency on the library's
helpers. Reconsider a normal dependency when the official package can pass the same
suite and PHP-WASM checks. See [the upstream comparison](0002-stay-on-the-pinned-translator.md).

## Verification

Run the following from a full checkout. The builder checks the release SHA-256 before
applying the 28 named fixes and 15 optimization hunks. CI compares the whole directory,
including unexpected files. Change the dated notice when modifying a patch.

```sh
work=$(mktemp -d)
sh bin/build-translator.sh "$work/translator"
diff -ru translator "$work/translator"
php bin/patch-translator.php "$work/translator"  # already patched
sh tests/consumer/run.sh
```

The generated PHP totals 21,399 lines across 22 files. Seven files differ from
upstream (+513/−103 lines including change notices). Count the patcher and speed
diff as maintained inputs, separately from the generated tree and the 9,235
production PHP lines in `src/`. Keep `bin/` in archives for standalone builds.

## Distribution review

The project and WordPress declare GPL-2.0-or-later. WordPress's
[grammar source](https://github.com/WordPress/sqlite-database-integration/blob/6f2eb496b557901d0da05dc8403e6a0e7fd3a944/grammar-tools/MySQLParser.g4)
and the [Workbench lexer sources](../../THIRD-PARTY-NOTICES.txt) specify GPL version 2.0
and a separate linking permission, without an “or later” grant in those notices.
Both delivery formats preserve the notices and license texts. Before tagging or
publishing, confirm the applicable terms for the combined archive, the Composer
license field and the corresponding source to distribute for the generated grammar.
The project license field alone does not resolve those questions.
