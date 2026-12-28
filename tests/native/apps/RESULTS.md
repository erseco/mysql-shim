# Application-level findings

These are historical observations from the original application experiment.
See the [follow-up](COMPARISON.md) for compatibility and the
[controlled comparisons](CONTROLLED.md) for the final timings.

All software, writes and state in this experiment are disposable. The
[matched protocol](VARIANTS.md) lists the reproducible inputs, commit IDs
and commands. The [initial two-arm pilot](README.md) uses different
versions and has its own measurements.

## What the clients replace

The portable controls run the Playgrounds' PHP database adapters. The
alternate workers change the connection configuration, load an explicit
test session and check the actual driver, included files and counters.
No experiment changes a shipped application default.

| Host | MySQL path with direct or official clients | What a successful runtime test bypasses | What remains |
| --- | --- | --- | --- |
| Moodle 4.5 / 5.3 | Original `mysqli_native_moodle_database` | One 194-line Playground class, `patches/shared/lib/dml/mysqli_sqlite_moodle_database.php` | Snapshot creation still requires this class. The independent 618-line SQLite PDO driver remains available. |
| Omeka S 4.3.0 | Original `Doctrine\DBAL\Driver\PDO\MySQL\Driver` | A host `driverClass` override and the pdo_mysql exception in the installer check | fileinfo handling, asset and module compatibility, worker setup and persistence |
| FacturaScripts 2026.85 | Original MySQL engine | One 202-line host adapter, `php/mysqli.php` | The generated config supplies a reserved local host and an explicit guest database mapping. |

Counts use physical lines including comments in the pinned host files.
The bypassed files remain in the matched bundles to hold the application
inputs constant. There are **zero upstream source deletions** and no
claimed download savings from stripping them. All MySQL paths still need
the portable SQL engine and its translator. Drivers additionally need the
session bootstrap and their own JSPI modules. Neither the fileinfo
workaround nor the filesystem, cache, PHP runtime or asset patches are
database-driver fixes.

