# Omeka S: one performance round

`perf-round.mjs` measures one round of Omeka S 4.3.0 in the Omeka S Playground
for one built arm, in one browser, and writes one JSON file.

```sh
node perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json>
```

It starts the arm's own server (`scripts/dev-server.mjs`, `PORT=<port>`) on
127.0.0.1, waits for it, opens a new browser context with an empty profile,
runs the flows below once, stops the server it started and exits. It refuses to
start when something already answers on the port.

- Exit 0: the round was measured. A flow that failed in the application is a
  result (`"ok": false` with the reason, no `ms`).
- Exit 1: the harness broke (wrong arguments, a file of the arm is missing, the
  server did not start, the browser crashed, the round took more than 600 s).
  `harness.error` in the JSON says why.

## What it needs

- Node and the `playwright` package (or `@playwright/test`). The package is
  looked for in the arm's `node_modules`, then beside the script, then in the
  current directory, then in `NODE_PATH`.
- Beside the script: `harness.mjs`, `modules.json`, `perf-files.txt`,
  `captured/nominatim.json` and the directory `BridgeObserver/` (311 KB in
  all, of which `modules.json` is 235 KB).
- The arm: the 37 files listed in `perf-files.txt` (see below). The script
  writes one file into the arm, `dist/local-inputs/BridgeObserver.zip`, each
  time it runs.

There is no install step and no other input. Nothing is downloaded.

## Flows

Every round and every arm does the same work: the data come from a fixed seed
(20261229), with values in lower-case ASCII so that the expected totals do not
depend on collation rules.

| Flow | What is done | What is awaited | Clock |
| --- | --- | --- | --- |
| `cold-start` | Navigation to `/?blueprint=…` in the empty profile. The Playground installs Omeka S, the observer module and Mapping 2.4.2, and creates one site. | The Playground shell shows its runtime, enables its address bar and has a document in the site's frame; then `GET /api/items?per_page=1` answers with status 200 and a total of 0. | Node, from the navigation to that answer |
| `item-with-values` | 40 `POST /api/items`, one after the other; each item has 7 values (title, description with a language, creator, 2 subjects, date, identifier). | Every answer read with status 200 and the new id. | page |
| `exact-property-search` | 15 `GET /api/items` with `property[n][type]=eq` or `neq` (each of the 8 creators, 3 identifiers, 2 negations, 2 with two conditions) and the same search in the admin list. | Every answer read with status 200 and the total that the data imply. | page |
| `full-text-search` | 9 `GET /api/items?fulltext_search=…` (6 single words, 2 words, sorted by title, second page of 5) and the search on the public site (2 pages) and in the admin list. | Every answer read with status 200 and the total that the data imply. | page |
| `mapping-radius-search` | 3 `GET /api/mapping_features?address=…&radius=…&radius_unit=…` and 2 `GET /api/items?mapping_address=…&mapping_radius=…`. It stops at the first request that the site refuses. | Every answer read with status 200 and the number of markers within the radius. | page |
| `reload` | The page is loaded again and the site starts from the database that the browser saved. | The same state of the shell as in `cold-start`; then `GET /api/items?per_page=1` answers with status 200 and a total of 40. | Node, from the reload to that answer |

"page" means `performance.now()` inside the page, from the first request sent
to the last answer read; the requests are `fetch` calls made in the frame that
the Playground's Service Worker controls. "Node" means `performance.now()` in
the script around the Playwright calls. Times are in milliseconds. If the new
site does not answer its first request, `cold-start` is recorded as failed and
the other flows as not run.

Not timed, and the same in every round: asking the site which bridge files it
runs, creating an API key, creating the 28 markers (12 near the first address,
4 near the second, 12 far from both), the checks made with SQL after a flow
(row counts), reading the counters, and the two saves of the database (before
`reload` and before the storage is read).

On the baseline arm `mapping-radius-search` fails at its first request with
HTTP 500 (`no such function: ST_Buffer`), so it has no time there. No arm built
so far answers that flow, so its expected totals (12, 12, 4, 12, 4) have not
been met by a real run yet.

## The output file

The top-level keys are those of the contract; `detail` holds what else a
reader may want.

- `bridge.checksum`: the SHA-256 that the host's build recorded for the
  bridge's PHP files (`SOURCE.json`), read from inside the running site.
  The site also recomputes that sum over the files it loads; if the two
  differ the round stops with a harness error. `bridge.files`: the number
  of PHP files counted inside the site.
- `statements`: the SQL statements that Omeka sent through the bridge's
  Doctrine connection once the site is installed, counted by the observer
  module's SQL logger until the end of the round. The statements of the
  installation itself are not included (the observer is installed by it).
  The same number is expected in every round, arm and browser; on the
  baseline arm it is 3991 in the three browsers. `detail.flows` has the
  count, the requests and the failed statements of each flow, and in
  `totals` the total it read for every request that has an expected one.
- `memory` (Chromium only; `null` in Firefox and WebKit, which do not expose
  either figure):
  - `jsHeapPeakBytes`: the largest `performance.memory.usedJSHeapSize` of the
    page (shell and site frames), read after each flow. Chromium is started
    with `--enable-precise-memory-info`. The PHP worker has no
    `performance.memory`, so its JS heap is not in this figure.
  - `wasmMemoryBytes`: the largest sum of the `buffer.byteLength` of the
    `WebAssembly.Memory` objects of the PHP worker, read after each flow.
    To reach them, the script adds a few lines before the worker's bundle
    that wrap the getter of `WebAssembly.Instance.prototype.exports` and
    keep each `memory` export. Nothing else of the worker changes.
  - Both are readings after a flow, so a peak between two readings is not
    seen.
  - `detail.phpPeakBytes`, in every browser: the largest
    `memory_get_peak_usage(true)` of a PHP request of the round.
