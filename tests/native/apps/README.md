# Opt-in browser application experiments

Start with the [controlled results and commands](CONTROLLED.md) and the
[accepted decision](../../../docs/adr/0003-keep-the-portable-engine.md).
The [compatibility checks](COMPARISON.md) and pilot below retain their original
inputs. Only historical comparisons require optional native modules.

The stock Playground, host application sources and released bridge stay unchanged.
Use trusted, disposable builds only. The generated copies serve test-only PHP fixtures,
synthetic users and local development assets on loopback. Never deploy a staged tree.
Every run starts an isolated server, invokes Playwright with one worker and zero retries,
checks the selected engine, and removes its temporary Playwright output.

The earlier [client comparison](VARIANTS.md) and its [results](RESULTS.md)
add the package published then (v0.2.1),
two optimized PHP versions, native Unicode callbacks, replacement drivers,
the official clients on mysqlnd and historical SQLite references. The
original two-arm experiment below remains a separate observation.

## Inputs

The revisions and the lab sessions below are from before the namespace changed
([ADR 0005](../../../docs/adr/0005-name-and-namespace.md)). `autoload.php` keeps the old
names, but `get_class()` gives the new one, and the pinned Omeka S specification compares
the driver with the old one: repeat each measurement with the library revision that it
names. All are from before the change, and v0.2.4 is the last release with the old names.
Take these scripts from commit `7bc7477` then, the last one before the change. The ones
here ask for the new class names and for `mysqli.php`, and those libraries have neither.
That holds for the commands of [CONTROLLED.md](CONTROLLED.md), [COMPARISON.md](COMPARISON.md)
and [VARIANTS.md](VARIANTS.md) too.

