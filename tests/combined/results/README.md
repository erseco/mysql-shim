# What the last run gave

30 December 2026. The library is named by the checksum of its PHP files (`reconstruct.sh` prints it), so a later commit
that only changes documents or tests does not make these results old, and one that changes a PHP file does.

| | Release | Series |
| --- | --- | --- |
| Library | 0.3.0, the one on npm: 53 files, `5079306fbc49cbbb52e3d70b11513a5b200373917b9668736fc2fb76854e2d88` | 62 files, `dbbece221373bb02949966aa84434eca7e765a58eba564f8db1c281298488b3a` |
| Playgrounds | the commits of [../README.md](../README.md) | the same |
| PHP, SQLite | PHP-WASM 8.3.37, SQLite 3.51.0 | the same |
| Browsers | Chromium 161.0.8219.4, Firefox 162.0.1, WebKit 27.2 | the same |
| Servers for the comparison | MySQL 8.4.13, MariaDB 11.8.10 | the same |

The scripts that gave them, as `git rev-parse HEAD:tests/combined/<folder>` prints them, and the archives of the plugins with
their SHA-256:

| | Scripts | Plugins |
| --- | --- | --- |
| Moodle | `045e4c061a892f9ea85b0e3c5a725463b47378fb` | [plugins.json](../moodle/plugins.json) |
| Omeka S | `55f1781c17d831d0a97cdd7f131187841a5f42b4` | [modules.json](../omeka/modules.json) |
| FacturaScripts | `0124fe971321be446ed66d851a533c1ed202c0d3` | [plugins.json](../facturascripts/plugins.json) |

## Compatibility

Each check of the series against the same check of the release. A plugin is "as before" when it has the same verdict, which is
not always a pass: see [PLUGINS.md](PLUGINS.md). "Not run" here is a module without a release for this version.

| | Browser | As before | Fixed | Better, not whole | Regression | Not run |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Moodle 5.3, the values read in the core flows | Chromium, Firefox, WebKit (each) | 298 | 85 | 0 | 0 | |
| Moodle 5.3, the plugins | Chromium | 33 | 0 | 0 | 0 | |
| | Firefox, WebKit (each) | 14 | 0 | 0 | 0 | |
| Omeka S 4.3.0 | Chromium | 244 | 45 | 3 | 0 | 7 |
| | Firefox, WebKit (each) | 154 | 45 | 3 | 0 | 7 |
| | Chromium, with `mysql_collations` (core flows) | 68 | 20 | 0 | 0 | |
| FacturaScripts 2026.85 | Chromium | 141 | 30 | 0 | 0 | |
| | Firefox | 73 | 4 | 0 | 0 | |
| | WebKit | 73 | 3 | 0 | 0 | |

One more check of FacturaScripts in WebKit has another label and is not counted: the plugin fsRepublicaDominicana, which fails on
MySQL too, stopped on a time limit and not on its error.

"As before" is not "as MySQL": it says that the series changed nothing there. How each application stands against the server:

| | Release, as MySQL | Series, as MySQL | With `mysql_collations` |
| --- | ---: | ---: | ---: |
| Moodle, its own DML tests, of 127 (MySQL 126) | 123 | 123 | 123 |
| Moodle, its own DDL tests, of 45 (MySQL 45) | 43 | 44 | 44 |
| Moodle, 68 kept SQL cases | 37 | 56 | 64 |
| Omeka S, 82 minimized statements | 41 | 57 | 57 |
| Omeka S, relevance of 24 full-text searches | 6 | 24 | |
| Statements of `../../differential/cases/`, of 2,310, as both servers | 1,141 | 1,842 | 1,967 |

With the option, `test_sql_equal` of the DML tests passes and `test_unique_index_collation_trouble` fails with the message that it
gives on MySQL. What is left in both columns, three DML tests and one DDL test, are the ones that open a second connection to the server.

- [PLUGINS.md](PLUGINS.md): each plugin and module, with its verdict on the release and on the series, and why when it does not pass.
- [moodle.json](moodle.json), [omeka.json](omeka.json), [facturascripts.json](facturascripts.json): the counts by group, each check
  that is not as before, and what was not run.

## Times, memory and storage

[TIMING.md](TIMING.md) has the tables, and `timing/` the rounds that they come from. `node ../report.mjs --markdown timing/*.jsonl`
writes the tables again. [docs/performance.md](../../../docs/performance.md) says what they mean.

They were taken on an Apple M4 with 16 GB, macOS 26.5.2 and Node 26.15.1.

## What was not run

- 19 of the 33 Moodle plugins, 90 of the 101 Omeka S modules and 19 of the 30 FacturaScripts plugins ran in Chromium only.
- `mysql_collations` ran in Chromium only: the core flows and the SQL cases, not the plugins.
- The applications were compared with MySQL 8.4. MariaDB answered the scenarios of `../../differential/` and not the applications.
- The plugins that talk to a service outside ran without it.
- Moodle's ranking of plugins is by the stars of their repositories, not by their installs.
