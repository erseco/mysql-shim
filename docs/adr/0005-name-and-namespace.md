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
- `autoload.php` gives each class its old name too. Alpine Omeka S writes the name of the Doctrine driver in
  the `database.ini` of each site, which stays in the volume when the image changes. Composer's autoloader
  has no alias: until now the package did not work when another project installed it.
- The SQLite files do not change. The one name inside them stays: the mark `mysql_shim_pages`, which
  `Statistics` leaves in `sqlite_stat1`.

## Consequences

- GitHub redirects the old address. The archive of a commit now has `mysql-sqlite-bridge-<commit>/` as its
  only directory, also for old commits, so a script that expects `mysql-shim-<commit>/` fails.
- Composer takes the name of every tag of a repository from the default branch. A project that had
  `erseco/mysql-shim` from this repository has to change its requirement.
- The ZIP files of the releases until 0.2.4 keep their names and their checksums.
