# Portable PHP and the official MySQL clients after integration

For the [controlled follow-up](CONTROLLED.md) use the matched four-arm runs.
The revisions and earlier observations below remain the historical controls.

Use only disposable installations with synthetic accounts. The [decision](../../../docs/adr/0003-keep-the-portable-engine.md) concerns what to ship.
The [original findings](RESULTS.md) and [historical matrix](VARIANTS.md) used different inputs.
Keep those samples separate.

These runs came before the corrections were in main, and keep the revisions they used. Their commands need the
scripts of commit `7bc7477` ([Inputs](README.md#inputs)): `stage.mjs` only accepts the libraries of then, and
`restore.inc` here asks for the new class names. Main has since merged
[#51](https://github.com/erseco/mysql-shim/commit/1b5687288bbd33c0c3a49f6467a002c6f42cc587), [#49](https://github.com/erseco/mysql-shim/commit/9e9e8b2eb21dbd1fb4ca0107e0b7ffa6b2bae181) and
[#46](https://github.com/erseco/mysql-shim/commit/ebfee6ae1e1080ed52f8785ff38ae07dd3502552). On 28 December 2026 its library was the one of the [integrated portable control](#integrated-portable-control)
with one more correction: an unbuffered DBAL connection also reads `LAST_INSERT_ID()` and the metadata, which failed
with error 1235 in the control. #35–#39 and #42–#44 are closed. Their commits stay available as evidence,
and no check in this repository needs them.

## Software

| Label | Library or overlay | Revision |
| --- | --- | --- |
| p33 | Merge of #33 | `73d2a2a7efa98d8f76dd4db5e19f504fc6d160c1` |
| main | #33, #31, #45, #34, #47, #48 and #40 | `5206cc70f68469a26dfb3e27e752ac932615236f` |
| expressions | main with #41 | `a120913ec9a9e67216e28ea07350f9afc2293932` |
| hybrid | main with #35 and #36 | `af9c4f06087d6f8df4b334cfe8a3218f15d7883a`, `313b6a0b4615e0f1d2a94c69719a9b7c809b0e59` |
| compact | main with #43, including the Unicode tables | `99fb45996e8ff9fe4529e1040de12d9535f7d376` |
| mysqlnd | main with #38 and #42 | `67e81375c1843a01a26e8b757941d4e6e31fea1c`, `663a30e6b685ca54f331e75d56027538c18ea563` |
| expr-mysqlnd, combined | Same plugin over expressions or compact respectively | Same inputs as above |
| native-cursor | Apply only #44's cursor patch, session and plugin to main | `3a2e169b619c7127789a6ee3a5dbc747a7d5348e` |
| portable-guard | #46 on main | `7819d2bd75667bd28c3463c11937e1faacfdeffd` |
| dbal-id | #49 on main, Omeka only | `d80972bb07101a2a69d89fbd6f98ddef56c9d2b7` |
| allportable | Disposable #46, #49 and #51 control | Git tree `d31307a830a9d8b9f42a13e9b3907097ccd9e634` |
| nd-fixed | Updated #38 and #42 on the same main | `d7ff8c281e720ca23b8832a15a1ec027fd0e347c`, `a105b334103f286edee524b2c45f7c340082c470` |
| dual-fixed, static-asyncify | Both official clients, stock JSPI or custom Asyncify | Same source as nd-fixed, [binary and session digests](results/integrated/universal.json) |
| expr-fixed, combined-fixed | Updated plugin on expressions or compact | Same inputs as nd-fixed |
| cursor-fixed | Updated #44 with the #42 toolchain | `78478f9f29af769af458deb4254a974ed02e0e92` |
| thin-fixed | Updated #44 binary and the delegated session on #46 | [Session patch](delegate-cursor.patch) |

The staged expression overlay is `de9cf49628d90cc8becedead74855171f4bc58aa`'s change to
`Expressions.php` on main. Its source matches the updated #41. The portable cursor
stages used `4b99873d077ac43246cf7aedcfeed07687918b3b`. Its `src` tree
`a3257397446af48e7a959bf220219660217f26b1` is unchanged at the reported #46 head.
The integrated tree recipe pins the intermediate #46 commit `e31190e`.
The subsequent change is limited to the WASM regression harness, CI and docs.

Use [the host build instructions](README.md#inputs) with the following locks.
Keep the same source bundle and SQL settings within each comparison.

| Playground | Host commit | Application | @php-wasm/web |
| --- | --- | --- | --- |
| [Moodle](https://github.com/ateeducacion/moodle-playground/tree/8fa51d2513068c03b55ecdf303cd43e134cf37b6) | `8fa51d2513068c03b55ecdf303cd43e134cf37b6` | 4.5.17+ `6c9700dc14937fc483502983acebc1ad86157d3e` and 5.3.2+ `e1db652ad257c0343e3fbb2c16c70629f91a551c` | 3.1.71 |
| [Omeka S](https://github.com/ateeducacion/omeka-s-playground/tree/796d258ca6d53cabcb17c04f55fb413f57df9679) | `796d258ca6d53cabcb17c04f55fb413f57df9679` | Official 4.3.0, DBAL 2.13.9 | 3.1.71 |
| [FacturaScripts](https://github.com/erseco/facturascripts-playground/tree/6c99723e57d2859622ae6ecc010426ee53b34312) | `6c99723e57d2859622ae6ecc010426ee53b34312` | Official 2026.85 | 3.1.72 |

The test machine was an arm64 Apple M5. Node 26.15.1, Playwright 1.66.1, PHP 8.4.29 CLI
with SQLite 3.55.0 and PHP 8.3.37 WASM with SQLite 3.51.0. Both reported eight-byte PHP integers.
The binary checks use PHP API 20230831 on WASM and 20240924 on CLI.
Build the optional modules from the pins in the table in separate worktrees.
See the [JSPI setup](VARIANTS.md#inputs-and-staging). Use the matching enabler and
session, never an old experiment's copy of the entire PHP library.
The mysqlnd plugin alters process-wide method tables. Isolate it, disable persistent
mysqli connections, use only the lab host and a fresh explicitly selected database.
Do not load it in a process that also serves MySQL traffic.

## Capture and replay

Start with `sh bin/build-dist.sh` in the clean main checkout and the
[profile dependencies](../profile/README.md#start-with-a-correctness-control).
For the CI-sized portable example, `facturascripts.sh` prepares the host and the copy.

```sh
set -eu
umask 077
app="$PWD/tests/native/apps"
profile="$PWD/tests/native/profile"
work=$(mktemp -d)
sh "$app/facturascripts.sh" ../facturascripts-playground "$work/build"
host="$work/build/playground"
dist="$work/build/dist"
rev=$(git rev-parse HEAD)
BRIDGE_LINK_PACKAGES=1 BRIDGE_PACKAGE_STAGE="$work/build/control" \
    node "$app/capture.mjs" facturascripts 2026.85 "$host" "$dist" "$rev" "$work/private"
trace="$work/private/session.jsonl"
db=$(cat "$trace.db")
for target in cli 8.3; do
    VERIFY=fields OPCACHE=1 node "$profile/replay.mjs" "$target" php-mysqli "$dist" "$db" "$trace" > "$work/$target.json"
done
```

Record the actual revision that supplied the distribution. Use a new directory for
each capture. For Moodle, set `CI=1` to use the existing installer deadline and pass
`moodle 4.5` or `moodle 5.3` and the matching built host. For Omeka pass
`omeka-s 4.3.0`. Do not reuse the example's FacturaScripts package directory for
other hosts. The capture runs one Chromium workflow from an empty database.
It records SQL once at the public engine boundary after adapter binding.
Reentrant table filling stays inside the engine. A private browser cache carries
each batch across reloads. The script checks batch lengths, database identity and
request contiguity. The trace and per-statement results may contain secrets even
for a synthetic installation. Never commit or upload them.

Replay a single capture across candidates. The CLI starts a new process per request.
Node uses one interpreter and separate PHP requests. WAL, synchronous NORMAL,
OPcache enabled and JIT disabled apply within each run. Each session gets its own
database. Supply the official modules for the target ABI. For example, with
`nd` a copy of the same installed library containing #42's `Session.php` at its root,
and `plugin` the local CLI plugin or its Node manifest, run

```sh
VERIFY=fields OPCACHE=1 node "$profile/replay.mjs" "$target" mysqlnd-mysqli "$nd" "$db" "$trace" "$plugin" > "$work/driver.json"
node "$profile/summary.mjs" "$work/$target.json" "$work/driver.json"
```

For Omeka use `DBAL_VENDOR` pointing to DBAL 2.13.9's vendor directory on both
sides and the `library` and `mysqlnd` backends. For an accelerator, apply
`enable.php` only to an additional disposable PHP copy. Use `accelerator` in
place of `library` or add `ACCELERATED=1` to the mysqli or mysqlnd command and
append the accelerator module. Node already has the official clients. A browser
JSPI distribution must also supply mysqlnd and the selected frontend.

The normal `VERIFY=1` digest covers the entire answer. `VERIFY=fields` makes
the four parts inspectable separately. Store each comparison privately and
compare within one PHP runtime. The summary rejects any answer, transaction,
error or stored-table mismatch. A matching final table digest alone is insufficient.
Use the same verification mode on both sides. The engine's diagnostic counters
may differ between correct implementations. Do not rank the time of any verification run.

## SQL correctness

[Aggregate results](results/integrated/replay.json) for **100,096 statements from 186 requests**.
Both CLI and Node gave the same discrepancy counts when each compared the same
input within its own runtime. These are counts from verification. They cannot
be used to estimate time saved.

| Workflow | Requests | SQL | Direct | Translated | Canned | Returned rows | Reopened tables |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Moodle 4.5 | 80 | 45,142 | 32,310 | 2,287 | 10,545 | 1,163,023 | 503 |
| Moodle 5.3 | 42 | 42,960 | 30,726 | 2,198 | 10,036 | 1,080,875 | 508 |
| Omeka S | 34 | 1,088 | 979 | 109 | 0 | 4,883 | 41 |
| FacturaScripts | 30 | 10,906 | 7,958 | 1,055 | 1,893 | 22,411 | 92 |

* **PASS** for #41, #46, hybrid and compact against main on all four captures.
  Session replays use the ordinary buffered interface. The export checks exercise streaming separately.
* **PASS** for mysqlnd through mysqli on Moodle and FacturaScripts, including
  the expression, combined, native cursor and delegated variants.
* **FAIL** for main's Omeka DBAL driver versus official PDO on the plugin.
  All 118 differing answers had a different client insert ID only. The rows,
  column counts, affected counts, transaction states, errors and 41 tables agreed.
  The equivalent mysqlnd variants gave the same discrepancies. **PASS** for #49
  versus the official frontend and for a local #46 plus #49 overlay in both runtimes.
* **FAIL** for strict equality with the frozen #33 baseline. The differences
  were 4,098 and 4,030 information schema answers on Moodle, 87 SHOW answers on
  FacturaScripts and zero answers on Omeka. On all four, the only table with a
  different digest was the translator's information schema columns table.
  Preserve these differences when comparing code from before the column-key fix.
* The expected missing-table probes (`42S02/1146`) are part of the trace.
  Both Moodle installations had five each, Omeka one and FacturaScripts none.
  No answers or errors were removed to obtain agreement.

[Live server references](results/integrated/reference.json) were recorded on disposable
MySQL 8.4.13 and MariaDB 11.8.10. Main, #41, #46 and #49 each passed 559/559 MariaDB
tests and 37/37 joint date tests. The recorder retained 12,997 agreed non-error
answers of 15,268 generated date probes. The extra MySQL-only replay **failed
12/557** in the same six groups in both dispatch modes on every revision.
These involved FROM_UNIXTIME precision, date rounding, HEX of a noninteger,
comparison ties, mixed date/numeric BETWEEN and the error for NULL geometry.
MySQL also rejected JSON_UNQUOTE(12) with error 3064 before recording, leaving
182 query fixtures instead of 183. All 29 write checks agreed. Use
`tests/reference/record.php` only with a fresh disposable server and a separate
copy of the fixtures. It recreates databases.

### After the mysqlnd error handling change

The [refresh](results/integrated/refresh.json) uses the same captures and
disposable databases. Replace both the plugin and its PHP session. Rebuild
the JSPI bridge using [the pinned toolchain](https://github.com/erseco/mysql-shim/blob/a105b334103f286edee524b2c45f7c340082c470/tests/native/mysqlnd-wasm/README.md)
and keep the same official client modules. For #44 apply the cursor patch
to a fresh copy of the library, or [delegate to #46](#share-the-row-reader).
The earlier #42 compiler checkout had identical build scripts. The
[static rebuild](#static-compatibility-and-installed-safari) is separate
from this dynamic comparison.

* **PASS** for the two official clients, 100 reopens, Node and the four
  Playwright browsers. Node and Chromium matched 25,055 statements per
  frontend with 73 expected errors. These checks compare to the engine.
* **PASS** against the corresponding previous build at all 1,000,960
  statement positions (five variants, two runtimes, 100,096 each). Every
  saved table digest also agreed after each request. Against main the 118
  Omeka insert ID discrepancies remain in every official-client variant.
* **FAIL** for the unbuffered writer with nd-fixed alone, code 1235 in
  all four browsers. **PASS** for cursor-fixed and thin-fixed with exactly
  500 pulls at the first batch and 20,001 including EOF. The two updated
  variants also passed the CLI 100,000-row
  check under 32 MiB with the same digest. The delegated session reuses
  the #44 binary.

### Native lifetime checks

The [private FPM worker test](https://github.com/erseco/mysql-shim/blob/d7ff8c281e720ca23b8832a15a1ec027fd0e347c/tests/native/mysqlnd/worker.py)
passed 30 consecutive requests on the same PHP 8.4.29 NTS worker with OPcache
on macOS 26.4 arm64, SQLite 3.55.0. Both clients observed committed rows and
the uncommitted write rolled back on each shutdown. Use a disposable pool.

On Debian 13 arm64 with PHP 8.4.29 CLI, SQLite 3.46.1 and GCC 14.2, build
each plugin separately. In a PHP build with mysqlnd and PDO SQLite built in,
run the following as an unprivileged user. Set `n` to that revision's
`tests/native/mysqlnd`, `module` to its freshly built extension and `dist`
to a fresh PHP distribution. Apply #44's `cursor.patch` only to a separate
copy for the export tests.

```sh
python3 "$n/worker.py" /path/to/matching/php-fpm "$module" "$dist"  # #38
memcheck() {
    USE_ZEND_ALLOC=0 valgrind --leak-check=full --keep-debuginfo=yes \
        --show-leak-kinds=definite --errors-for-leak-kinds=definite --error-exitcode=22 \
        php -n -d zend_extension=opcache -d extension=mysqli -d extension=pdo_mysql \
        -d pcre.jit=0 -d opcache.enable_cli=0 -d mysqli.allow_persistent=0 \
        -d "extension=$module" "$@"
}
memcheck "$n/check.php" "$dist" 0          # #38 and #44
memcheck "$n/check.php" "$export" 0        # #44 only
memcheck "$n/cursor.php" "$export"         # #44 only
```

Valgrind 3.24.0 reported zero errors and zero definite leaks across the
four CLI tests, including 100 reopens per `check.php` invocation. The full
image configuration **failed** with five contexts and 224 bytes definitely
lost even without the bridge. Loading Imagick 3.8.1 alone reproduced them.
The remaining image extensions without Imagick passed the startup control.
No suppressions were used. This leaves other ABIs untested under Memcheck.

### Text queries and data integrity

A raw `DELETE FROM book WHERE ? IS NULL` deleted both test rows on main
through both execution paths. MySQL and MariaDB rejected it with 1064/42000.
[#51](https://github.com/erseco/mysql-shim/pull/51) at
`1a551c66fb8bfe7de2e02094715562bd5325b600` checks the complete MySQL token
stream before dispatch and routes colon and dollar syntax to the translator.
The portable candidate preserved all 100,096 answers and stored tables on
each runtime. It fixed 15 automatic and seven forced-translation state
differences across 40 shared server cases. Both paths preserved the rows
on 22 additional invalid statements. Two status differences and 17
post-error mysqli insert ID differences remain. The extra MySQL-only
failures above are unchanged. Keep this fix separate from the benchmark
baseline. Its new passthrough policy invalidates the experimental native
classifier fingerprint. Recheck the implementation before enabling it on
that policy.

### Integrated portable control

`allportable` combines #46, #49 and #51 in a disposable tree. The DBAL
classes overlap between #46 and #49. The [fixture patch](portable-dbal.patch)
retains #49's result owner and #46's cursor. A successful cursor open releases
the previous client ID and resets it to zero. A failed open leaves it alone.
Three tests cover the interaction. The fixture applies only to the pinned
checkout and is never loaded by the library. Run from this comparison
checkout with the commits available locally.

```sh
set -eu
D=$(mktemp -d)
base=5206cc70f68469a26dfb3e27e752ac932615236f
git worktree add --detach "$D/control" e31190ed127adb0f06ed307a12adb90538012b22
git diff "$base" 1a551c66fb8bfe7de2e02094715562bd5325b600 -- src tests > "$D/markers.patch"
git diff "$base" d80972bb07101a2a69d89fbd6f98ddef56c9d2b7 -- tests > "$D/ids.patch"
git -C "$D/control" apply --index --whitespace=error-all "$D/markers.patch" "$D/ids.patch"
git -C "$D/control" apply --index --whitespace=error-all "$PWD/tests/native/apps/portable-dbal.patch"
test "$(git -C "$D/control" write-tree)" = d31307a830a9d8b9f42a13e9b3907097ccd9e634
sh "$D/control/bin/build-dist.sh" "$D/dist"
```

Identify the control by its Git tree, since each disposable commit has its
own history. Run Composer and PHPUnit in `$D/control`. Use `$D/dist` for the
same capture and replay steps as above. The distribution reproduced byte
for byte. The full overlay passed 2,772 tests and 11,380 assertions on PHP
8.4.29. With PCOV 1.0.12 and Infection 0.31.9, the changed lines passed
both 90% gates. Of 233 mutants, 219 were killed by tests, 12 escaped and
two errored. Mutation coverage was 100% and the reported covered MSI was
94%. Run the [CI mutation command](../../../.github/workflows/ci.yml) with
`--git-diff-base="$base"` in an isolated checkout of that tree, using two
workers for the local run. The 100,096 answers on each of CLI and Node matched nd-fixed,
including all Omeka IDs. All saved tables agreed after every request.
The local CLI EasyAdmin restore also passed with 411 rows in 28 data tables,
a new login and an item with linked HTML media.

## Browser checks

Use the [application qualification commands](VARIANTS.md#application-qualification)
with the revisions above. Build a fresh stage per arm. Use the existing host's
`CI=1` setting for a full Moodle installer. Keep it separate from the default
snapshot boot. Supply a clean, distinct output directory on each invocation.

```sh
# APP points to tests/native/apps, HOST to the pinned built application.
# D is a fresh directory, DIST a standalone installation of the pinned main.
label=main
rev=5206cc70f68469a26dfb3e27e752ac932615236f
BRIDGE_DIST="$DIST" node "$APP/prepare.mjs" "$name" "$HOST" "$D/php"
node "$APP/qualify.mjs" "$D/php" "$D/main" "$label" "$rev" "$release"
node "$APP/run.mjs" "$D/main" chromium suite > "$D/main-suite.json"
node "$APP/qualification.mjs" "$D/main-suite.json"

# Optional inputs from the pinned #42 build.
node "$APP/driver.mjs" "$D/php" "$D/driver" mysqlnd "$MYSQLND_MODULES" "$MYSQLND_SESSION"
node "$APP/qualify.mjs" "$D/driver" "$D/mysqlnd" mysqlnd "$rev" "$release"
for arm in main mysqlnd; do
    for browser in chromium firefox webkit chrome; do
        node "$APP/run.mjs" "$D/$arm" "$browser" workflow > "$D/$arm-$browser.json"
    done
done
```

[48 workflow checks](results/integrated/workflows.json) passed on Chromium
161.0.8219.4, Firefox 162.0.1, WebKit 27.2 and installed Chrome 159.0.8154.113.
Each of the four releases ran the portable control, the stock JSPI interpreter
with dynamic mysqlnd and the custom dual-client Asyncify build. The workflow
checks exercise grade totals, sorting, accent-insensitive search and persistence
in Moodle, multilingual items in Omeka and invoice lines, taxes and journal
entries in FacturaScripts. These are separate from the larger suites. A successful
workflow alone says nothing about every route, every plugin or every browser API.

### Full suites and failures

The [suite ledger](results/integrated/suites.csv) records functional checks.
Run `node "$APP/run.mjs" "$STAGE" "$browser" suite` for the whole suite.
Use [the optional probes](VARIANTS.md#optional-functional-probes) for plugins,
exports and the separate credit check. Pass each saved report to
`qualification.mjs` to remove private fields. The ledger shows the ordinal,
reported line and state for each failed test. Blank counters mean that the
test supplied no request sample. They do not mean zero calls.

For each suite sample require the same loaded backend before and after reload.
Check live statement counters and all four page requests. The two official
frontends must expose the expected mysqlnd plugin and reach its session.
Functional checks on Firefox and WebKit verify the guest independently from
resource sizes. Firefox reported zero-byte entries for some modules. The
timing validator still rejects missing payload sizes in *every* browser.

| Suite with the pinned host | Chromium | Firefox | WebKit | Chrome |
| --- | ---: | ---: | ---: | ---: |
| Moodle 4.5 | 32/32 | 32/32 | 32/32 | 32/32 |
| Moodle 5.3 | 32/32 | 32/32 | 32/32 | 32/32 |
| Omeka S | 20/20 | 20/20 | 20/20 | 20/20 |
| FacturaScripts | 28/28 | **FAIL 20/28** | 28/28 | 28/28 |

These are sums over main, nd-fixed, portable-guard and allportable. In total
440 of 448 checks passed. Each arm passed 110 of 112 checks. For Moodle
use the `loader-ready` and `integrated` groups plus the two earlier Chromium
checks of portable-guard. Use `uninterrupted` for its 5.3 run after a host
sleep interrupted the first attempt. The other applications use `initial`,
`refresh`, `portable` and `integrated`. The table excludes the diagnostic
host changes below. The ledger also keeps the original runs and other variants.

The `universal` group runs both official clients together in the updated
JSPI and Asyncify builds. All 32 separate business workflows passed.
The first whole suites passed 110/112 on JSPI and 109/112 on Asyncify.
Both hit the two FacturaScripts failures described below. An older copy of
the Moodle fixture still reloaded while requests were pending. The 5.3
Asyncify Firefox run recorded 20 console errors in that test. The complete
5.3 Firefox suite passed with the dashboard readiness check. Keep these
outcomes separate from the single-client comparison above.

* **Moodle.** Reloading while dashboard AJAX was pending produced 24 or 28
  console errors in Firefox on 5.3. The updated fixture waits for the dashboard
  and its pending JS before storing and starting the reload clock. A separate
  4.5 gradebook navigation failure did not recur. Its assertions are unchanged.
  The ordinary suite boots a snapshot. Full schema installation is separate.
  Three of four initial installs hit the host's 120-second local deadline.
  All seven installs run with the host's existing 240-second CI setting passed,
  including both versions with main, nd-fixed and allportable. The 4.5 plugin restore
  leaves a stale JSON hook registry on both driver families. See
  `expire-hooks` for the private cache control.
* **Omeka S.** The three plugin checks passed on all four browsers with main,
  nd-fixed and allportable. Keep them separate from backup and restore. They
  exercise Mapping, EasyAdmin, templates, vocabularies, a media upload,
  public pages and the two ATE blueprints.
* **FacturaScripts.** MultiCompany passed on all four browsers with main,
  nd-fixed and allportable. The Firefox suites failed the manufacturer and
  credit note assertions. On the observed POSTs Firefox rendered an empty
  200 response with a zero-delay Refresh header and never requested the target.
  One separate run also failed at the earlier About assertion. A small isolated
  Refresh example worked in the same browser. The precise browser cause remains open.

In a disposable copy of each qualified FacturaScripts fixture, the
[diagnostic service worker patch](firefox-save.patch) converts just the two
empty same-controller save responses to a 303. It does not repeat the POST.
This changed the bundle SHA-256 from
`31fa79736ddac05f42128c29f090242c17edb833522bc95ffe6f5390ba473211` to
`65beba1bc51d795e20c427462ed113051eb66dc0b6c31494a780cf5f1e1d15f3`.
The PHP worker, tests and database configuration stayed byte-identical.
All 28 suite tests and two separate credit checks passed in group
`redirect-303`. Exclude this control from comparisons of the stock host.

```sh
# APP is absolute. Run from a fresh private copy of a qualified host.
patch -p1 --fuzz=0 -i "$APP/firefox-save.patch"
./node_modules/.bin/esbuild sw.js --bundle --outfile=sw.bundle.js \
    --format=iife --platform=browser --target=es2022 --sourcemap
node "$APP/run.mjs" "$PWD" firefox suite
```

### Static compatibility and installed Safari

Use [the static procedure](VARIANTS.md#separate-static-asyncify-check) with
`BRIDGE=plugin`, `RUNTIME=both`, `MODE=asyncify` on a qualified `mysqlnd-both`
copy of main. Skip the accelerator when staging this comparison.

On a Mac with SafariDriver already permitted, Node 26 and the system ZIP tool,
place each main stage and its static output in `main` and `async` below
`moodle/4.5`, `moodle/5.3`, `omeka-s/4.3.0` and `facturascripts/2026.85`.
Keep the staged ICU files. Pass the absolute root containing these directories.

```sh
node "$APP/safari.mjs" "$STAGES" > "$D/safari.json"
```

The [first Safari 26.4 run](results/integrated/safari.json) and the [repeat
with the corrected plugin](results/integrated/universal.json) each passed
eight separate smoke tests.
Each verified an authenticated landing, a dashboard, five database probes, a
write, a journal flush and persistence after reload. The committed values were
a completed quiz with grade 10, question version and attachment, a multilingual
Omeka label or twelve FacturaScripts barcodes. The test uses a new local origin
and automation window per case, serves the add-on ZIP locally and checks the
worker and WASM digests. Only Moodle and Omeka request ICU. Safari selected
Asyncify. Dynamic external extensions on the stock Safari runtime were **BLOCKED**.
The custom build demonstrated compatibility. The Safari smoke has narrower
coverage than the Playwright suites.

The static build uses the same #38 session as the dual JSPI build. As a
negative control we kept that session fixed and ran the updated
[check.php](https://github.com/erseco/mysql-shim/blob/d7ff8c281e720ca23b8832a15a1ec027fd0e347c/tests/native/mysqlnd/check.php)
on the earlier binary. Chromium failed twice because a failed statement lost
the connection's insert ID. After rebuilding, Chromium, Firefox, WebKit and
Chrome each passed two requests including 100 reopens per request. This
contract check is separate from application installation and login.

To stage both clients from the same input, set `BASE` to the clean portable
stage for one host, `MODULES` to the #42 dynamic module directory for PHP 8.3,
`SESSION` to that revision's Session.php and `STATIC` to its freshly built
`static-both-plugin-asyncify` directory. Take the versions from the software
table. Put the matching main stage next to the two outputs.

```sh
node "$APP/driver.mjs" "$BASE" "$D/both" mysqlnd-both "$MODULES" "$SESSION"
node "$APP/qualify.mjs" "$D/both" "$D/dual" dual-fixed "$revision" "$release"
node "$APP/static.mjs" "$D/dual" "$D/async" "$STATIC"
for backend in dual async; do
    for browser in chromium firefox webkit chrome; do
        node "$APP/run.mjs" "$D/$backend" "$browser" suite > "$D/$backend-$browser.json"
    done
done
```

## Verify the EasyAdmin writer

Prepare Omeka stages as above. Use `buffer` for the `main` stage of [the table](#software), `stream` for
a cursor candidate and the same stream check for the unsupported #42 control.
Use the [pinned add-on fixtures](inputs.json) and a fresh destination.

```sh
node "$APP/inputs.mjs" "$D/inputs"
node "$APP/extras.mjs" "$D/main" "$D/backup" "$D/inputs" buffer
node "$APP/run.mjs" "$D/backup" chromium export > "$D/backup.json"
node "$APP/qualification.mjs" "$D/backup.json"
```

The [writer results](results/integrated/writer.json) hold across all four
Playwright browser targets. The authenticated EasyAdmin 3.4.55 PHP writer
exported an item and a temporary table of 20,000 rows with a multilingual
1,024-byte field and a NULL. The callback validates every identifier, value
and separator as the writer issues 40 batches of 500 rows. It discards the
chunks inside PHP. A PDO statement subclass observes the existing query.

| Arm | Status | Single-row PDO calls at first batch | Total calls including EOF |
| --- | --- | ---: | ---: |
| main, buffered | PASS | 0 | 0 |
| Portable #46 | PASS | 500 | 20,001 |
| Official PDO over #42 alone | FAIL, MySQL error 1235 | — | — |
| #44 plugin and cursor patch | PASS | 500 | 20,001 |
| #44 plugin delegating to #46 | PASS | 500 | 20,001 |

Zero pulls means that the buffered implementation used a bulk fetch. Only
the portable build retains the host's numeric substitution for the unavailable
PDO MySQL constant. The official clients use the original constant. Nothing in
this check stores the final exported SQL in JavaScript. A file sink, SQLite
temporary tables, sorting, the largest row and a retained writer batch all have
their own storage costs.

In the [fixed-limit controls](results/integrated/fixed-limit.json),
the real PHP writer produced identical ordered value hashes, byte counts
and largest chunks on CLI and Node with `memory_limit=32M` on both.
At 100,000 rows the sink received 103,598,832 SQL bytes in chunks up to
518,001 bytes. The two-table gzip round trip also agreed. Reproduce the
[#46 steps](https://github.com/erseco/mysql-shim/blob/7819d2bd75667bd28c3463c11937e1faacfdeffd/docs/experiments/portable-cursors.md#easyadmin)
with `VERIFY=1 VERIFY_LIMIT=32M` for Node and `-d memory_limit=32M` for PHP.

Separately, the [#46 CLI fixture](https://github.com/erseco/mysql-shim/tree/e31190ed127adb0f06ed307a12adb90538012b22/tests/stream)
installed stock Omeka S, ran the default backup job, restored 106 statements in a
fresh database, reopened it and logged in. The comparison covered 411 typed rows,
48 foreign-key columns, items and media metadata in the 28 of 31 tables selected
by EasyAdmin. The module excludes three tables in this installation.

### Restore the portable browser database

Repeat the [recovery check](results/integrated/recovery.jsonl) using a qualified
Omeka S 4.3.0 `portable-guard` stage, the pinned add-ons above and new output
directories. The runner starts one local server and one browser at a time.
Omit `chrome` if Google Chrome is unavailable.

```sh
node "$APP/extras.mjs" "$D/portable-guard" "$D/export" "$D/inputs" stream
node "$APP/restore.mjs" "$D/export" "$D/recovery" chromium webkit firefox chrome > "$D/recovery.jsonl"
```

The test checks the installed PHP files in every probe and matches the
requested WASM binary to the locked runtime. It serves the package's original
ICU bytes locally and supplies empty add-on catalogs. The Playground keeps its
usual substitution for the PDO MySQL constant. Only use this fixture with
synthetic data. It accepts no dump or destination from the browser.

On all four JSPI targets, the real EasyAdmin job wrote a gzip archive and the
test imported its 111 SQL statements into a fresh SQLite file in the same guest.
The single item took two PDO fetches including EOF. The probe module adds one
table. All 32 table names and 49 foreign-key columns matched. Typed row digests
matched across 416 rows in 29 tables. EasyAdmin omits data for jobs, sessions
and full-text indexing. It would also omit log rows if that table existed.

The fixture selected the restored file in the guest config, cleared the active login
and logged in through the UI. It checked the multilingual item, HTML media and
their link. After journal flush and browser reload the Playground selected its
usual database again. The test explicitly selected the persisted copy and
repeated the login and checks without another import. The source database was
never a restore target. This checks a small database backup. The test importer
reads the whole archive. File recovery, a user-facing restore wizard, routines,
triggers and views remain **NOT TESTED**.

[Installed Safari 26.4](results/integrated/safari-recovery.json) passed the same
database recovery check on **stock Asyncify**. It loaded the same PHP probe as
the JSPI runs and also verified the Safari smoke fixture's label update. The
[original eight smoke checks](https://github.com/erseco/mysql-shim/blob/6eb54c3bf5f2ca8a604f3113aaaea1187a2fae72/tests/native/apps/safari.mjs)
predate this opt-in case. To reproduce it separately, use a fresh path under
the absolute staging root on a Mac with SafariDriver already permitted.

```sh
case_id=omeka-s/4.3.0/portable-guard-export
node "$APP/extras.mjs" "$D/portable-guard" "$STAGES/$case_id" "$D/inputs" stream
node "$APP/safari.mjs" "$STAGES" "$case_id" > "$D/safari-recovery.json"
```

The [integrated portable control](#integrated-portable-control) passed the same
checks in [all four JSPI browsers](results/integrated/recovery-combined.jsonl)
and [Safari](results/integrated/safari-recovery-combined.json). The restored
row counts, digests, relationships and login checks held after adding #49 and
#51. To repeat, qualify the combined distribution with label `allportable`
and its Git tree ID as the revision. Use it in place of `portable-guard`
in both recipes, including the directory name in `case_id`. The two runners
check the label, revision and installed file digest as a unit. Both rejected
an older integration tree at staging even though the installed PHP bytes
matched. The [first standalone proof](https://github.com/erseco/mysql-shim/tree/fbbcee2dfd3f50e731718be1fec10911c4a83b6a/tests/native/apps)
predates the shared reader check. All 16 JSPI recoveries and both portable
Safari recoveries passed again with the shared probe.

Both Safari cases also ran the same 20,000-row EasyAdmin writer on the
reopened copy. Both produced 40 batches, 500 pulls before the first batch
and 20,001 pulls in total. The large table is temporary and created after
the second login. Only the small backup is restored.

### Share the row reader

The [fixed-limit regression](https://github.com/erseco/mysql-shim/blob/7819d2bd75667bd28c3463c11937e1faacfdeffd/docs/experiments/portable-cursors.md#the-same-limit-in-stock-php-wasm)
also passed in stock Node PHP 8.3.37 with SQLite 3.51.0. Two consecutive
exports per mode returned the CLI digest for 100,000 rows of 1 KiB each
with PHP configured at 32 MiB. This includes PDO SQLite, #46 direct and
translated, a generator, a 64-row consumer, #44 and the delegated session.
Both mysqlnd variants reported 100,001 pulls on each pass. Main failed
on its first buffered read with PHP exit 137 in Result.php. SQLite held the
fixture in memory outside the guest PHP allocation limit.

Apply [the lab-only adapter](delegate-cursor.patch) in a disposable copy
of #44. This leaves its C code unchanged. Supply #46 as the complete PHP
distribution without #44's Engine patch. The changed preflight explicitly
requires the portable Cursor and rejects the old deferRows flag. All behavioral
assertions remain in place.

```sh
git -C "$P44" apply "$APP/delegate-cursor.patch"
plugin="$P44/tests/native/mysqlnd"
sh "$plugin/build.sh" "$D/native"
for cache in 0 1; do
    for test in cursor check; do
        php -d mysqli.allow_persistent=0 -d "opcache.enable_cli=$cache" \
            -d "extension=$D/native/modules/mysqlnd_bridge.so" "$plugin/$test.php" "$DIST46"
    done
done
```

To repeat in the browser, qualify a portable #46 stage with #44's local JSPI
modules and this adapted `Session.php` through `driver.mjs`, then use the
same `extras.mjs` check with `stream`. The plugin still owns the mysqlnd
result, busy state and reference to the cursor. Only a requested stored result
drains the iterator into an array. This removes the experimental PHP flag
and shares the underlying statement reader. The plugin still supports only
the existing simple table export shape, and prepared driver queries still buffer.

The [shared recovery test](results/integrated/recovery-mysqlnd.jsonl) also
passed all eight JSPI cases with the original PDO MySQL frontend. Run the
same `extras.mjs` and `restore.mjs` commands on `cursor-fixed` and `thin-fixed`.
The guest checks the exact embedded session (including the call counter)
and uses the unmodified EasyAdmin constant. Each job needed 430 native pulls
and the same two item fetches. The server had to deliver all three driver
modules. The test checks the live SQLite path and a one-query increase in
the expected engine's counters on each connection. Only the new connection
uses the restored path. A test preload selects that path for the two logins.
All eight imports passed the same contents and relationship checks as the
portable fixture. Digests compare source to copy within each case. This
exercise does not address unbuffered prepared PDO statements or imply that
the native cursor can run on stock Safari.

## Cost of the alternatives

[Binary fingerprints and API checks](results/integrated/modules.json) use
`@php-wasm/compile-extension` 3.1.72, Emscripten 4.0.19, -O2 and the
upstream wasm-opt -Oz step. The earlier `source.p33` in that build record
identifies a compiler input check on `b853f94`. The real application and SQL
workload controls used the merge `73d2a2a` listed above. Do not mix the two.
The stock JSPI web interpreter requires the listed official clients in
addition to the bridge. Node already provides both clients.

| Optional layer | Extra PHP | Maintained C and headers | JS test tools | Browser modules | gzip bytes | Extra CI jobs and observed job-seconds |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| #35 and #36 hybrid | 95 enabler | 724 | 720 | 1 | 6,638 | [6 / 402](https://github.com/erseco/mysql-shim/actions/runs/52162061967) and [1 / 435](https://github.com/erseco/mysql-shim/actions/runs/52179470610) |
| #43 compact with #36 toolchain | 166 build | 875 | 1,084 | 1 | 11,212 | [6 / 460](https://github.com/erseco/mysql-shim/actions/runs/52172163929) plus compiler |
| #38 and #42, one official client | 122 | 532 | 686 | 3 | 90,398 mysqli or 68,243 PDO | [7 / 283](https://github.com/erseco/mysql-shim/actions/runs/52288644987) and [1 / 696](https://github.com/erseco/mysql-shim/actions/runs/52288966682) |
| Same bridge, both clients | 122 | 532 | 686 | 4 | 97,547 | Same matrix |
| #44 with #42 compiler, both clients | 155 plus 7 in patch | 649 | 686 | 4 | 98,421 | [7 / 283](https://github.com/erseco/mysql-shim/actions/runs/52288969621) plus compiler |
| #46 | 233 net | 0 | 0 | 0 | 2,301 PHP delta | No extra job |

The mysqlnd rows use the [updated modules and sessions](results/integrated/refresh.json).
Only the dual-client harness and built-in Node clients ran the full API matrix.
The one-client sizes sum the required files. Their application runs are below.
Counts are physical lines including comments on the pinned sources. Main has
8,957 PHP lines across `src` and the autoloader. The native counts exclude generated
weight tables and third-party code. The mysqlnd figures include 32 lines of C
glue and reuse 434 lines of JS from #36. Changes to production JavaScript and
actual application lines deleted are zero. Rows share code and cannot be summed.
CI work is the sum of successful jobs including setup and cache effects, not wall
time or an estimate for every future run. The accelerator's version checks and
the plugin's private metadata and result objects require ABI checks on upgrade.

### What the original drivers bypass

The [driver checks](driver.mjs) inspect the live application connection,
reject the old adapter in the include list and require calls into the selected
session. The two Moodle versions use the same host changes.

| Host | Bypassed at runtime | Remaining database setup | Host JS diff |
| --- | --- | --- | ---: |
| Moodle | `mysqli_sqlite_moodle_database.php` (194 lines) | Native driver selection, guest file and server options. The snapshot builder still needs the adapter. | 2 files, +23/−4 |
| Omeka S | DBAL `driverClass` override and the installer exception for `pdo_mysql` | MySQL INI, guest mapping and the same WAL setting. Keep the independent fileinfo handling. | 3 files, +11/−15 |
| FacturaScripts | `php/mysqli.php` (202 lines) | Config for the sentinel host and the local database, session setup and disabled persistent connections | 3 files, +12/−4 |

Use `git diff --no-index --numstat main/src nd-fixed/src` in each pair of
qualified deployments. Exit 1 indicates differences. This counts host source
including the test counters. The generated loader embeds the PHP session in
one line. Count the session separately. The portable library also contains
316 lines under `src/Mysqli` and 556 under `src/Doctrine/Dbal2` on main.
All remain necessary while supporting the fallback. Filesystem, networking,
recovery and blueprint support stay with the host in either configuration.

Gzip figures use level 9 on separate binaries and manifests, with the session
file for mysqlnd. The PHP deltas are separate per-file estimates. For a real
stage, use `sizes.mjs` as in [the paired protocol](VARIANTS.md). It counts the
worker including embedded session code and the compressed application bundle.
The initial static dual-client Asyncify WASM and JS totaled 7,168,496 gzip
bytes. The corrected build adds two bytes. Compare the [whole staged
resources](#both-official-clients) because the generated glue also changes.

### Transfer size of the staged resources

[Forty Chromium suites](results/integrated/sizes.json) supplied the resource
identities for ten builds of each release. The table uses the [updated
mysqlnd and integrated suites](results/integrated/refresh.json) for the last three columns.
The main resource totals matched between the two runs. The table counts the original
Zstandard app archive plus the worker, requested WASM, side modules and
manifests, each separately compressed at gzip level 9. Deltas are in bytes
relative to the first numeric column. These figures exclude the page shell,
ICU data, caches and network overhead. They are not download times. A small PHP
change can move the app archive in either direction under Zstandard.

| Application | Main | #46 | allportable | nd-fixed | cursor-fixed |
| --- | ---: | ---: | ---: | ---: | ---: |
| Moodle 4.5 | 46,559,040 | −609 | +843 | +90,990 | +92,841 |
| Moodle 5.3 | 66,628,372 | +541 | +1,457 | +90,990 | +91,280 |
| Omeka S | 19,303,414 | +1,159 | +2,688 | +68,299 | +69,189 |
| FacturaScripts | 12,815,502 | +1,025 | +856 | +90,608 | +84,258 |

For a qualified stage, the same size check can run before collecting timings.
Pass the original JSON from `run.mjs`, not the redacted summary. The size
tool verifies the worker and optional module bytes against the stage manifest.

```sh
node "$APP/run.mjs" "$STAGE" chromium suite > "$D/suite.json"
jq -ce 'select(.status=="PASS" and .scope=="suite" and .browser=="chromium")
  | {sources:[del(.browser,.scope,.status,.tests)]},
    (. as $s | .tests[].sample.fetches | select(. != null)
     | select(any(.[]; .type=="core" and .bytes==$s.bundle_bytes))
     | {label:$s.label,status:$s.status,activity:{payloads:map(select(.type!="core").bytes)|unique}})' \
  "$D/suite.json" > "$D/size-input.jsonl"
node "$APP/sizes.mjs" "$STAGE" "$D/size-input.jsonl"
```

#### Both official clients

The [universal build](results/integrated/universal.json) adds the following
bytes to the corresponding stock runtime in **the same browser**. Chromium
used dynamic JSPI and Safari used static Asyncify. Both columns include the
change in the staged worker (including the PHP session) and all required
driver files. The Safari base includes common ICU data for Moodle and Omeka.
Adding the same data to Chromium would leave its deltas unchanged.

| Application | Chromium delta | Safari base | Safari delta |
| --- | ---: | ---: | ---: |
| Moodle 4.5 | +98,397 | 59,092,385 | +147,393 |
| Moodle 5.3 | +98,397 | 79,161,717 | +147,393 |
| Omeka S | +97,904 | 31,836,759 | +146,900 |
| FacturaScripts | +98,079 | 12,863,562 | +147,092 |

The custom Asyncify JS and WASM alone total 18,817,104 bytes, 7,168,498
gzip or 6,108,688 Brotli quality 6. The gzip difference against the stock
Asyncify pair is 84,244 bytes. The table includes the staged loader cost.
Use the worker before substituting the loopback ICU URL. Count ICU once
where requested (30,782,896 bytes, 12,092,641 gzip, 9,643,685 Brotli).
Safari requested a different Intl module from Chromium even with the same
custom PHP. Compare the requested binary sizes recorded by each browser.

For Safari set `id` to a case such as `omeka-s/4.3.0/async`. Run the following
for both stages and add ICU separately to the totals for the two affected
applications.

```sh
stage="$STAGES/$id"
jq -c --slurpfile meta "$stage/bridge.json" --arg id "$id" '
  {sources:$meta}, (.cases[] | select(.id==$id and .status=="PASS"
    and .installed_sha256==$meta[0].installed_sha256
    and .stage_worker_sha256==$meta[0].worker_sha256)
    | {label:$meta[0].label,status,activity:{payloads}})' "$D/safari.json" > "$D/sizes.jsonl"
node "$APP/sizes.mjs" "$stage" "$D/sizes.jsonl"
```

### Controlled timing

See the [controlled follow-up](CONTROLLED.md), its [samples](results/integrated/timing.jsonl)
and the [paired protocol](VARIANTS.md). All 32 rounds include the merged
fixes and a separate #41 control. The first ten are a subset.

### Interpretation

The matched workflows do not establish an overall mysqlnd advantage.
The original pilot remains historical.
A portable cursor bounds the PHP row buffer on these queries. It cannot
establish a fixed process memory ceiling or a speedup for normal page requests.
