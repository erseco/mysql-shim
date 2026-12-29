# 5. Name the package MySQL SQLite Bridge and keep the PHP namespace

**Accepted on 2026-12-29.** The owner selected the name. The remote rename and
Packagist registration are separate owner actions.

## Context

The public name should identify both the input dialect and the storage engine.
Existing applications already import `MysqlShim\` classes and persist connection
settings. Changing those identifiers would require a coordinated PHP migration
across applications, snapshots and configuration files.

## Decision

Use **MySQL SQLite Bridge** as the display name and `erseco/mysql-sqlite-bridge`
for the future GitHub repository and Composer package. Keep the existing GitHub
address in links and package metadata until the owner renames the repository.

Keep the `MysqlShim\` PSR-4 mapping, class names and entry points. The pinned
translator calls these classes directly. Alpine Omeka S writes the DBAL driver
class into `database.ini` and checks the existing `mysql-shim` client identifier.
The adapters, upstream patch markers, `MYSQL_SHIM_*` variables and application
filesystem paths remain unchanged.

## Consequences

Consumers changing an existing Composer requirement must update the package
name and lock file. Install only one identity at a time. PHP imports and saved
driver configuration stay valid. Existing tagged archives keep their original
filenames. The standalone builder uses the new name for future ZIPs.

The [migration checklist](../rename-and-packagist.md) covers archive extraction,
URLs, generated metadata, release checks and publication. [ADR 0004](0004-distribute-the-patched-translator.md)
records the outstanding review of third-party distribution terms.
