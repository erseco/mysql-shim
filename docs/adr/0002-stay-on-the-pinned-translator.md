# 2. Stay on the pinned translator

Date: 2026-12-27. Status: proposed.

## Context

[Record 1](0001-keep-a-small-transitional-library.md) says to look at the patches with every release of the translator. Its code
is now a package inside its repository (`packages/mysql-on-sqlite`), meant for use outside WordPress too, and its trunk is five
commits ahead of release 3.2.1. The question is whether this library, or some of its patches, can go.

## Options

1. **The official package alone, without this library.** It is the same code as trunk. It is not on Packagist and has no
   release of its own. It has no `mysqli` class, no Doctrine driver and no prepared statements.
2. **This library on trunk.** Two lines of `src/` change, and `translator-speed.diff` has to be made again.
3. **This library on release 3.2.1, with our patches.** What it does today.

## Evidence

Everything was run on 2026-12-27 with trunk `13cf432`, and compared with MySQL 8.4 and MariaDB 11.8.

| Trunk alone, in the recorded sessions | Statements | That fail only there | Tables with other data at the end |
|---|--:|--:|--:|
| Omeka S | 34,157 | 1,855 | 6 of 33 |
| FacturaScripts | 94,837 | 10,163 | 0 of 83 |
| Moodle | 116,386 | 271 | 8 of 499 |

With this library, no table differs, on 3.2.1 or on trunk. On trunk no answer of the 245,380 statements changes, so trunk gives
nothing that the three applications need.

Each patch was left out by itself, on 3.2.1 and on trunk. Tests fail each time, so none is redundant. 17 of the 28 are in open
pull requests upstream, and none of those is in a release.

## Decision

Option 3. The library stays, on 3.2.1, with all its patches. `docs/upstream-status.md` says what each patch waits for, and what
to change here in the same commit as the version.

- A fix that is good for everybody goes upstream, and its patch leaves when a release has it.
- The hooks for `Calls` and `CannedAnswers`, and the type of the geometries, stay with the library.
- The speed patch stays in one file, because it has to be made again with each version.

## What would change it

- **A release with the eight open pull requests.** Move to it: 17 patches go and 11 stay.
- **The new parser of upstream** ([#432](https://github.com/WordPress/sqlite-database-integration/pull/432) moves the driver to
  it). The speed patch goes. Everything that reads the syntax tree has to be written again: most patches, a part of `Calls`, and
  `SchemaChanges`. Before doing that, measure the translator alone again.
- **The official package on Packagist, with a place to add functions.** Then it can be a dependency, and not a patched copy.
- **The table above with zeros.** Then only the adapters are left, and the end of record 1 applies.

## Consequences

- A copy of the library holds a translator that differs from the release. The patcher stops when the text of upstream has
  changed, so a fix is never lost without notice.
- Trunk still calls itself 3.2.1. The checksum of the download is what tells them apart.
