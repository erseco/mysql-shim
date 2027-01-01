# One performance round of the FacturaScripts Playground

```sh
node perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json>
```

The script starts the arm's own server (`scripts/dev-server.mjs`, the one the functional runs use) on
`127.0.0.1:<port>`, waits for it, runs one round, stops that server and exits. It refuses to run when
something already answers on the port, so that an older server can never be the one measured.

- Exit 0: the round was measured. A flow that failed in the application has `ok: false` and an `error`,
  and no time.
- Exit 1: the harness broke (the server did not start, the browser stopped, nothing ended in 900 s).
  The reason is in `harness.error` of the JSON.

## The flows

One round is a new browser context with an empty profile and these five flows, in this order. The data
is fixed text in the script (`INVOICE` in `lib.mjs`): the same in every round and arm.

| flow | from | until |
| --- | --- | --- |
| `cold-start` | the navigation to `/?blueprint=…` | the shell has a runtime and an enabled address bar, and the application's frame shows a whole page with its menu |
| `customer` | the address bar opens `/EditCliente` | the form is there; name and tax number are typed; Enter; the new page confirms the save with `Registro actualizado correctamente` |
| `product` | the address bar opens `/EditProducto` | three products, each: the form, reference, description, tax and "sell without stock", Enter, the confirmation; then the tab of its variant, the price, the button, the confirmation (six pages and six saves) |
| `invoice` | the address bar opens `/EditFacturaCliente?codcliente=1` | three lines added by bar code, each awaited by the number of lines; the quantities 3, 7 and 2 and a 10 % discount, each awaited by the amount of its line (72.56, 9.83, 27.94, 25.15); "Guardar"; the new page shows the code of the invoice |
| `reload` | `page.reload()` | the same state as `cold-start`, now from the database that the browser kept |

`cold-start` holds everything a first visit does: the PHP runtime and the application's archive come from
the arm's server, the archive is unpacked, FacturaScripts creates its database, and the first page is drawn.

A time is `performance.now()` around the Playwright calls of a flow. An awaited state is looked for every
16 ms inside the page, so a time is some milliseconds longer than what happened. The script has no fixed
pauses.

Firefox can expose only the GET that follows a form submission. The timer waits for the new document
to finish loading and show the confirmation. The product code comes from that document's URL.

Outside the times:

- After `customer`, `product`, `invoice` and `reload`, the rows are read back from the database and
  compared with what was saved (for the invoice: 92.28 net, 15.26 VAT, 107.54 total, its three lines, its
  receipt and the five lines of its accounting entry). A flow whose rows are wrong is a failed flow.
- Between `product` and `invoice`, one `UPDATE` gives each variant its reference as bar code, which the
  invoice form needs.
- Before `reload`, the Playground is asked to write what it keeps, as it does when a user leaves the page.

The read-backs come from a fixture plugin (`BridgeProbe/`), which the blueprint installs from the arm's
own server, as the host's own tests do with theirs. Its installation is part of `cold-start` and of
`reload` in every arm: the host installs the plugins of the blueprint again at every start.

## The network

Nothing beyond loopback. Chromium and Firefox are started so that they resolve no other host themselves
(`--host-resolver-rules`, a dead proxy), and no request goes through Playwright. WebKit has no such
setting: there every request goes through a Playwright route that lets only loopback pass, and its times
include that, in every arm alike. The hosts that the site asked for and did not get are in
`extra.refusedHosts`.

## The other figures

- `bridge.checksum`, `bridge.files`: the SHA-256 that the host's build computes over the PHP files of the
  library, computed again inside the site over the files that are installed there, and their number.
  `extra.checksumIsTheOneOfSourceJson` says whether it is the one the build recorded.
- `statements`: `null` in an ordinary arm, because the library does not count statements from one request
  to the next. An arm built from a copy that the library's `tests/workload/instrument.php` instrumented
  reports the number, and `--trace <file>` keeps the statements. Such an arm is never timed. On the
  baseline, one round was 11,553 statements in 48 requests, none failed; 7 of them are the read-backs
  and the `UPDATE` above. The count stops at the usable page after the reload.
- `memory.wasmMemoryBytes`: the highest length of the buffer of PHP's `WebAssembly.Memory`, read inside
  the PHP worker at each growth and every 250 ms. It grows in large steps, so two arms can show the same
  number, and one arm can show two: of nine rounds of the baseline arm with five flows timed, six showed
  96,665,600 bytes and three 115,998,720. One step between two arms is not a difference. The worker has a second, smaller memory (22,675,456 bytes in the pilot); it is listed in
  `extra.wasmMemoriesOfEachWorker` and not added. `null` when the harness could see no memory.
