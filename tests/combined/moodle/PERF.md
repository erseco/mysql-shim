# One performance round of the Moodle Playground

```sh
node perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json>
```

The script starts the arm's own server (`http-server` from the arm's `node_modules`, the one the functional
runs use) on `127.0.0.1:<port>`, waits for it, runs one round, stops that server and exits. It refuses to run
when something already answers on the port, so that an older server can never be the one measured.

- Exit 0: the round was measured. A flow that failed in Moodle has `ok: false` and an `error`, and no time.
- Exit 1: the harness broke (the server did not start, the browser stopped, nothing ended in 900 s). The
  reason is in `harness.error` of the JSON.

## The flows

One round is a new browser context with an empty profile and these four flows, in this order, on Moodle 5.3
with `?db=mysql`. The data is fixed text in the script and in `quiz.inc`: the same in every round and arm.

| flow | from | until |
| --- | --- | --- |
| `cold-start` | the navigation to `/?moodle=5.3&db=mysql&blueprint=…` | the shell has a runtime and an enabled address bar, and Moodle's dashboard is drawn, with none of its scripts still at work (`M.util.pending_js` is empty) |
| `course` | the page of a new course is opened | the form is there; the two names are typed; "Save and display"; the page of the new course is drawn |
| `quiz-attempt` | the student's name and password are typed in the login form | the student's first page; the quiz; "Attempt quiz"; the question answered; the summary; "Submit all and finish" and its confirmation; the quiz lists the finished attempt |
| `reload` | `page.reload()` | the same state as `cold-start`, now from the database that the browser kept |

