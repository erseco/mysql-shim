# PHP-WASM accelerator experiment

The [optional C accelerator](../accelerator/) can use the SQLite already linked into WordPress Playground. The experiment keeps the public PHP library and application defaults unchanged. Production distributions exclude this directory.

The dynamic build uses [Playground v3.1.72](https://github.com/WordPress/wordpress-playground/tree/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm) and its [extension compiler](https://github.com/WordPress/wordpress-playground/tree/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/compile-extension). Use a matching PHP minor version, module ABI, JSPI host and Emscripten settings. A JSPI side module has a `.so` suffix and WebAssembly contents. The ELF and Mach-O builds cannot be used here.

## Reproduce

Use a disposable checkout and Docker context with BuildKit, Git, make, curl, unzip, shasum, Composer, PHP 8.4 with PDO SQLite and mbstring, Node 26.15.1 and npm 12. The Docker builds and browser installation need network access and several GB of space. The stock side-module compiler assigns local `playground-php-wasm:base` and per-version compiler image tags. Avoid sharing its Docker context with another Playground release. The static build keeps the compiler in a private stage. No artifact is pushed. All commands below run in the directory entered here.

```sh
composer install --no-interaction
cd tests/native/wasm
make setup
make build-wasm
make test-wasm
```

On a bare Linux runner install Playwright's system dependencies too, using `node_modules/.bin/playwright install --with-deps chromium firefox webkit`. Build output goes to `../../../build/native-wasm`. The two PHP fixtures come from the normal distribution builder. Only the accelerated copy is patched with `enable.php`. The same tests check the portable backend with the extension absent. The workflow caches only the side module and its manifest, keyed by ABI, toolchain, SQLite, compiler options and source. CI has no timing thresholds.

* `build.sh` verifies SQLite 3.51.0 headers from the pinned release. The upstream compiler uses Emscripten 4.0.19, PIC, `SIDE_MODULE=1`, JSPI, native WASM exceptions, BigInt and `ZEND_ENABLE_ZVAL_LONG64`. Each PHP ABI gets its own artifact. The upstream scripts finish with `wasm-opt -Oz` even when the compiler and linker use a different optimization level.
* `run.mjs` uses the official Node or web loader. The only server is a local HTTP fixture server on a random loopback port. Browser assets come from a fixed allowlist. No PHP source or runtime code is fetched from a remote host during a test. Node mounts no application filesystem in this probe.
* `fixture.php` requires the selected backend, tests the integer width and overflow, counts actual native operations and checks that counters reset between PHP requests. The same connection must see a translated write, roll it back and recover after a duplicate key. The probe checks direct reads, Unicode, binary-safe statement scanning and the order of consumed results.
* Browser tests reopen a file between PHP requests. A page reload explicitly restores the committed SQLite file from session storage into a new MEMFS. This measures a snapshot round trip. It does not exercise a Playground's OPFS journal or measure application install time. The isolation check starts two independent browser contexts in parallel. Playwright console errors fail the run.
* `suite.mjs` runs the existing scanner differential tests, callback tests, exception injection and both complete PHPUnit runs inside Node PHP-WASM. It copies tracked fixtures and mounts the checkout's Composer dependencies and selected PHP sources. The long-text test calls `PHP_BINARY` with PCRE JIT disabled. Playground's sandboxed spawn handler runs it in another PHP-WASM instance with the same extension configuration, keeping the host shell out of the test. The suite rejects a silent fallback. Add local synthetic traces using the repository's `read_trace` format.

```sh
node suite.mjs 8.3 scanner /absolute/moodle.jsonl /absolute/fs.jsonl /absolute/omeka.jsonl
node run.mjs chrome O2 8.3
node run.mjs safari portable 8.3
```

Chrome uses the installed Chrome channel. Safari uses an isolated session via macOS SafariDriver and requires remote automation to be enabled already. It never changes that setting. Playwright WebKit is a separate target. Browser targets select the official runtime using feature detection. Serve the JSPI pair by default, or select `WASM_MODE=asyncify` on a host without JSPI (the default for the tested Safari). Only a matching host can load the assets.

## Runtime boundaries

The manifest and matching binary must be siblings. In Node pass an absolute manifest filename. In a JSPI browser, provide a same-origin URL to the normal loader.

```js
const manifestUrl = new URL("/local-extension/manifest.json", location.href);
const runtime = await loadWebRuntime("8.3", {
  extensions: [{ source: { format: "manifest", manifestUrl } }],
});
```

Use only a trusted local build. Opt into the PHP forwarding layer separately. The module does not replace a MySQL extension, intercept a remote DSN, reinterpret private PDO layouts or open a second SQLite connection. Its only SQLite imports are `sqlite3_auto_extension` and `sqlite3_cancel_auto_extension`. SQLite supplies the API table for function and collation registration on the explicitly opened PDO. The PHP engine still owns SQL execution, fallback, error conversion and transaction state.

Loading alone is a weak test. Initially Chromium could run simple queries but trapped on `SELECT 1--1`. The Node host exports `iscntrl`, while the web host deferred that missing symbol until its first call. The WASM scanner now tests the C-locale bytes directly. Tests cover all 256 bytes after the two dashes, arithmetic and a DEL comment. The harness also checks every side-module import against the selected host, its own exports and the Emscripten linking globals.

The official loader rejected the external module on Safari 26.4 with Asyncify. Keep the portable backend available on such hosts. Do not retry a write through a different backend after execution has started.

The scalar callbacks are intentionally registered without `SQLITE_DETERMINISTIC`. PHP precision and the replacement of invalid UTF-8 bytes can affect results. A database with expression indexes on those functions can fail to reopen in full mode. Keep the portable callbacks for such files. The `scanner` build and the `collations` fixture both do that. Do not silently drop or rebuild existing indexes.

## Static comparison

The [pinned upstream Dockerfile](https://github.com/WordPress/wordpress-playground/blob/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/compile/php/Dockerfile) builds PHP 8.3.37 from source. `static.sh` works in a temporary archive, uses the matching bundled extension imports for the export list and copies the accelerator into `ext/` only in the static variant. It changes no upstream checkout. Both controls use the web feature set without MySQL extensions or Imagick. Node links the same libphp archive with the upstream Node-specific flags. Use the paired custom controls to isolate the effect of static linking.

```sh
make build-static
for target in node-jspi web-asyncify; do
  for variant in control static; do
    sh static.sh "$variant" "${target%-*}" "${target#*-}"
  done
done
node run.mjs chromium control
node run.mjs chromium dynamic-control
node run.mjs chromium static
WASM_MODE=asyncify node run.mjs chromium control
WASM_MODE=asyncify node run.mjs chromium static
node run.mjs safari static
```

The loader uses the generated PHP JavaScript and WASM together. The Node test redirects only the pinned package's loader import and asserts that it ran. `dynamic-control` adds the O2 extension to the control runtime. `static` supplies no external extension. Both paths must report native activity.

To run a separate Node replay with the MySQL-free host, first verify the control. This writes `verified-control.json` next to the generated pair. Subsequent processes check both SHA-256 digests and load the same pair through Node's [module hooks](https://nodejs.org/api/module.html#moduleregisterhooksoptions). Set `WASM_NODE_CONTROL` to an absolute control directory if it is in another checkout. Use the same preloader with the portable reference for a matched comparison. Keep `run.mjs` on its own host selection so the report includes the files actually executed.

```sh
sh static.sh control node jspi
node node-control.mjs
node --import ./node-control.mjs /path/to/replay.mjs "$@"
```

The [web adapter](https://github.com/WordPress/wordpress-playground/blob/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/web/src/lib/load-runtime.ts) chooses JSPI when available. `WASM_MODE=asyncify` on a Playwright target explicitly passes the Asyncify build to [the lower-level loader](https://github.com/WordPress/wordpress-playground/blob/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/universal/src/lib/load-php-runtime.ts). This tests the real alternate binary without changing browser features. The Safari probe always uses the web adapter. Each run checks the runtime's mode and records which loader it used.

## Optional driver contracts

The other driver experiments live on independent branches. Supply their source directories from separate trusted checkouts. The commands compile their unmodified C sources and copy only their own PHP contract tests and session helpers into the disposable build tree.

```sh
make fixtures
sh build-driver.sh mysqli /path/to/mysqli-checkout/tests/native/mysqli
sh build-driver.sh pdo /path/to/pdo-checkout/tests/native/pdo
sh build-driver.sh pdo-mysql /path/to/pdo-checkout/tests/native/pdo
for driver in mysqli pdo pdo-mysql; do
  for browser in chromium firefox webkit; do node run.mjs "$browser" "$driver" 8.3 1; done
done
node run.mjs node pdo 8.3 1
sh static.sh control node jspi
node run.mjs node mysqli 8.3 1
node run.mjs node pdo-mysql 8.3 1
WASM_DRIVER_ACCELERATOR=1 node run.mjs chromium mysqli 8.3 1
WASM_DRIVER_ACCELERATOR=1 node run.mjs chromium pdo-mysql 8.3 1
```

The isolated `mysqli` and `pdo-mysql` modes require a host without the official drivers. The harness verifies a fresh copy of the exact host before attempting either replacement. The stock web build omits these drivers. Node needs the custom control runtime for both replacements. The `pdo` variant registers only `mysql_sqlite:` and runs alongside the official driver in stock Node.

Each run executes the driver's own `check.php`, plus `reference.php` for mysqli. Separate requests write and reopen a synthetic database via the selected driver. The test reads back an uncommitted write through the session's PDO and verifies rollback. The default probe keeps the portable PHP engine. Setting `WASM_DRIVER_ACCELERATOR=1` adds the O2 extension and patched engine. Each request must then report exactly one accelerated connection and activity for the scanner, prefilters, functions and collations.

Driver probes include extra contract requests. Keep their timings separate from `bench.mjs`. For an exploratory series of 30 batches of 100 primary-key reads, replace the last argument to `run.mjs` with `30`. Compare the `read_100_ms` values only within matching hosts and APIs.

## Measurements

```sh
make bench-wasm
node report.mjs ../../../build/native-wasm/bench-*.json
make subsets build-scanner
node bench.mjs node 8.3 portable loaded fallback scan classify expressions functions collations scanner O2 > ../../../build/native-wasm/subsets.json
for level in 3 s z 3-lto; do make build-wasm OPTIMIZE="$level"; done
node bench.mjs node 8.3 portable O2 O3 Os Oz O3-lto > ../../../build/native-wasm/flags.json
node bench.mjs chromium 8.3 control dynamic-control static > ../../../build/native-wasm/linking.json
WASM_INTL_SIZE=1 node run.mjs chromium O2
WASM_CACHE=1 node run.mjs chromium O2
```

The `loaded` control loads O2 without any PHP edits. Its counters must stay at zero. The `fallback` control uses the patched PHP copy with no extension to measure the cost of checking for native functions. Each single-feature control loads O2 and enables just one code path. The probe checks for unexpected native activity as well as missing calls. The separate `scanner` build removes SQLite callbacks at compile time. It keeps scanning and both prefilters with no SQLite imports.

Each cold sample starts a new Node process and, for web targets, a fresh browser session. Ten samples per backend alternate forward and reverse order. `startup_ms` covers the runtime loader and PHP wrapper. `first_ms` covers the first validated PHP request, including creating the database. Their sum excludes launching the browser, bundling JavaScript and copying PHP fixtures. `reload_ms` sums loader time and the first request after restoring the snapshot. No download latency outside loopback is modeled.

The HTTP server prepares each distinct WASM gzip body once per series in a disposable directory. Later servers compare the decompressed bytes with the selected input before serving it. This avoids repeated CPU-intensive compression outside the timers. The browser still receives the full response on each cold start.

The warm runs use two new processes per backend in forward and reverse order. Three unreported warm-ups precede 15 measured batches per process, giving 30 measurements. The columns in `samples_ms` time 5,000 scans of a query containing a quoted question mark, 100 complete engine reads by primary key, five multilingual sorts of 1,000 rows with a ten-row limit and five sums of the lengths of 1,000 lowercased strings. The last two tests issue SQL directly through the engine's PDO to isolate callback costs. Each statement fetches all its results. The probe checks the final result of each batch outside the timer.

The next 15 PHP requests each reopen the file, exercise transactions, perform a committed insert and read back the state. The first request containing all microbenchmarks is excluded from that distribution. The report uses the median, nearest-rank p95, population coefficient of variation and operations divided by total elapsed time.

Run `WASM_CACHE=1` separately to count the gzip response bodies of actual runtime asset requests on first load and reload. The local server allows ten minutes of caching and uses a fresh loopback port per browser process. The count excludes HTTP headers and fixtures.

`php_payload` reports a separate source-size reference. It compresses the sorted JSON file map for the installed PHP library, translator and any driver session or bootstrap together. It excludes test fixtures and application data. This format is independent of Composer archives and Playground distributions.

The raw records retain host load, engine versions, SQLite compile options, durability settings, binary SHA-256, gzip level 9 and Brotli quality 6 sizes, PHP peak memory and WASM heap capacity after each request. Node CPU totals cover the complete exercise, including initialization and cleanup. RSS is the process high-water mark. Browser CPU and RSS are unmeasured. `WASM_PROFILE=1` runs a separate buffered gzip decode, compile and instantiation probe, with a first minimal PHP request. Browser profiles include same-origin Resource Timing entries. The browser estimates header overhead in `transfer_bytes`. Use `encoded_bytes` for HTTP body bytes. Profile timings stay out of the release samples. `WASM_INTL_SIZE=1` separately sizes the stock PHP 8.3 web Intl module and ICU data without loading them.

## ABI matrix

The runtime reports PHP's patch release and the module reports `ZEND_MODULE_API_NO`. The loader checks both against [the pinned Playground build](https://github.com/WordPress/wordpress-playground/releases/tag/v3.1.72). The full PHPUnit runner also needs a Composer lock compatible with the guest PHP version. The default CI target is the Playgrounds' PHP 8.3 line.

| PHP | Module API | php-src commit |
|---|---:|---|
| 8.1.34 | 20210902 | [94abff74457effe4432f0bd49f5230aa11155dff](https://github.com/php/php-src/blob/94abff74457effe4432f0bd49f5230aa11155dff/Zend/zend_modules.h) |
| 8.2.36 | 20220829 | [bbc92cfe9a4f00a72bff5766b17842b0425b0050](https://github.com/php/php-src/blob/bbc92cfe9a4f00a72bff5766b17842b0425b0050/Zend/zend_modules.h) |
| 8.3.37 | 20230831 | [ab4b18847bcc7bd11eaafb557ad8ba43410a4dc8](https://github.com/php/php-src/blob/ab4b18847bcc7bd11eaafb557ad8ba43410a4dc8/Zend/zend_modules.h) |
| 8.4.28 | 20240924 | [6c4c8ecd1c66f2eaa7cadc893bb303a0cdf896c1](https://github.com/php/php-src/blob/6c4c8ecd1c66f2eaa7cadc893bb303a0cdf896c1/Zend/zend_modules.h) |
| 8.5.13 | 20250925 | [46bcb661df53d9ded93fef239e15707bf7cea2e9](https://github.com/php/php-src/blob/46bcb661df53d9ded93fef239e15707bf7cea2e9/Zend/zend_modules.h) |

Use a separate checkout for this run to keep the size of the multi-version manifest out of the 8.3-only benchmark.

```sh
make fixtures
make build-wasm PHP_VERSIONS=8.1,8.2,8.3,8.4,8.5
for v in 8.1 8.2 8.3 8.4 8.5; do
  for target in node chromium; do node run.mjs "$target" O2 "$v" 1; done
  for suite in scanner errors callbacks; do node suite.mjs "$v" "$suite"; done
done
```
