# 4. Name the package mysql-sqlite-bridge, and keep the namespace

Date: 2026-12-27. Status: accepted, not applied to the repository yet.

## Context

The library is going to be on Packagist, where a name cannot be changed. For a PHP developer, "mysql shim"
is something else: the old `mysql_*` functions on top of `mysqli`. `dshafik/php7-mysql-shim`, which does that,
has 839,059 downloads, and seven repositories on GitHub are called `mysql-shim`, this one among them.

## Options

| | For | Against |
|---|---|---|
| **`mysql-sqlite-bridge`** | No package or repository has it. In PHP, "bridge" is one interface on top of another | Outside PHP it may sound like a tool that copies data between the two |
| `mysql-sqlite-adapter` | Free too | Hides that there is an engine |
| `mysql-sqlite-compat` | Free too | The "compat" packages are about the `mysql_*` functions |
| `mysqli-on-sqlite` | Free too | One letter away from WordPress's `mysql-on-sqlite`, and leaves out Doctrine |
| `mysqlite-…` | Short | Taken on Packagist, npm and PyPI |
| `mysql-shim`, as now | Nothing to do | The confusion above |

## Decision

`erseco/mysql-sqlite-bridge`. The description and the first lines of the README say that it is unofficial and
built on WordPress's translator, so that nobody takes it for the official `wordpress/mysql-on-sqlite`.

**The PHP namespace stays `MysqlShim\`.** Composer does not ask for the two to be equal, no other repository on
GitHub uses that namespace, and changing it breaks what is already installed:

- alpine-omeka-s writes `driverClass = "MysqlShim\Doctrine\Dbal2\Driver"` in the `database.ini` of each site,
  and Moodle, Omeka S and FacturaScripts name the classes in their bundles.
- The patched translator calls our classes by their full name.
- Aliases for 26 classes would be more code, and both names would have to work for good. The new one would do
  nothing that the old one does not.

If it changes one day, it has to be in a major version, with aliases in the one before.

These stay too, because something outside this repository reads them:

- `mysql-shim on SQLite …`, which the Doctrine driver answers to `PDO::ATTR_CLIENT_VERSION`. The tests of
  alpine-omeka-s look for that text to know which database runs.
- The marks `// mysql-shim: <patch>` in the translator, which tell our lines from WordPress's. To change them
  is to change `translator/` for nothing.
- The variables `MYSQL_SHIM_*` and the folders `mysql-shim` of the applications. They are theirs.

## Consequences

- The address of the repository changes later, by hand. Until then every link here uses the present one, and
  GitHub redirects it afterwards. [The steps, in order](../rename-and-packagist.md).
- The tags up to v0.2.0 have the old name inside, and Packagist will show them under the new one.
