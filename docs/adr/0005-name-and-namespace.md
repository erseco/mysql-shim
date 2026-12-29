# 5. Name everything MySQL SQLite Bridge

Date: 2026-12-29. Status: accepted.

## Context

The library was `mysql-shim`, which does not say on what it runs, and other projects use that name. It was
about to be published on Packagist for the first time, where a name cannot be changed later: another package
replaces it. Four projects used it, all with the same owner.

## Decision

- The name is MySQL SQLite Bridge. The repository and the Composer package are `erseco/mysql-sqlite-bridge`.
- The namespace is `MysqlSqliteBridge\`, and was `MysqlShim\`. Keeping the old one would have saved a change in
  four projects, and every new user would have to learn two names.
- `autoload.php` loads a class by its old name too. Alpine Omeka S writes the name of the Doctrine driver in
  the `database.ini` of each site, which stays in the volume when the image changes. An alias is only made
  when PHP looks for the class, and `instanceof` and `catch` do not look for it, so code has to use the new
  name. Composer's autoloader has no alias: nobody could install the package before.
- What is inside the SQLite files does not have the name, so they do not change.

## Consequences

- GitHub redirects the old address. The archive of a commit now has `mysql-sqlite-bridge-<commit>/` as its
  only directory, also for old commits, so a script that expects `mysql-shim-<commit>/` fails.
- The ZIP files of the releases until 0.2.4 keep their names and their checksums.
