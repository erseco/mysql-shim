# Portable PHP and the official MySQL clients after integration

Use only disposable installations with synthetic accounts. The [decision](../../../docs/adr/0003-keep-the-portable-engine.md) concerns what to ship.
The [original findings](RESULTS.md) and [historical matrix](VARIANTS.md) used different inputs.
Keep those samples separate.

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
| portable-guard | #46 on main | `e31190ed127adb0f06ed307a12adb90538012b22` |
| dbal-id | #49 on main, Omeka only | `d80972bb07101a2a69d89fbd6f98ddef56c9d2b7` |

The staged expression overlay is `de9cf49628d90cc8becedead74855171f4bc58aa`'s change to
`Expressions.php` on main. Its source matches the updated #41. The portable cursor
stages used `4b99873d077ac43246cf7aedcfeed07687918b3b`. Its `src` tree
`a3257397446af48e7a959bf220219660217f26b1` is unchanged at the reported #46 head.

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

[Safari 26.4](results/integrated/safari.json) passed eight separate smoke tests.
Each verified an authenticated landing, a dashboard, five database probes, a
write, a journal flush and persistence after reload. The committed values were
a completed quiz with grade 10, question version and attachment, a multilingual
Omeka label or twelve FacturaScripts barcodes. The test uses a new local origin
and automation window per case, serves the add-on ZIP locally and checks the
worker and WASM digests. Only Moodle and Omeka request ICU. Safari selected
Asyncify. Dynamic external extensions on the stock Safari runtime were **BLOCKED**.
The custom build demonstrated compatibility. The Safari smoke has narrower
coverage than the Playwright suites.

## Verify the EasyAdmin writer

Prepare Omeka stages as above. Use `buffer` for current main, `stream` for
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

The test checks the installed #46 PHP files in every probe and matches the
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

### Share the row reader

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
| #38 and #42, one official client | 118 | 532 | 686 | 3 | 90,308 mysqli or 68,153 PDO | [7 / 279](https://github.com/erseco/mysql-shim/actions/runs/52162585401) and [1 / 599](https://github.com/erseco/mysql-shim/actions/runs/52169874185) |
| Same bridge, both clients | 118 | 532 | 686 | 4 | 97,457 | Same matrix |
| #44 with #42 compiler, both clients | 151 plus 7 in patch | 649 | 686 | 4 | 98,333 | [7 / 300](https://github.com/erseco/mysql-shim/actions/runs/52177314401) plus compiler |
| #46 | 233 net | 0 | 0 | 0 | 2,301 PHP delta | No extra job |

Counts are physical lines including comments on the pinned sources. Main has
8,957 PHP lines across `src` and the autoloader. The native counts exclude generated
weight tables and third-party code. The mysqlnd figures include 32 lines of C
glue and reuse 434 lines of JS from #36. Changes to production JavaScript and
actual application lines deleted are zero. Rows share code and cannot be summed.
CI work is the sum of successful jobs including setup and cache effects, not wall
time or an estimate for every future run. The accelerator's version checks and
the plugin's private metadata and result objects require ABI checks on upgrade.

Gzip figures use level 9 on separate binaries and manifests, with the session
file for mysqlnd. The PHP deltas are separate per-file estimates. For a real
stage, use `sizes.mjs` as in [the paired protocol](VARIANTS.md). It counts the
worker including embedded session code and the compressed application bundle.
The static dual-client Asyncify WASM and JS total 7,168,496 gzip bytes versus
7,084,254 for stock Asyncify, a difference of 84,242 bytes before worker
integration. Do not attribute the entire difference to the plugin since
the generated glue also changes.

### Transfer size of the staged resources

[Forty Chromium suites](results/integrated/sizes.json) supplied the resource
identities for ten builds of each release. The table counts the original
Zstandard app archive plus the worker, requested WASM, side modules and
manifests, each separately compressed at gzip level 9. Deltas are in bytes
relative to the first numeric column. These figures exclude the page shell,
ICU data, caches and network overhead. They are not download times. A small PHP
change can move the app archive in either direction under Zstandard.

| Application | Main | #46 | mysqlnd | #44 |
| --- | ---: | ---: | ---: | ---: |
| Moodle 4.5 | 46,559,040 | −609 | +90,886 | +92,741 |
| Moodle 5.3 | 66,628,372 | +541 | +90,886 | +91,180 |
| Omeka S | 19,303,414 | +1,159 | +68,209 | +69,103 |
| FacturaScripts | 12,815,502 | +1,025 | +90,521 | +84,171 |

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

### Interpretation

The protocol still needs an independent, uninterrupted paired timing run
before drawing conclusions about speed on this baseline. The original pilot
is historical. Its small timing differences do not justify adding a dependency.
A portable cursor bounds the PHP row buffer on these queries. It cannot
establish a fixed process memory ceiling or a speedup for normal page requests.
