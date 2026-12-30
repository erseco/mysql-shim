# Comparing application frontends

These are the original pilot inputs. For the final P1, P2, M1 and M2
revisions use the [controlled protocol](CONTROLLED.md#reproduce-the-comparisons).

Use separate disposable deployments for each experiment. Read [the setup and
baseline protocol](README.md) first. Leave installed applications and their
stock dependency locks alone. Everything here runs in a throwaway copy of
that build on loopback. Never deploy a generated worker or test module.

## Inputs and staging

Use the prepared source trees and locks in [the setup](README.md) with one
change. Rebuild Omeka 4.3.0 using
[PR 304](https://github.com/ateeducacion/omeka-s-playground/commit/796d258ca6d53cabcb17c04f55fb413f57df9679).
This keeps PR 302's official release and removes an explicit optimization
pragma now supplied by the library. Later Moodle PR 487 and FacturaScripts
PR 246 update the fetched library. Keep the same host builds for the matched
test. Replace their entire installed library via the overlay below, including
the version published then, v0.2.1. Never replace an application snapshot.

Build distributions from clean trees with `sh bin/build-dist.sh <new-path>`.
The first three rows reproduce the portable comparison. Native inputs are
optional and supplied externally. No build step in this directory checks
out a backend or fetches a dynamic module. For an ordinary comparison of
two PHP checkouts use [the generic runner](README.md#compare-deployments).

| Input | Commit | Contents |
| --- | --- | --- |
| `DIST_PUBLISHED` | `3c08a10e6c434af2dc368ac6776fbc926cb02e3d` | Published v0.2.1 |
| `DIST_P33` | `b853f94f8cda19acdaca62733eefdd01264a355a` | PR 33 after reverting per-table metadata selection |
| `DIST_EXPR` | `b853f94f8cda19acdaca62733eefdd01264a355a` + `de9cf49628d90cc8becedead74855171f4bc58aa` | Identical base with PR 41's single-file Expressions change |
| `MODULE`, `ENABLE` | `38344b1ceb9626e79e3adf01cb91ba7949d60b22` | O2 accelerator JSPI directory, matching `tests/native/accelerator/enable.php` |
| `DIRECT_MODULE`, `DIRECT_SESSION` | `0ac20ee01052fd8ab7a055b1e40c0d0db8e2201d` | Direct mysqli for Moodle and FacturaScripts |
| `DIRECT_MODULE`, `DIRECT_SESSION` | `a088b8b9a8d747c16548e6cd622a3b2cf161c1f9` | Replacement pdo_mysql for Omeka |
| `MYSQLND_MODULES`, `MYSQLND_SESSION` | `c9eb8f20751e9ae297cf3699406fe347b540d79e` | Historical JSPI 8.3 pilot with #38 at `50199cb2f5d1628228c15d3a7dd8130f550ba6cb`. Both identifiers are unavailable on GitHub. |

Those two pilot identifiers are provenance only. GitHub could not resolve
them during the final check. The [controlled comparison](CONTROLLED.md#what-ran)
uses the preserved #42 and #38 commits below. Its measurements stand separately.

Use the full PR 33 distribution for the Expressions control. The original
PR 41 branch predates the metadata correction. Its complete checkout
would mix two changes. In a clone containing both exact revisions, build
the candidate in a fresh directory as follows.

```sh
test ! -e "$DIST_EXPR" || exit 1
cp -R "$DIST_P33" "$DIST_EXPR"
git show de9cf49628d90cc8becedead74855171f4bc58aa:src/Expressions.php > "$DIST_EXPR/src/Expressions.php"
```

`controls.sh` records both SHA identifiers and verifies the checksum of
the complete deployed PHP tree. Earlier functional checks at
`7e7cea50ff155777200bf789a33a9b8343d28f7d` used the PR 42 build at
`663a30e6b685ca54f331e75d56027538c18ea563` with PR 38 at
`67e81375c1843a01a26e8b757941d4e6e31fea1c`. Do not pool their results.

Use the [PR 36 driver builder](https://github.com/erseco/mysql-shim/tree/3300a3be2b8d29d81e76f3723afd28b88007d6a8/tests/native/wasm)
with the matching direct driver sources, and the
[archived #42 compiler](https://github.com/erseco/mysql-shim/tree/a105b334103f286edee524b2c45f7c340082c470/tests/native/mysqlnd-wasm)
with [#38](https://github.com/erseco/mysql-shim/tree/d7ff8c281e720ca23b8832a15a1ec027fd0e347c/tests/native/mysqlnd)
for official clients. Use the same distribution in every arm of a frontend
comparison. Supply absolute paths to existing local inputs. Keep each
prepared control immutable. Use a new destination on every invocation.

### Single-variant example

```sh
APP="$PWD/tests/native/apps"
W="$PWD/build/application-lab"
mkdir -p "$W"
name=facturascripts
source="../$name-playground"
revision=b853f94f8cda19acdaca62733eefdd01264a355a
release=2026.85
BRIDGE_DIST="$DIST_P33" node "$APP/prepare.mjs" "$name" "$source" "$W/$name-php"
BRIDGE_DIST="$DIST_P33" BRIDGE_FEATURES=scan,classify,expressions,functions,collations,unicode \
    node "$APP/prepare.mjs" "$name" "$source" "$W/$name-c" "$MODULE" "$ENABLE"
```

The standard web runtime lacks the MySQL extensions. The replacement uses
one matching JSPI side module and its PHP session file. For Moodle and
FacturaScripts use the isolated `mysqli` build and session. For Omeka use
the `pdo_mysql` replacement build, not the differently named development
driver. Never mix a direct replacement with the corresponding stock frontend.

```sh
node "$APP/driver.mjs" "$W/$name-php" "$W/$name-direct" direct \
    "$DIRECT_MODULE" "$DIRECT_SESSION"
node "$APP/driver.mjs" "$W/$name-php" "$W/$name-official" mysqlnd \
    "$MYSQLND_MODULES" "$MYSQLND_SESSION"
node "$APP/driver.mjs" "$W/$name-c" "$W/$name-combined" mysqlnd \
    "$MYSQLND_MODULES" "$MYSQLND_SESSION"
```

The mysqlnd module directory holds one subdirectory per compiled extension
with its own JSPI manifest. Load mysqlnd first, the required official
frontend second and mysqlnd_bridge third. If enabled, the accelerator loads
last. `mysqlnd-both` adds both frontends. The driver shim uses
`localhost` and the official frontend uses the reserved `bridge.invalid`
host. Both require the mapped database name, absolute MEMFS path and
empty credentials. The caller disables mysqli persistence before startup.
The plugin must allow the Emscripten worker SAPI in its own build.

Moodle's default SQLite path still works independently. The explicit MySQL
path switches to `mysqli_native_moodle_database` and keeps the private MEMFS
connection settings from the existing adapter. Omeka's new configuration
selects Doctrine's original PDO MySQL driver, keeps the host's exact
pragmas and no longer exempts a missing pdo_mysql from the install check.
The browser's fileinfo workaround is separate. FacturaScripts keeps its
original engine and supplies an empty pragma list to preserve its defaults.
Each driver test verifies the active extension and checks that the original
PHP adapter was never included. Application queries still depend on the
library's PHP engine, lexer, translator, functions and metadata handling.

## Application qualification

For a large local matrix set `BRIDGE_LINK_PACKAGES=1` for the *subsequent*
stages to share only the prepared control's installed `node_modules`. Keep that
control available and immutable. The default makes independent copies. Never
install dependencies or edit the linked package tree during a comparison.

```sh
node "$APP/qualify.mjs" "$W/$name-php" "$W/$name-p33" p33 "$revision" "$release"
node "$APP/qualify.mjs" "$W/$name-direct" "$W/$name-d" replacement "$revision" "$release"
node "$APP/qualify.mjs" "$W/$name-official" "$W/$name-e" mysqlnd "$revision" "$release"
node "$APP/run.mjs" "$W/$name-e" chromium suite > "$W/$name-e-suite.json"
```

Choose the family's release, `2026.85`, `4.3.0`, `5.3` or `4.5`. For Moodle add
`install` after the release to force the original full installer in a separate
copy and use `CI=true` to select the host's built-in CI readiness deadline.
The ordinary benchmark loads the shipped snapshot and reports its own
timer. Never count that as building a schema. Include only like modes in the
same block.

FacturaScripts calls `autocommit(false)` when opening a connection. The
existing probe used a bare `UPDATE variantes` outside the application's
transaction handling. A real rollback on disconnect left the test products
without barcodes and the first line could not be added to the invoice.
Every qualified variant now wraps that single setup query in the application's
explicit transaction and checks the twelve stored codes on a new PHP request,
including the three distinct numeric-looking strings. The actual invoice,
purchase and credit note still use the real UI. The test for About checks the
selected server's exact suffix, `-sqlite` or `-bridge`. The unmodified
application's error reporting stays active. The SQL probe alone requests
`MYSQLI_REPORT_OFF` to read the error numbers of intentional failures.

The expanded Moodle probe made the old inline base64 launch parameter
17,486 bytes on the 5.3 mysqlnd host. Node rejected the request with HTTP
431 before any PHP code ran. The qualified fixtures pass the identical JSON
bytes via the supported same-origin `blueprint-url` option in every arm.
The test server stays on loopback. The runner removes its generated blueprint
afterwards. This local JSON transfer counts in the measured cold bytes.

Keep optional external feeds out of a matched offline run. Omeka's real
Modules page and dashboard check remote releases when enabled. We observed
a late CORS failure and a failed resource request in addition to the four
intentional sandbox messages. The qualified probe uses Omeka's supported
`version_notifications=0` blueprint setting on all arms. The assertion still
fails on any unexpected console or page error. FacturaScripts already seeds
an offline Forja cache. The test copy applies that same empty cache value to
`dashboard-news` so the full dashboard does not depend on the public news
API. These fixture changes are independent of database compatibility.

The boot timer ends on the original usable landing page. In the independent
measurement run `to_dashboard_ms` also includes the first fully rendered
dashboard. Moodle lands there directly. Omeka and FacturaScripts open the
dashboard and navigate back to Modules or Customers before the four dynamic
requests. The latter two also report the dashboard navigation separately.
Rendered dashboards, four requests, store and reload share a single browser
context and worker lifecycle. The application-specific workflow uses a fresh
browser and includes another cold startup.

## Checked inputs and deployment sizes

For several releases of the library, point `BRIDGE_PACKAGE_STAGE` at an already
prepared, immutable copy of the exact host to reuse its installed packages
during `prepare.mjs`. The app and revision, runtime and Playwright versions
and dependency lock must match. This optional local shortcut leaves the
original application checkout alone. Record each distribution checksum and
revision next to the captured data. For accelerated and profiled copies keep
the unmodified input digest as well as the final installed digest. The
application probe recomputes the installed PHP checksum on the live site.

Use `node "$APP/sizes.mjs" <first-stage> <matrix.jsonl> <next-stage> ...`
after a successful run. This compresses the actual worker and requested
runtime files, including every frontend, manifest, mysqlnd, plugin and
accelerator present. The worker embeds the session code. Each binary must
match both a recorded response size and its manifest source digest. The
`totals` include the already compressed core bundle, these binaries, the
manifests and the worker. They exclude the common shell, snapshots, generated
fixtures and unrelated assets. Gzip at level 9 and Brotli at quality 6 are
offline estimates. Do not equate them to the complete observed cold body
counts on the loopback server. The latter exclude dynamically rendered
service-worker pages and report any unavailable response counts. When the
browser lacks a response body byte count, a complete static GET with status
200 may supply the encoded Content-Length. Such counts are tracked separately.

## Optional functional probes

The existing caller keeps the original applications' assertions. Additional
scopes address real UI operations or supported application APIs in the in-memory
worker, using deterministic synthetic test data.

```sh
node "$APP/run.mjs" "$W/$name-e" chromium measurement
node "$APP/run.mjs" "$W/$name-e" chromium workflow
node "$APP/run.mjs" "$W/$name-e" chromium purchase
node "$APP/run.mjs" "$W/$name-e" chromium credit
```

The last two are specific to FacturaScripts. Check the original sale, credit
and journal lines before and after reload. The return must negate all three
tax bands and the discount. The credit note search must then produce one row.
The separate supplier invoice verifies 19.99 net, 4.20 tax and 24.19 payable.
The application creates all accounting entries.

Moodle's `quiz` scope uses its course and activity APIs, question bank, student
attempt, grade and file storage. It verifies the persisted rows again after
reload. Moodle 4.5 submits and grades through its earlier
`process_finish` method. The `workflow` scope already includes the rendered
gradebook and student search. In `install` mode the generated host's original
runner requires `xmldb_file.php` without its base class. The isolated test
uses Moodle's `ddllib.php` entry point to load the dependencies in order.
The host creates a language manager while installation caches are disabled.
Entering Moodle's temporary cache scope and refreshing the manager there
avoids repeatedly loading the same language packs. The fixture restores
the normal manager after `admin_apply_default_settings` and explicitly
requires the success message for defaults. No memory limit is raised.
The actual schema, plugin, finalization and theme stages must all return
their normal success markers.

```sh
node "$APP/inputs.mjs" "$W/inputs"
node "$APP/extras.mjs" "$W/$name-e" "$W/$name-addons" "$W/inputs"
node "$APP/run.mjs" "$W/$name-addons" chromium plugins
```

Download the optional pinned inputs only in a staging environment.
`inputs.json` records public URLs and SHA-256 digests. Nothing is downloaded
from the internet by the test fixture when a browser installs an add-on.
Keep all fetched payloads outside the repository. The extra fixture tests
MultiCompany with two independent company selections. For Omeka it tests
Common, EasyAdmin, Mapping, the Foundation theme, vocabulary and resource
templates, a REST listing, full-text and multilingual search, authenticated
media upload, point persistence and a public site. Two further checks install
the ATE WebMCP and ThreeDViewer blueprints, substituting only their verified
local asset URLs and adding the diagnostic module.

Moodle does not need the pinned downloads. Its checkpoint probe provisions a
local plugin and restores the edited content, protected file, language data
and hook after reload. To test 4.5 separately, the optional final argument
`expire-hooks` also expires the 4.5 hook registry in the throwaway copy of
the host's restore step. Run the unmodified checkpoint first. Only the PHP
registry is expired in the host, while Moodle 4.5 reads a JSON registry.
This behavior is independent of the database driver.

On the FacturaScripts add-on copy the separate `credit` scope also visits
the rendered monthly sales and tax report before the return and after
reopening. The expected amounts are 92.28 and 15.26 before reversal,
then zero for both.

Use `node "$APP/run.mjs" "$W/$name-addons" chromium export` for Omeka's
additional EasyAdmin probe. Feed only a synthetic item table to
`DatabaseBackup::exportTableData`. The real writer processes the rows.
The test records whether it reached INSERT and completed, discarding the
actual output. No dump, shell, files or external server are involved.
The portable test uses the host's numeric PDO constant substitution. Both
MySQL client tests remove that substitution. This is a separate check of
an unbuffered query, beyond activation or opening a module page.

## Matched release matrix

Export the three `DIST_*` paths in the table. To add the C accelerator
export `MODULE` and `ENABLE`. To add the official client export
`MYSQLND_MODULES` and `MYSQLND_SESSION`. Supplying both pairs also
prepares their combination. `controls.sh` verifies the checksum of every
installed PHP tree, shares the locked package directory within that build
and creates three, five or nine qualified stages per version.
Keep the source directories outside the destination. For example, for
FacturaScripts run the following from the library checkout.

```sh
APP="$PWD/tests/native/apps"
W="$PWD/build/controls"
mkdir -p "$W"
sh "$APP/controls.sh" facturascripts ../facturascripts-playground "$W/fs"
v="$W/fs/2026.85"
set -- "$v/published" "$v/p33" "$v/expressions"
if [ -n "${MODULE:-}" ]; then set -- "$@" "$v/p33-c" "$v/accel"; fi
if [ -n "${MYSQLND_MODULES:-}" ]; then
    set -- "$@" "$v/p33-mysqlnd" "$v/mysqlnd"
    if [ -n "${MODULE:-}" ]; then set -- "$@" "$v/p33-combined" "$v/combined"; fi
fi
for d in "$@"; do node "$APP/run.mjs" "$d" chromium suite || exit 1; done
node "$APP/bench.mjs" 10 chromium "$@" > "$W/fs.jsonl"
node "$APP/report.mjs" p33 "$W/fs.jsonl" > "$W/fs-p33.json"
node "$APP/report.mjs" p33 --compact "$W/fs.jsonl" > "$W/fs-summary.jsonl"
node "$APP/report.mjs" published "$W/fs.jsonl" > "$W/fs-published.json"
first=$1
shift
node "$APP/sizes.mjs" "$first" "$W/fs.jsonl" "$@" > "$W/fs-size.json"
```

Choose `omeka-s` with `4.3.0`, or `moodle` with each of `4.5` and `5.3`,
for the other comparisons. Allow ample disk space for separate rebuilt
worker packages. Always check that all invocations completed. A missing row,
unexpected runtime, changed stage hash or failed assertion invalidates the
corresponding matrix. No retries occur. Run only one timing job at a time.

The first three labels select the published, PR 33 and PR 41 distributions.
`p33-c` and `accel` add all six optional C features to PR 33 and PR 41,
respectively. `p33-mysqlnd` and `mysqlnd` switch each to the official PHP
frontend and the plugin. `p33-combined` and `combined` also load the
accelerator. The direct driver remains a separate functional experiment.
Keep all other web extensions unchanged. Loading both official clients is
a separate functional test using the `mysqlnd-both` option.

Use the same Chromium build and a fresh browser for each probe. Adjacent
blocks reverse the order. Ten blocks with nine arms are a partial Williams
design. Every pair of neighbours occurs in each direction once or twice.
Positions are only fully balanced at eighteen blocks. In ten blocks the
control occurs five times before and five times after each candidate.
The runner verifies a consistent PHP and SQLite
version, SAPI, integer width, memory limit, OPcache mode and live connection
PRAGMAs. It also checks the worker, fixtures, installed library, modules,
SQLite collation and real per-request driver counters. The unmeasured
read-only collation challenge uses the actual application handle.

Each arm has an independent cold browser for the diagnostic run and
another for the complete original application workflow. No separate warm-up
is applied to a cold start. After the dashboard the first dynamic GET is
reported separately. The next three GETs yield 30 observations over ten
cold contexts. Use the three-request median in each block for paired
comparisons. Report medians and median absolute deviations, with the
nearest-rank p95 only for n ≥ 20. A positive paired reduction means
lower time or fewer bytes. Inverse median latency estimates serial throughput.

The compact JSONL table includes one record per deployment, medians for
all metrics and the paired results for dashboard, warm GET and workflow.
`saved_mad_pct` is the median absolute deviation of paired percentage
reductions in percentage points. `pairs_lower`, `pairs_higher` and
`pairs_equal` separate faster, slower and tied blocks before rounding.
The default report retains each metric's full summary against the
selected control. All comparisons use the same raw elapsed times.

The heap fields report the first, maximum and last observed WASM linear
memory capacities across boot, the four GETs and reopening. Reloading can
start another interpreter. Treat these values as capacities, never as
live allocator bytes or tab RSS. `warm_php_bytes` is the maximum of the
four requests' PHP peaks. `sampled_php_bytes` also includes both independent
verification requests. Neither measures the peak inside the installer.

The first measured business write and read are the first stored grade batch
and persisted grade check, first item submission and item check, or invoice
submission and accounting check. The complex reads are the rendered
gradebook, accent-insensitive title search or invoice listing. Moodle's
write includes its own grade validation. The complete workflow also covers
all intervening UI operations, durable store and a verified reopening.

Use `BRIDGE_PROFILE=/path/to/tests/native/profile/instrument.php` from
`27fee555b3e8055874e720a9f5c61dab5878b81c` with `prepare.mjs` to stage a
separate diagnostic copy. Use a label ending in `-profile` in
`qualify.mjs`. Run its `measurement` scope and inspect `sample.warm[].sql`.
The engine wrapper closes each query's exclusive residual after the deeper
timers. The matching request timer starts at the PHP hook. It excludes
browser rendering, pre-hook application work and runtime startup. Never
combine these instrumented samples with release timings.

Summarize one or more diagnostic files with
`node "$APP/components.mjs" <measurement.json> ...`. Each warm request
records the client wall time, elapsed PHP time after the hook and engine
subtimers, all in milliseconds. Use total component time divided by total
engine time for the mix. The optimistic upper bound assumes all measured
engine time disappears while every other cost stays fixed. It includes
instrumentation and should not be used as a predicted release speedup.
Use `node "$APP/qualification.mjs" <functional-report.json> ...` to retain
functional outcomes, browser identity, active modules and counters without
the raw diagnostic logs.

## Historical SQLite controls

Prepare Moodle's reference from exactly the same two-version bundle. Select
the application's SQLite path, its matching snapshot and its existing
`sqlite3_pdo_moodle_database` class. Record the observed PDO settings.

```sh
node "$APP/reference.mjs" moodle ../moodle-playground "$W/moodle-ref"
for v in 4.5 5.3; do
    node "$APP/qualify.mjs" "$W/moodle-ref" "$W/moodle-$v" sqlite \
        8fa51d2513068c03b55ecdf303cd43e134cf37b6 "$v"
    node "$APP/run.mjs" "$W/moodle-$v" chromium measurement
    node "$APP/run.mjs" "$W/moodle-$v" chromium workflow
done
```

For Omeka, the historical fork branch is gone. Resolve the last known
4.3.0 source by commit and keep the original historical Playground. Copy
only the later fixtures into its disposable checkout before building.
The test helpers need the same runtime and Playwright lock as PR 302.

```sh
git clone --no-checkout https://github.com/ateeducacion/omeka-s "$W/fork"
git -C "$W/fork" fetch --no-tags origin 97e03da7d2281c8cc7ae75ea239d189126c0d4b7
git -C "$W/fork" checkout -b feature/reference-omeka-app 97e03da7d2281c8cc7ae75ea239d189126c0d4b7
git clone --no-checkout https://github.com/ateeducacion/omeka-s-playground "$W/host"
git -C "$W/host" checkout --detach 7df7e8f6bf31e9a6858305ff1ba6776a588494aa
git clone --no-checkout https://github.com/erseco/mysql-shim "$W/bridge"
git -C "$W/bridge" checkout --detach 8cd30a2c1415c005b3d67a41f31b0a7ffb540a7c
git -C "$W/host" archive 5286c6e68f21c38717d10abf2886568258653b6a \
    tests/e2e/mysql-shim.spec.mjs tests/e2e/helpers/probe.mjs \
    tests/e2e/fixtures/MysqlShimProbe > "$W/probes.tar"
tar xf "$W/probes.tar" -C "$W/host"
(
    cd "$W/host"
    export OMEKA_VERSION=4.3.0 OMEKA_REF="$W/fork" OMEKA_REF_BRANCH=feature/reference-omeka-app
    export MYSQL_SHIM_DIR="$W/bridge"
    npm ci --ignore-scripts --no-audit --no-fund
    npm run build:version
    npm run sync-browser-deps
    npm run prepare-runtime
    npm run build-worker
    npm run bundle
)
node "$APP/reference.mjs" omeka-s "$W/host" "$W/omeka-ref"
node "$APP/qualify.mjs" "$W/omeka-ref" "$W/omeka-fork" sqlite \
    7df7e8f6bf31e9a6858305ff1ba6776a588494aa 4.3.0
node "$APP/run.mjs" "$W/omeka-fork" chromium measurement
node "$APP/run.mjs" "$W/omeka-fork" chromium workflow
```

Keep these independent of the MySQL rankings. The reference boots do not
establish equivalent application behavior. A missing row or wrong user
order is a failed workflow. Do not edit the expected results or substitute
a different collation. The FacturaScripts host has no separate application
SQLite implementation for this comparison.

## Separate static Asyncify check

Use PR 42's `make static RUNTIME=both MODE=asyncify BRIDGE=plus` and
the original PR 35 accelerator at
`af9c4f06087d6f8df4b334cfe8a3218f15d7883a`. The built-in modules use
that implementation without the later Unicode tables. Use fresh staged
directories. Set `O2` and `O2_ENABLE` to that accelerator's JSPI module
and matching PHP enabler, and `ASYNCIFY` to the static build's
`static-both-plus-asyncify` directory. They are separate source inputs.
Do not pass the Unicode flags from the matched experiment.

```sh
unset BRIDGE_FEATURES BRIDGE_PROFILE
BRIDGE_DIST="$DIST_P33" node "$APP/prepare.mjs" "$name" "$source" "$W/$name-old-c" "$O2" "$O2_ENABLE"
node "$APP/driver.mjs" "$W/$name-old-c" "$W/$name-both" mysqlnd-both \
    "$MYSQLND_MODULES" "$MYSQLND_SESSION"
node "$APP/qualify.mjs" "$W/$name-both" "$W/$name-dual" legacy-dual "$revision" "$release"
node "$APP/static.mjs" "$W/$name-dual" "$W/$name-static" "$ASYNCIFY"
node "$APP/run.mjs" "$W/$name-static" chromium measurement
node "$APP/run.mjs" "$W/$name-static" chromium workflow
```

For an unaccelerated comparison on the same PHP version, use
`make static RUNTIME=both MODE=asyncify BRIDGE=plugin`. Use the
`static-both-plugin-asyncify` directory and the qualified
`mysqlnd-both` PR 33 deployment without the C accelerator. Never supply
an enabler to that variant.

The JSPI stage provides the same session, loader configuration and checks.
The static copy omits the external bridge and client directories, forces
the Asyncify adapter in a private copy of the locked web package and loads
the local JavaScript glue and WASM binary. The host still controls its
Emscripten options and any bundled Intl data. The test verifies the actual
runtime's async mode, requested WASM size, loaded extensions, application
session and live query counters. The loader anchors are version-specific.
No installed package or dependency lock changes. The release matrix rejects
these stages because the interpreter and accelerator differ.