The official PHP clients are the php-src extension sources built for the
stock JSPI runtime. See the [archived #42 helpers](https://github.com/erseco/mysql-shim/tree/a105b334103f286edee524b2c45f7c340082c470/tests/native/mysqlnd-wasm)
and the [original pilot revision caveat](VARIANTS.md#inputs-and-staging).
The runtime does not ship these clients by default. In each stock worker
mysqli or pdo_mysql reports 8.3.37 and mysqlnd reports mysqlnd 8.3.37.
The plugin reports 0.1.0-dev. It dispatches only designated local
connections to PHP. No claim is made about arbitrary remote hosts,
credentials, persistence or untested MySQL APIs.

## Functional scope

These earlier application checks used PR 33 at
`7e7cea50ff155777200bf789a33a9b8343d28f7d` and the official frontend
with PR 38 at `67e81375c1843a01a26e8b757941d4e6e31fea1c`. They precede
the metadata rollback and the isolated plugin gate. Preserve them as
functional evidence for those source versions only. Use separate
validation before timing the updated deployments.

The official-client qualification used a fresh Chromium
context for each test. The complete Playgrounds' MySQL database specs
passed on the tested configurations. The other acceptance criteria below
use separate scopes, so a failed backup or historical SQLite search
cannot be hidden by a passing dashboard.

| Playground | Original database spec with extra probes | Independent functional evidence |
| --- | --- | --- |
| Moodle 4.5 / 5.3 | **PASS** 8/8 for each version, including user and course setup, enrolment, gradebook, quiz submission, question bank, file metadata and search | Both versions loaded the original mysqli database class. Cold installation in the default browser path restores a prebuilt snapshot. |
| Omeka S 4.3.0 | **PASS** 5/5, including item creation, multilingual search and reopening | **PASS** 12/12 add-on and blueprint tests across PR 33, the official client with and without C on PR 33 and the direct replacement on PR 41. The guest installed Common, EasyAdmin, Mapping, Foundation, WebMCP and ThreeDViewer in separate scenarios. |
| FacturaScripts 2026.85 | **PASS** 7/7, including the corrected barcode fixture, sale, purchase and credit note | **PASS** 4/4 for MultiCompany and 4/4 for the dashboard's monthly tax and sales reports on the same four configurations as Omeka. |

Separate universal builds loaded both official clients in every host.
All four Chromium measurement probes passed. Each host used its own
original frontend. Loading the other client proves coexistence only.
No application needs both clients for its measured workflow.

The Omeka add-on tests checked a public site, item sets, resource templates,
vocabularies, REST listings, authenticated media, search and a stored map
point. Their success is bounded by the assertions in
[`omeka-addons.mjs`](omeka-addons.mjs). No conclusion follows about
arbitrary extension combinations, bulk migrations or search relevance on a
production collection.

## Boundary checks

| Control | Observed behavior |
| --- | --- |
| Native Moodle SQLite path, both versions | **PASS** for boot, requests and reopening. **FAIL** for gradebook order. Ana García came first instead of Ñandú Ávila. The live handle also reported `foreign_keys=0`, compared with 1 on the MySQL paths. |
| Historical Omeka SQLite fork | **PASS** for boot, requests and reopening. **FAIL** for an accent-insensitive title search. The result included “cancion popular” and omitted “Canción del mar”. |
| FacturaScripts through the original Playground probe | **FAIL** on a real transaction-aware client. The barcode setup did not commit. The matched fixture commits the single setup update explicitly in every arm and checks all twelve values on a separate request. |
| Moodle 4.5 plugin checkpoint | **FAIL** after persistence with the host's stale JSON hook registry, including on the portable control. **PASS** after expiring the 4.5 registry in a separate test copy. |
| Moodle forced full installer | **FAIL** before the installer reaches the application queries if the generated runner requires only `xmldb_file.php`. The standard DDL loader fixes dependency order. A separately initialized language manager also exhausted the 512 MiB PHP limit during finalization. **PASS** on 5.3 with the isolated DDL loader and temporary language cache corrections under PR 33 with official mysqli. |

The historical SQLite workloads fail a user-visible invariant. Exclude both
from the paired speed ranking. A successful dashboard alone would miss
each error. The accepted MySQL workloads use the exact same expected
rows across PHP, C and both forms of client.

## EasyAdmin export

The add-on tests exercise Common 3.4.98, EasyAdmin 3.4.55 and Mapping
2.4.2 on the official Omeka build. An active module can still fail an
operation. The separate `export` scope calls the real
`DatabaseBackup::exportTableData` on a synthetic item table. EasyAdmin
requests unbuffered queries with `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY`
before the row loop. The guest discards each output chunk and records
whether it reached INSERT and completed.

| Backend | PDO constant | Export result |
| --- | --- | --- |
| PR 33 with PHP Doctrine adapter | Host substitutes 1000 | **PASS** for writing the test rows. The shim materializes the rows. |
| PR 33 with official PDO on the PR 38 plugin | Original constant | **FAIL** before INSERT. Doctrine PDO exception with SQLSTATE HY000, code 1235. |
| PR 41 with direct PDO replacement | Original constant | **FAIL** before INSERT. PDOException with SQLSTATE IM001. |

Both clients resolve the constant. Neither demonstrated the required
streaming behavior. A working module install, login or media upload cannot
establish that a database backup will work. Do not remove the remaining
EasyAdmin workaround on this evidence. The test does not run mysqldump,
write a backup file or attempt a full restore.

A separate successor experiment with an explicit row cursor passed this
scope in Chromium on PR 33. A test-only counter also required at least
two pulls from the cursor. The PR 38 results and release timings here
retain the original plugin. They exclude that successor.

## Accounting checks

The sales invoice has quantities 3, 7 and 2, a 10% discount on the third
line and tax rates of 4%, 10% and 21%. The test checks the actual ledger
and persisted amounts. The comparison values below are integer cents.

| Document | Net | VAT | Total |
| --- | ---: | ---: | ---: |
| Sale | 9228 | 1526 | 10754 |
| Supplier invoice | 1999 | 420 | 2419 |
| Full credit note | −9228 | −1526 | −10754 |

The sale's VAT split is 38, 229 and 1259 cents. The reversal checks the
negative amounts, the customer credit and the sales return debit. It also
checks two accounting rows, then filters the report to the one credit
note after reopening. The rendered dashboard's monthly sales and taxes
move from 92.28 and 15.26 to zero for both. The persisted cents match
the independent MySQL 8.4.13 and MariaDB 11.8.10 controls for these
documents. These are specific persisted examples. They do
not establish full MySQL DECIMAL, overflow or rounding compatibility.
