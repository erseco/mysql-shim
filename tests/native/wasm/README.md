# PHP-WASM accelerator experiment

The [optional C accelerator](../accelerator/) can use the SQLite already linked into WordPress Playground. The experiment keeps the public PHP library and application defaults unchanged. Production distributions exclude this directory.

The dynamic build uses [Playground v3.1.72](https://github.com/WordPress/wordpress-playground/tree/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm) and its [extension compiler](https://github.com/WordPress/wordpress-playground/tree/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/compile-extension). Use a matching PHP minor version, module ABI, JSPI host and Emscripten settings. A JSPI side module has a `.so` suffix and WebAssembly contents. The ELF and Mach-O builds cannot be used here.

## Reproduce

Use a disposable checkout, Docker with BuildKit, Git, make, curl, unzip, shasum, Composer, PHP 8.4 with PDO SQLite and mbstring, Node 26.15.1 and npm 12. The Docker builds and browser installation need network access and several GB of space. No artifact is pushed. All commands below run in the directory entered here.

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
* `suite.mjs` runs the existing scanner differential tests, callback tests, exception injection and both complete PHPUnit runs inside Node PHP-WASM. It copies tracked fixtures and mounts the checkout's Composer dependencies and selected PHP sources. It rejects a silent fallback. Add private synthetic traces using the repository's `read_trace` format.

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
node run.mjs safari static
```

The loader uses the generated PHP JavaScript and WASM together. The Node test redirects only the pinned package's loader import and asserts that it ran. `dynamic-control` adds the O2 extension to the control runtime. `static` supplies no external extension. Both paths must report native activity.

## Measurements

```sh
make bench-wasm
node report.mjs ../../../build/native-wasm/bench-*.json
for level in 3 s z 3-lto; do make build-wasm OPTIMIZE="$level"; done
node bench.mjs node 8.3 portable O2 O3 Os Oz O3-lto > ../../../build/native-wasm/flags.json
node bench.mjs chromium 8.3 control dynamic-control static > ../../../build/native-wasm/linking.json
WASM_INTL_SIZE=1 node run.mjs chromium O2
```

Each cold sample starts a new Node process and, for web targets, a fresh browser session. Ten samples per backend alternate forward and reverse order. `startup_ms` covers the runtime loader and PHP wrapper. `first_ms` covers the first validated PHP request, including creating the database. Their sum excludes launching the browser, bundling JavaScript and copying PHP fixtures. `reload_ms` sums loader time and the first request after restoring the snapshot. No download latency outside loopback is modeled.

In a separate process, three unreported warm-ups precede 30 measured batches. The columns in `samples_ms` time 5,000 scans of a query containing a quoted question mark, 100 complete engine reads by primary key and five multilingual sorts of 1,000 rows with a ten-row limit. The benchmark consumes and checks all returned rows. The next 30 PHP requests each reopen the file, exercise transactions, perform a committed insert and read back the state. The first request containing all microbenchmarks is excluded from that distribution. The report uses the median, nearest-rank p95, population coefficient of variation and operations divided by total elapsed time.

The raw records retain engine versions, SQLite compile options, durability settings, binary SHA-256, gzip level 9 and Brotli quality 6 sizes, PHP peak memory and WASM heap capacity after each request. Node CPU totals cover the complete exercise, including initialization and cleanup. RSS is the process high-water mark. Browser CPU and RSS are unmeasured. `WASM_PROFILE=1` runs a separate buffered gzip decode, compile and instantiation probe, with a first minimal PHP request. Its timings stay out of the release samples. `WASM_INTL_SIZE=1` separately sizes the stock PHP 8.3 web Intl module and ICU data without loading them.

For other ABIs use `make build-wasm PHP_VERSIONS=8.1,8.2,8.3,8.4,8.5`, then `node run.mjs node O2 8.4` or the matching browser command. The full PHPUnit runner also needs a Composer lock compatible with the guest PHP version. The default CI target is the Playgrounds' PHP 8.3 line.
