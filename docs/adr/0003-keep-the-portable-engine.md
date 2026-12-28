# 3. Keep the portable engine and stream exports on the original connection

Date: 2026-12-28. Status: proposed. This record changes no shipping default.

## Decision

Keep the PHP engine, both application adapters and the pinned translator.
Prefer an opt-in forward-only PHP cursor for large exports. Keep mysqlnd
as an isolated compatibility experiment. Ship neither an accelerator nor
a custom PHP-WASM runtime on the present evidence.

## Why

* **Correctness first.** [The integrated comparison](../../tests/native/apps/COMPARISON.md)
  covers 100,096 statements from 186 synthetic browser requests. Both Moodle
  versions and FacturaScripts agree with official mysqli on the plugin.
  Omeka exposed 118 statement insert-ID disagreements despite identical
  persisted rows. [#49](https://github.com/erseco/mysql-shim/pull/49) fixed
  the portable adapter for those cases. Retrieve the client ID immediately
  after INSERT. SQL `LAST_INSERT_ID()` is separate session state.
* **Avoid a copy.** On a file-backed 100,000-row fixture with 1 KiB of text
  per row, the direct and translated PHP cursors, PDO SQLite and #44 returned
  identical ordered digests. All used `memory_limit=32M`. With the same
  setting the buffered control failed in `fetchAll()` and PHP reported a
  64 MiB hard limit. [Stock PHP-WASM](../../tests/native/apps/COMPARISON.md#share-the-row-reader)
  reproduced the pass and failure with an in-memory SQLite fixture. In the
  [EasyAdmin writer](../../tests/native/apps/results/integrated/writer.json),
  PHP and #44 both consumed 500 rows before the first batch and 20,001 fetches
  including EOF. The portable solution needs no extension and keeps the original
  transaction. A [small EasyAdmin backup and restore](../../tests/native/apps/COMPARISON.md#restore-the-portable-browser-database)
  also passed in four JSPI browsers and Safari 26.4 with stock Asyncify. It
  restored 416 rows and verified the item and media after login and reload.
  Safari also exported 20,000 rows from the reopened copy.
  The test importer holds a whole small archive. This evidence does not bound
  SQLite sort memory, WASM memory or output storage. Keep normal buffered
  semantics for counts, seeks and mysqli.
* **Official clients buy compatibility.** The [browser checks](../../tests/native/apps/results/integrated/workflows.json)
  used the original drivers on selected workflows. They [bypassed two host
  adapters](../../tests/native/apps/COMPARISON.md#what-the-original-drivers-bypass)
  totaling 396 lines and Omeka's DBAL selection. No application file
  was removed. PHP fallback and Moodle snapshot generation still need adapters.
  #42 alone rejected EasyAdmin's unbuffered query with error 1235. A session
  using the PHP cursor worked with #44's existing binary. Both variants
  passed [eight JSPI recovery cases](../../tests/native/apps/results/integrated/recovery-mysqlnd.jsonl).
  Maintaining a second PHP statement reader inside #44 is unnecessary.
  All four [browser suite variants](../../tests/native/apps/COMPARISON.md#full-suites-and-failures)
  passed 110 of 112 checks each. All hit the same two Firefox navigation
  failures in FacturaScripts. A separate service worker control passed.
* **Distribution matters.** Stock JSPI can load the official client modules.
  The [updated dual-client set](../../tests/native/apps/results/integrated/refresh.json),
  manifests and session add 97,547 gzip bytes before
  worker packaging. [The staged application comparison](../../tests/native/apps/COMPARISON.md#both-official-clients)
  adds 97,904–98,397 bytes in Chromium. Safari 26.4 used Asyncify and
  passed smoke tests with stock portable PHP and a custom static build.
  That build adds 146,900–147,393 gzip bytes and requires rebuilding PHP and its private mysqlnd
  interfaces with every relevant ABI change.

## Alternatives and consequences

| Option | Disposition |
| --- | --- |
| Portable PHP | Default. Main has the three corrections: #51 ([1b56872](https://github.com/erseco/mysql-shim/commit/1b5687288bbd33c0c3a49f6467a002c6f42cc587)) keeps raw markers from deleting rows, #49 ([9e9e8b2](https://github.com/erseco/mysql-shim/commit/9e9e8b2eb21dbd1fb4ca0107e0b7ffa6b2bae181)) gives the insert ID of the statement, and #46 ([ebfee6a](https://github.com/erseco/mysql-shim/commit/ebfee6ae1e1080ed52f8785ff38ae07dd3502552)) adds the opt-in cursor. Retain the profiling tools. Require distinct evidence of time saved for #41. |
| PHP plus an accelerator | #35, #36 and #43 are closed. Keep measurements and tests. The extra C, variant builds and Unicode version coupling lack a demonstrated repeatable workflow gain on this baseline. |
| PHP plus mysqlnd | Keep #38 and #42 open for compatibility. #44 is closed: the portable cursor does its work. Restrict to disposable processes. The plugin replaces nine connection and seven statement methods process-wide. |
| Both native components | More binaries and two sets of lifecycle constraints. No established advantage over the smaller candidates. |
| Different native and browser defaults | Decline. Supporting both portable adapters and private native entry points would remain necessary. |
| Direct replacements | Leave #37 and #39 retired. The official clients already run in the lab. Duplicating the public APIs adds maintenance and leaves type and parameter gaps. |

Do not equate correctness probes, SQL replays, full application times and
microbenchmarks. Revisit this decision if a controlled paired comparison shows
a durable application gain or an official-client deployment can remove enough
maintained adapters to justify the extra binaries and process isolation.
A small slowdown could be acceptable for that compatibility benefit.

## What the evidence covers

| Question | Evidence | What it does not say |
| --- | --- | --- |
| Do the clients behave the same? | [Browser workflows and suites](../../tests/native/apps/COMPARISON.md#browser-checks) | Every route, plugin or API |
| Do the statements give the same answers? | [Replays of 100,096 statements](../../tests/native/apps/COMPARISON.md#sql-correctness) | How long a page takes |
| Does an export fit a PHP limit? | [Reads and exports with `memory_limit=32M`](../../tests/native/apps/COMPARISON.md#share-the-row-reader) | The peak memory of the process, which is not measured |
| Is an application faster? | None on this baseline: [the controlled comparison is pending](../../tests/native/apps/COMPARISON.md#controlled-timing-pending) | |

## Index safety is independent

Switching the PHP case map can invalidate an existing SQLite index even without
a native module. With the same SQLite 3.55.0, PHP 8.3.38 accepted U+1C89 and
U+1C8A as separate keys. On PHP 8.4.29 the index returned one row where a scan
returned two. [The disposable reproduction](../../tests/collation-index.php)
checks lookup, order, integrity and the collision. Before migrating, test a
copy with the intended comparator and check for collisions without using the
affected index. Resolve ambiguous keys explicitly. Do not silently change a
collation or rebuild a unique index during connection setup.