- `storage.databaseBytes`: the size of the SQLite file of Omeka's connection
  (`/persist/mutable/db/omeka.mysql.sqlite`), read by PHP after the last flow
  and a save. The note lists the files SQLite keeps beside it.
- `detail.bundle`: bytes of the 37 files of the arm, bytes of the Omeka bundle
  among them, and number and bytes of the bridge's PHP files inside the site.
- `detail.network`: what was answered locally and what was refused (below).
- `detail.loadAverage1m`: the 1-minute load average when the round began.

## Network

Nothing leaves 127.0.0.1, in three layers:

1. The harness's guard (`context.route`) refuses every address that is not the
   arm's own. It answers two things itself: the ICU data file that the PHP
   worker asks a public CDN for, from the arm's copy
   (`node_modules/@php-wasm/web/shared/icu.dat`, the same version); and the
   geocoder that Mapping calls for an address, from captured answers
   (`captured/nominatim.json`). The geocoder is the only test double of the
   round, and it stands for an external provider. The database and the bridge
   are the real ones.
2. In WebKit, Playwright does not see the requests of a worker, so there the
   same two answers and the same refusal are made inside the PHP worker, by a
   few lines added before its bundle that wrap `fetch`. If those lines are
   not in place the round stops with a harness error.
3. The browser context uses a proxy for every address other than 127.0.0.1.
   The proxy is a server that the script itself opens on 127.0.0.1; it
   refuses everything and records the address. `detail.network.refusedByProxy`
   is what the first two layers did not see (in WebKit, one request for the
   Playground's code editor script).

## Files of an arm

`perf-files.txt` lists the 37 files, relative to the arm's directory, and can
be given to `tar -T` or `rsync --files-from`. They were found by logging what
the arm's server was asked for during a round in each of the three browsers
(the same 34 files in all three, plus the ICU file in WebKit), and a copy made
of exactly these files ran the round in the three browsers.

| Files | Bytes |
| --- | ---: |
| `index.html`, `remote.html`, `sw.bundle.js`, `playground.config.json`, `favicon.ico`, `logo.png` | 62,339 |
| `src/` (19 files) | 182,949 |
| `assets/manifests/` (2 files) | 1,048 |
| `assets/omeka/4.3.0/omeka-core-4.3.0.tar.zst` (Omeka S with the bridge) | 9,990,928 |
| `dist/php-worker.bundle.js`, `dist/blueprint-schema.bundle.js` | 4,034,068 |
| `dist/php_8_3-JEJT4WEZ.wasm` | 18,067,183 |
| `dist/intl-RG73DHLM.so` | 5,511,013 |
| `dist/local-inputs/Mapping-2.4.2.zip` (test input) | 1,608,378 |
| `node_modules/@php-wasm/web/shared/icu.dat` (served by the guard) | 30,782,896 |
| `node_modules/fflate/` (2 files, packs the observer module) | 100,532 |
| `scripts/dev-server.mjs` (the arm's server) | 14,367 |
| Total | 70,355,701 |

`Mapping-2.4.2.zip` is the archive that `modules.json` names (the script
checks its SHA-256). The functional runs put it in `dist/local-inputs/`; a new
arm needs it there before the round. It is third-party code and is not part of
this repository.

The two names with a hash come from the `@php-wasm/web` package, so they are
the same in every arm built from the same host revision. If a build names them
differently the script says which file the arm lacks.

## Bundle size

Baseline arm (bridge `5079306f…2d88`, 53 PHP files):

| | Bytes |
| --- | ---: |
| The 37 files a round needs | 70,355,701 |
| The Omeka bundle among them (`omeka-core-4.3.0.tar.zst`) | 9,990,928 |
| The bridge's PHP files inside the site, uncompressed | 1,286,192 |

Only the Omeka bundle and its manifest differ between two arms of the same
host revision. Every round writes these figures for its arm in
`detail.bundle`.

## Pilot

One round of the baseline arm on the computer where the script was written
(Apple M5, Node 26.15.1, Playwright 1.66.1, Chromium 161.0.8219.4), while other
work was running on it (1-minute load average 5.2): 20 s from start to exit.
One trial each in Firefox 162.0.1 and WebKit 27.2 took 32 s and 24 s, and
earlier trials under a heavier load took up to 47 s (Chromium) and 73 s
(Firefox). These are not results.

## The same flows on a database server

`--native <omeka directory> --base <address>` in place of `--port` runs the
flow list on a control site that a real MySQL holds (`native/stack.sh` starts
it in two containers): no server is started, the bridge is not involved, and
nothing is timed (every `ms` is `null`). It answers one question: are the
totals that the flows expect the ones a server gives? On MySQL 8.4.13, with
Omeka S 4.3.0 and Mapping 2.4.2, the six flows pass and every total read is
the expected one; `mapping-radius-search` reads 12, 12, 4, 12 and 4.

```sh
sh native/stack.sh up <arm directory>
PHP="docker exec -i b8-omeka-app php" node perf-round.mjs --arm <arm directory> \
    --native /var/www/html --base http://127.0.0.1:8289 --browser chromium --out <file.json>
sh native/stack.sh down
```