`cold-start` holds everything a first visit does: the PHP runtime and the bundle come from the arm's server,
the bundle is unpacked, the install snapshot of the MySQL mode is loaded (Moodle's installer does not run), the
three steps of the blueprint run, and the first page is drawn.

A time is `performance.now()` around the Playwright calls of a flow. An awaited state is looked for every
16 ms, so a time is some milliseconds longer than what happened. The script has no fixed pauses. `steps` in a
flow says how its time is shared between its pages.

Outside the times:

- After each flow the database is read back and compared with what the flow did (the course's name, the
  attempt finished with 10, and after the reload the number of courses, attempts and users). A flow whose rows
  are wrong is a failed flow.
- Between `cold-start` and `course`: the student is created. Between `course` and `quiz-attempt`: the student
  is enrolled, the quiz is made through Moodle's API, and the administrator is logged out.
- Before `reload`: the Playground is asked to write what it keeps, as it does when a user leaves the page
  (`extra.storeMs`).

What reads the database back is `probe.php`, which the blueprint writes into the site. The script serves it
itself, on another loopback port.

## The network

Nothing beyond loopback. Chromium resolves no other host (`--host-resolver-rules`); Firefox and WebKit get a
proxy that is not there. The runtime takes one file from a public CDN, the ICU data of `@php-wasm/web`: it is
answered with the same file of the same version from the arm's `node_modules`, and `extra.answeredLocally` says
so. So a `cold-start` here has no download from the internet in it, in either arm. In Chromium and Firefox a
Playwright route answers that request; in WebKit, where a route does not reach a worker, the worker's own
`fetch` goes to the arm's server for that one file. `extra.blocked` lists what was asked for outside and did
not come: one file, the shell's blueprint editor (`codejar`), which no flow uses.

## The other figures

- `bridge.checksum`, `bridge.files`: the SHA-256 that the host's build computes over the PHP files of the
  library, computed again inside the site over the files that are installed there, and their number.
- `statements`: `null` in an ordinary arm: the library counts them for one request only. An arm built from a
  copy that the library's `tests/workload/instrument.php` instrumented reports the number, and
  `--trace <file>` keeps the statements. Such an arm is never timed. On the baseline, one round in Chromium
  was 2,564 statements in 253 requests, 319 of them of `probe.php` (5 failed: Moodle asks for its tables before
  the snapshot is in place).
- `memory.wasmMemoryBytes`: the highest length of the buffer of the largest `WebAssembly.Memory` of the PHP
  worker, read inside it at each growth and every 250 ms. **It is not steady**: ten
  Chromium rounds of the baseline gave six values, from 249,430,016 to 324,403,200 bytes. A difference between
  the arms smaller than that spread is not a difference.
- `memory.jsHeapPeakBytes`: Chromium only: `usedSize` of `Runtime.getHeapUsage` of the PHP worker, asked
  through the DevTools protocol every 250 ms and after each flow. **It depends on when the browser collects its
  garbage**: the same ten rounds gave from 77,214,960 to 197,988,968 bytes. `null` on Firefox and WebKit.
- `storage.databaseBytes`: the size of the SQLite file that the bridge has open, after the reload, which is the
  copy that the browser kept.

## What to copy to the benchmark machine

Next to each other, in one directory: `perf-round.mjs`, `lib.mjs`, `probe.php`, `quiz.inc` and
`perf-files.txt` (65,737 bytes).

Of an arm, the paths in `perf-files.txt`: 121,457,610 bytes in the baseline arm, of 2.7 GB. What the
browser is given is 87,607,335 of them; the rest is the ICU file (30,782,896) and the server's npm packages.

| path | bytes (baseline arm) |
| --- | ---: |
| `index.html`, `remote.html`, `sw.bundle.js`, `playground.config.json`, icons and logo | 107,976 |
| `lib/`, `src/` | 649,545 |
| `assets/manifests/` (two files) | 2,920 |
| `assets/moodle/MOODLE_503_STABLE/moodle-core-….tar.zst` | 57,276,771 |
| `assets/moodle/MOODLE_503_STABLE/snapshot/install.mysql.sq3.gz` | 763,344 |
| `assets/moodle/MOODLE_503_STABLE/snapshot/localcache.zip` | 1,210,558 |
| `dist/php-worker.bundle.js`, `dist/php_8_3-….wasm`, `dist/intl-….so` | 27,596,221 |
| `node_modules/@php-wasm/web/shared/icu.dat` and its `package.json`, `http-server` and its dependencies | 33,850,275 |

```sh
grep -v '^#' perf-files.txt | tar -C <built arm> -cf - -T - | tar -C <copy> -xf -
```

A copy made of exactly these paths passed one round on each of the three browsers
(`evidence/moodle/b0/perf/copy-check-*.json`, 118 MB on disk), with the same database size as the full arm. The names with a hash or
a build number come from the host's commit and Moodle's: they are the same in the arms built from the same two
commits. `perf-round.mjs --arm <directory> --files` lists the paths with their sizes and what is missing, and
the script stops at once on an arm that lacks one.

`playwright` is looked for in the arm's `node_modules`, then beside the script, then in the current directory
and in `NODE_PATH`. A copy as above does not have it: set `NODE_PATH` to the directory that holds it.

## The size of each arm

`node perf-round.mjs --arm <built arm directory> --files`. The bundle is the served directory
`assets/moodle/MOODLE_503_STABLE`; the PHP files of the library are inside its archive, and their bytes are
those of the files as the build packed them.

| arm | served set, bytes | bundle, bytes | PHP files of the library | their bytes | their checksum |
| --- | ---: | ---: | ---: | ---: | --- |
| baseline (B0) | 87,607,335 | 67,454,961 | 53 | 1,286,192 | `5079306f…2d88` |
| pre-candidate P1 (cc5d2ef, not the candidate) | 87,648,140 | 67,495,766 | 59 | 1,415,035 | `acf821d0…4574` |
| final candidate (c4680b0) | 87,668,234 | 67,515,860 | 62 | 1,524,404 | `684e2978…22c6` |
| definitive candidate (441edfe) | 87,668,731 | 67,516,357 | 62 | 1,524,740 | `dbbece22…8b3a` |

The bundle has files that a round does not ask for (`snapshot/install.sq3`, of the default mode), so it is not
part of the served set as a whole. The arm of P1 was deleted after its functional
runs, and no round was run on it. The arm of the definitive
candidate is `arms/final2/moodle-playground`; the one of the candidate before it was deleted.

## How long a round takes

One round of the baseline arm on the computer where the script was written, as a pilot. It is not a result.

| browser | whole script | cold-start | course | quiz-attempt | reload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Chromium 161.0.8219.4 | 27.5 s | 7,313 ms | 5,212 ms | 6,202 ms | 7,052 ms |
| Firefox 162.0.1 | 36.8 s | 12,165 ms | 6,430 ms | 6,149 ms | 9,006 ms |
| WebKit 27.2 | 25.3 s | 7,420 ms | 4,963 ms | 5,476 ms | 4,978 ms |

These are the three rounds from the copy above, with the scripts as they are now. The computer was also doing
other work: nine earlier Chromium rounds took from 21.7 to 24.7 s in all. The database has
10,149,888 bytes after every round, in the three browsers.

## Limits

- An awaited state has 60 s (a start: 300 s). A flow that fails makes the ones after it fail too, each after
  its own wait.
- Moodle's page about its login is drawn again by a script of its own (the password field); the script waits
  for that before it types. One login in sixty was sent with an empty password before it did.
- Global search is not in the round: the protocol names the course and the quiz attempt for Moodle.
- The host's PHP-WASM leaves two files open at each request to PHP (`/request/stdout`, `/request/stderr`) and has
  4096 descriptors: a page that makes some 2,000 of them loses its PHP, which the host starts again. It is the same on
  every arm (`open-files.mjs`). A round is far from it: some 250 requests in a page.