- `memory.jsHeapPeakBytes`: Chromium only. `performance.memory` does not exist in a worker, so the heap of
  the PHP worker is asked for through the DevTools protocol (`Runtime.getHeapUsage`) every 250 ms and
  after each flow; the highest `usedSize` is kept. `null` on Firefox and WebKit.
  `extra.shellJsHeapPeakBytes` is `performance.memory` of the page around it.
- `storage.databaseBytes`: the size of the SQLite file as PHP has it after the reload, which is the copy
  that the browser kept.
- `extra.notServed`: what the arm's server answered with an error. A copy of the arm that lacks a file
  shows here. The full arm has one such line on every browser
  (`404 /assets/manifests/versions.json`), and `400 /` on WebKit.

## What to copy to the benchmark machine

Next to each other, in one directory: `perf-round.mjs`, `lib.mjs` and `BridgeProbe/` (58 KB).

Of an arm, the smallest set that serves the site: 59 files, 46,334,461 bytes in the baseline arm. A built
arm is 1.4 GB, nearly all of it `node_modules` and the PHP versions that a round does not use.

| path | bytes (baseline arm) |
| --- | ---: |
| `index.html`, `remote.html`, `sw.js`, `sw.bundle.js`, `php-worker.js` | 74,991 |
| `playground.config.json`, `favicon.ico`, `favicon-32x32.png`, `logo.png` | 12,811 |
| `scripts/dev-server.mjs` | 8,782 |
| `src/` | 229,027 |
| `lib/` | 17,543 |
| `assets/` (the application's archive is 5,035,095 of it) | 5,858,343 |
| `dist/php-worker.bundle.js` | 3,744,856 |
| `dist/php_8_3-*.wasm` (two files: the browsers do not all load the same one) | 36,388,108 |

```sh
cd <built arm directory>
tar -cf arm.tar index.html remote.html sw.js sw.bundle.js php-worker.js playground.config.json \
  favicon.ico favicon-32x32.png logo.png scripts/dev-server.mjs src lib assets \
  dist/php-worker.bundle.js dist/php_8_3-*.wasm
```

One round from a copy made of exactly these paths passed on Chromium, Firefox and WebKit, with the same
rows, the same database size and the same `extra.notServed` as from the full arm.

The script writes the fixture plugin's ZIP into `dist/local-inputs/perf-round/` of the arm directory,
so that directory must be writable.

`playwright` is looked for in the arm's `node_modules`, then from the script's own directory upwards, then
in `NODE_PATH`. A copy as above has no `node_modules`: on a machine where the package is installed
elsewhere, set `NODE_PATH` to the directory that holds it.

## The size of each arm

`node perf-round.mjs --arm <built arm directory> --sizes` prints these, without a browser. The PHP files of
the library are inside the application's archive; their bytes are those of the files as the build packed
them, which exist only where the arm was built.

| arm | served set, bytes | application's archive, bytes | PHP files of the library | their bytes | their checksum |
| --- | ---: | ---: | ---: | ---: | --- |
| baseline (B0) | 46,334,461 | 5,035,095 | 53 | 1,286,192 | `5079306f…2d88` |
| shipped (npm 0.3.0) | 46,334,250 | 5,034,884 | 53 | 1,286,192 | `5079306f…2d88` |

The candidate arm has not been built yet.

## How long a round takes

One round of the baseline arm on the computer where the script was written, as a pilot. It is not a
result.

| browser | whole script | cold-start | customer | product | invoice | reload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Chromium 161.0.8219.4 | 10.4 s | 3,537 ms | 676 ms | 2,020 ms | 2,018 ms | 1,335 ms |
| Firefox 162.0.1 | 18.7 s | 7,877 ms | 915 ms | 2,667 ms | 2,279 ms | 3,014 ms |
| WebKit 27.2 | 10.2 s | 3,356 ms | 539 ms | 1,962 ms | 1,951 ms | 1,602 ms |

In that Chromium round: 96,665,600 bytes of WebAssembly memory, 21,085,472 bytes of JS heap in the PHP
worker, and a database of 2,789,376 bytes.

## Limits

- An awaited state has 90 s (a start: 300 s). A flow that fails makes the ones after it fail too, each
  after its own wait: a round with a broken application can take minutes.
- The application's pages are in Spanish, and the script waits for Spanish text.
- The first page after `cold-start` is the one the Playground lands on. Nothing in the round opens a
  plugin page.