| Playground revision | Application | Web runtime |
| --- | --- | --- |
| [Moodle](https://github.com/ateeducacion/moodle-playground/tree/8fa51d2513068c03b55ecdf303cd43e134cf37b6) | 5.3.2+ `e1db652ad257c0343e3fbb2c16c70629f91a551c` and 4.5.17+ `6c9700dc14937fc483502983acebc1ad86157d3e` | @php-wasm/web 3.1.71 |
| [Omeka S](https://github.com/ateeducacion/omeka-s-playground/tree/5286c6e68f21c38717d10abf2886568258653b6a) | 4.3.0 | @php-wasm/web 3.1.71 |
| [FacturaScripts](https://github.com/erseco/facturascripts-playground/tree/6c99723e57d2859622ae6ecc010426ee53b34312) | 2026.85 | @php-wasm/web 3.1.72 |

Each app loads its own locked PHP 8.3.37 JSPI binary and SQLite 3.51.0.
All three lock Playwright 1.66.1. The initial paired comparison uses bridge
`8cd30a2c1415c005b3d67a41f31b0a7ffb540a7c` (same library source as
the Playground pins). Check the revision separately when rebuilding.
Each control and candidate shares the exact application input archive and snapshots.

## Run the portable application probe

Use Node 26.15.1, PHP 8.4 CLI, Composer, Git, curl, zip, unzip, Perl and
shasum. Run from a clean library checkout. Supply a local checkout of
the pinned FacturaScripts Playground revision above. The script creates
a **new** directory, validates the official archive hash and runs seven
database tests in Chromium. It needs no PHP extension build, Emscripten,
private application or experimental checkout.

```sh
APP="$PWD/tests/native/apps"
mkdir -p build
BRIDGE_INSTALL_CHROMIUM=1 sh "$APP/facturascripts.sh" ../facturascripts-playground build/fs-test
```

Omit `BRIDGE_INSTALL_CHROMIUM` if the matching browser and OS dependencies
are already installed. An external build can use the same test by setting
`BRIDGE_ROOT` to a clean library checkout of v0.3.0 or later, which has `mysqli.php`, and supplying `MODULE` with
`ENABLE` for C, or `MYSQLND_MODULES` with `MYSQLND_SESSION` for the
official client. All four are local paths. The portable check still runs.
See [the input table](VARIANTS.md#inputs-and-staging) for tested versions.

## Compare deployments

The same `prepare.mjs`, `qualify.mjs` and `run.mjs` contract powers the
portable suite, optional client tests and recorded experiments. A qualified
stage contains the deployed app, an immutable `bridge.json` description
and a common measurement and workflow spec. `bench.mjs` takes any two
or more qualified stage directories as positional arguments. It verifies
the interpreter, driver activity and durability settings for every run.

For existing prepared applications, use `npm ci`, `npm run build:version` and
the host's worker and bundle scripts in separate fresh checkouts. Build with
`MYSQL_SHIM_DIR` pointing to the intended library checkout so `SOURCE.json`
contains the local reference. The hosts of these revisions read that name. Later
ones read `MYSQL_SQLITE_BRIDGE_DIR` and ignore it. Omeka and FacturaScripts also need
`npm run sync-browser-deps` and `npm run prepare-runtime` before bundling.
For Moodle, prepare **both** `MOODLE_405_STABLE` with PHP 8.3 and
`MOODLE_503_STABLE` with PHP 8.4 via `BRANCH=… npm run bundle`. Confirm the
source SHA in each manifest and presence of both SQLite and MySQL snapshots.
The paired measurements assume the MySQL snapshot boot path.

To compare two clean PHP trees with the same already prepared host,
create one distribution per revision. For example, the following uses
the portable FacturaScripts CI build and a sibling `candidate` checkout.

```sh
host="$PWD/build/fs-test/playground"
for name in control candidate
do
  tree="$PWD"
  if [ "$name" = candidate ]; then tree="$PWD/../candidate"; fi
  revision=$(git -C "$tree" rev-parse HEAD)
  dist="$PWD/build/dist-$name"
  sh "$tree/bin/build-dist.sh" "$dist"
  BRIDGE_DIST="$dist" node "$APP/prepare.mjs" facturascripts "$host" "build/$name-source"
  node "$APP/qualify.mjs" "build/$name-source" "build/$name" "$name" "$revision" 2026.85
  node "$APP/run.mjs" "build/$name" chromium suite || exit 1
done
node "$APP/bench.mjs" 10 chromium build/control build/candidate > build/pair.jsonl
node "$APP/report.mjs" control build/pair.jsonl
node "$APP/sizes.mjs" build/control build/pair.jsonl build/candidate
```

The [multi-deployment experiment](VARIANTS.md#matched-release-matrix)
uses this same runner. The early two-arm data below predate the unified
format. `node tests/native/apps/summary.mjs tests/native/apps/results/*.jsonl`
checks the archived pairs. Use `report.mjs` for all new measurements.

## Initial pilot protocol

Alternate control/candidate then candidate/control. Each observation consists of
two fresh browser processes. One measures boot and reopening, and the other runs
the original application workflow including rendering, assertions and journal
replay. A failed operation or a changed interpreter stops the comparison.
`summary.mjs` rejects partial or reordered pairs. It reports medians, nearest-rank
p95, and median absolute deviations. A positive timing reduction means less time.

* `boot_ms` runs from the original application boot helper through its readiness
  check. It includes a real blueprint, login, and the landing page. Moodle opens
  a prebuilt database. Omeka installs and seeds the site. FacturaScripts deploys
  assets, initializes the company, installs the probe and seeds customers and products.
* `starts_ms` times the worker's runtime loader through construction of the PHP
  object. This combines fetch, compilation and initialization. Resource Timing
  reports same-origin payload sizes and fetch durations independently. These
  overlap, so adding them double-counts work.
* `extract` runs from opening the zstd stream through writing the decoded USTAR
  files into MEMFS. `install` covers the host's installer up to automatic login.
  Moodle reports `snapshot` and `blueprint` separately. The Moodle login
  step is included in the blueprint duration.
* `requests_ms` times four uncached service-worker GETs through consumption of
  the HTML response and verifies the returned application page. The first is
  reported separately. Three warm requests per process yield thirty observations
  over ten independent starts. They exclude painting. The fixture records
  counters and PHP peak bytes at shutdown into temporary MEMFS on both arms.
  It consumes that temporary file before persistence. Linear memory samples
  are JSPI heap sizes at runtime creation and PHP request boundaries.

* `reload_ms` starts after the host confirms the persistence journal flush and
  ends at the original readiness checks. A second database probe then verifies
  both the persisted records and the execution backend on the reopened file.
* In [controlled runs](CONTROLLED.md), `workflow_ms` starts immediately before
  boot and stops after the last application assertion following reload. Earlier
  files used Playwright test duration. Keep them separate. The FacturaScripts user
  posts three sales lines, including a discount and three VAT rates. The test
  checks €92.28 net, €15.26 VAT, €107.54 gross, the receipt and five ledger
  lines before and after reload. Omeka creates six multilingual items, then
  checks order, accent-insensitive filtering, language tags and persistence.
  Moodle enrolls five students, writes ten manual grades and checks the grade
  report, filtering and persisted totals.
* `suite` runs each application's database tests and the diagnostic probe.
  `purchase` separately selects the FacturaScripts supplier, invoice, VAT and
  three ledger assertions. `quiz` uses Moodle's question bank, activity,
  attempt, grading and file APIs then checks that the records survive reload.
  `measurement` and `workflow` select the two timed tests individually.

For each metric, `improvement_pct` compares the two marginal medians.
`paired_reduction_pct` first takes a median within each arm (three GETs for
a warm measurement), then computes 100 × (control − candidate) / control
for each independent pair. It reports the median and median absolute deviation
of those percentages. With ten cold starts, nearest-rank p95 is the largest
observation. Report the paired effects and their dispersion together, particularly
when they disagree with a comparison of the marginal medians.

## Preliminary compatibility and timing observations

These are local, early measurements against the pinned application bundles.
The machine was also doing build work. The load average is recorded for every
arm. Small changes of sign across metrics and large deviations make these
unsuitable for a production speed claim. See [the samples](results/) for the
two browser processes per observation, materialized asset sizes and specific
test selections. The controls and candidates use the same release, locked
dependencies, snapshot files, storage policy, and real application actions.

The extension was compiled at `-O2` for the PHP 8.3 module API 20230831. Its
SHA-256 was `8d722ec4082beb2c64f6afe68c5394e158fb58ae2879b9097f6a9794932f1ae9`.
Every measured candidate opened the accelerated connection and returned
nonzero scan and classification counters for each of the four authenticated
pages. The matching controls returned zero. These counters are request-local.
The database probes also record separate direct, translated and canned counts
for the probes' own statements. Neither count is a complete SQL profile of
the rendered page.

Omeka's intentionally sandboxed PHP info iframe rejects injected scripts in
Chromium. Both arms record these console messages separately in
`sandbox_blocks`. Any other console error or uncaught page error fails the
measurement. The frame's permissions are unchanged. WebKit is Playwright's
WebKit build. Real Chrome uses Playwright's installed `chrome` channel.
Safari is outside this benchmark. The [check in installed Safari](COMPARISON.md#static-compatibility-and-installed-safari)
is `safari.mjs`.

GitHub Actions checks the saved pairs and uses a pinned application revision
with both complete FacturaScripts suites on Chromium. Installations, host
readiness and semantic checks are correctness gates.
Benchmark durations have no CI thresholds.

### Paired results

All 30 application pairs completed. Timings are milliseconds on an Apple M5
with 10 CPUs and 24 GiB RAM. Each timing column shows portable PHP then
PHP with all accelerator features. The last three columns refer to the
paired complete workflow. MAD is in percentage points.

| Application | Boot | Warm GET | Workflow | Median reduction | MAD | Faster pairs |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Moodle 5.3 | 12,413 / 11,937 | 647.30 / 715.80 | 28,296 / 30,006 | −3.13% | 10.98 | 4/10 |
| Omeka S | 4,933 / 5,101 | 94.90 / 91.70 | 16,083 / 17,107 | −4.42% | 6.18 | 3/10 |
| FacturaScripts | 7,894 / 7,505 | 50.65 / 55.15 | 15,740 / 15,744 | +4.92% | 5.23 | 6/10 |

The median one-minute load averages ranged from 12.8 through 18.1.
In each application, the median paired workflow change was smaller in
magnitude than its MAD. The results do not justify enabling native code
by default. For example, the FacturaScripts marginal medians differ by
just 4 ms even though the median within-pair change favors the extension.

### Initial browser checks

The [compatibility file](results/compatibility.json) records the exact
test titles, driver evidence and durations. Tests added later are shown
separately instead of counting them as part of the original suite run.
An installed Chrome check means one diagnostic boot, four authenticated
requests and a reopen.

| App | Chromium 161 | Firefox 162 | WebKit 27.2 | Chrome 159 |
| --- | --- | --- | --- | --- |
| FacturaScripts | PASS 5/5 | FAIL 4/5 | PASS 5/5 | PASS |
| Omeka S | PASS 5/5 | PASS 5/5 | PASS 5/5 | PASS |
| Moodle 4.5 and 5.3 | PASS 7/7 | NOT TESTED | PASS 7/7 | PASS 5.3 |

The Firefox failure follows the manufacturer form submit in the original
FacturaScripts database test. The same application test failed without
the extension. The independent invoice, MySQL-expression and diagnostic
checks ran in that browser. Chromium also passed the purchase-invoice
test on both arms (€19.99 net, €4.20 VAT, €24.19 gross) and the extra
Moodle 5.3 quiz test on both arms (10/10 grade, question version 1 and
a five-byte attachment checked again after reload).

The last two compatibility entries are a separate clean rehearsal on
the [WASM branch](https://github.com/erseco/mysql-shim/tree/b74807430fe7c102e9120ed93b6a3ea2354acb69)
using the FacturaScripts CI recipe, including the later purchase test.
Both passed 6/6 in Chromium. They are excluded from the paired timings.

### Payload accounting

[Recorded sizes](results/sizes.json) identify files by SHA-256. The table
combines the existing zstd application archive with gzip level 9 for the
worker, PHP WASM and actually requested extension and manifest files.
The PHP module alone is 18,067,183 raw / 6,975,532 gzip bytes. Omeka
and Moodle also request the same intl side module on both arms. The
new module is 13,727 raw / 6,496 gzip / 6,237 Brotli level 6 bytes,
plus 142 gzip bytes of manifest. These are offline compression controls.
The loopback server delivered identity-encoded binaries.

| Application | Archive delta | Selected control bytes | Selected candidate bytes | Delta |
| --- | ---: | ---: | ---: | ---: |
| Moodle 5.3 | +2,416 | 66,617,285 | 66,626,386 | +9,101 |
| Omeka S | +215 | 19,295,770 | 19,302,675 | +6,905 |
| FacturaScripts | −876 | 12,792,119 | 12,797,922 | +5,803 |

Archive changes include the PHP hooks, regenerated source checksum and
recompression. In particular the 2,416-byte Moodle change omits the
side module, its manifest and loader changes. These subtotals exclude
unchanged installation snapshots, shell resources, test-only modules,
generated application responses and persistence traffic.
