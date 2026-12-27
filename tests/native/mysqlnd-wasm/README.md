# Official mysqlnd in PHP-WASM

This is a test-only companion to the [mysqlnd plugin](../mysqlnd/README.md). Nothing in the package, Composer autoloader or a Playground starts these modules. The plugin replaces the mysqlnd method tables for the entire PHP process. Use a disposable instance with no production hosts or credentials. Read the plugin's [connection limits](../mysqlnd/README.md#boundary-and-ownership) before using it.

## Reproduce

Use Node 26.15.1, npm, Git, Make, Docker with BuildKit, PHP 8.4 with mbstring, curl and unzip. The [pinned Playground release](https://github.com/WordPress/wordpress-playground/releases/tag/v3.1.72) supplies the npm runtimes and dynamic compiler. Both use [PHP 8.3.37](https://github.com/php/php-src/tree/ab4b18847bcc7bd11eaafb557ad8ba43410a4dc8), API 20230831. Keep dependencies in a second checkout to avoid combining experiments in the library. Start at the repository root.

```sh
set -eu
harness=$(mktemp -d)
git worktree add --detach "$harness" 3300a3be2b8d29d81e76f3723afd28b88007d6a8
export HARNESS="$harness/tests/native/wasm"
export BUILD="$PWD/build/wasm-mysqlnd"
cd tests/native/mysqlnd-wasm
make setup fixtures
"$BUILD/runner/node_modules/.bin/playwright" install chromium firefox webkit
make dynamic
make check browsers corpus
```

The worktree supplies the browser, runtime and timing scripts and the exact npm lock from [the accelerator experiment](https://github.com/erseco/mysql-shim/pull/36). `make stage` refreshes these files, the client contract, the corpus and the plugin's PHP session. Rebuild any C changes with `make dynamic` or `make static`. All generated artifacts live under `$BUILD`. The two PHP copies contain the pinned translator. Only the accelerated copy has test-only PHP edits.

For a separate library snapshot, call its `bin/build-dist.sh` twice, set `MYSQLND_DIST` and `MYSQLND_ACCEL` to the absolute output paths and apply `php "$HARNESS/../accelerator/enable.php" "$MYSQLND_ACCEL"`. Set `MYSQLND_ACCELERATOR` to the absolute directory containing the matching JSPI manifest and module from `make -C "$HARNESS" build-wasm`. The fixture fingerprints the PHP files and reports the active APIs, module versions and native counters.

## JSPI side modules

The [extension loader](https://github.com/WordPress/wordpress-playground/blob/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/universal/src/lib/load-extension.ts) resolves each manifest. Pass `extensions` in the following order.

| Host | Manifests under `$BUILD/8.3/<name>/manifest.json` |
|---|---|
| Stock Node | `mysqlnd_bridge` only. All three official extensions are built in. |
| Stock browser, mysqli apps | `mysqlnd`, `mysqli`, `mysqlnd_bridge` |
| Stock browser, PDO MySQL apps | `mysqlnd`, `pdo_mysql`, `mysqlnd_bridge` |
| Stock browser, both clients | `mysqlnd`, `mysqli`, `pdo_mysql`, `mysqlnd_bridge` |

Each manifest carries a different virtual `extensionDir`. This preserves dependency order in `PHP_INI_SCAN_DIR` even though PHP sorts the `.ini` files within each directory. A missing side module or a wrong backend fails the run. The optional accelerator is appended separately.

Chromium failed the mysqli identity check with all manifests in the default shared directory. Reversing the explicit directory order left the bridge unavailable. Reproduce these negative probes in `$BUILD/runner` with `MYSQLND_ORDER=shared node run.mjs chromium dynamic-both` and `MYSQLND_ORDER=reverse node run.mjs chromium dynamic-both`. Both commands should exit nonzero before constructing a client.

The compiler reads the pristine PHP sources and license with `git archive` inside the pinned compiler image. It builds each extension with phpize. The build supplies the shared mysqlnd headers, moves mysqlnd's `config9.m4` into phpize's expected location and gives PDO the socket macro from mysqli. The dynamic mysqlnd build omits protocol compression and direct OpenSSL calls because connections stay in-process. No additional SQLite library is linked. Keep the emitted PHP license with any test artifacts.

The official web host alone cannot load the plugin. Its WebAssembly module exposes no mysqlnd API. The unadapted mysqlnd side module compiled but Chromium trapped at a deferred `atoll` call during startup. Eight libc names were missing. The JSPI build now resolves them without editing any PHP C source.

* `browser-libc.c` uses the pinned Emscripten SDK's musl implementations of `atoll`, `strlcpy`, and the memory-only `strtoull` parser with compiler-rt's `__multi3`. It obtains the browser's process ID from the SDK and adapts `localtime_r` and `strerror_r` to the interfaces used by mysqlnd. These wrappers assume the single-threaded web runtime. Stock Node supplies its own mysqlnd.
* The build maps `select` to Playground's exported `__wrap_select` and `setsockopt` to the Emscripten glue's `wasm_setsockopt`, following the [main module build](https://github.com/WordPress/wordpress-playground/blob/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/compile/php/Dockerfile). Direct linker wrapping crashed wasm-ld during side-module relocation on the test host, so both name changes happen during compilation. The plugin does not establish a socket.
* `build.sh` reads source inside the compiler container. It also emits the musl, Emscripten and compiler-rt notices. Keep these with the generated modules. Retest the paths, selected functions and imports when updating compilers. `run.mjs` checks the import set against the host, earlier modules, linking globals and the specific JS import. A successful load alone cannot establish that lazy calls resolve.

To reproduce the failing pristine build without changing the working artifacts, run `MYSQLND_PRISTINE=1 make dynamic MODULES=mysqlnd` in a separate build directory after setup. It requires the other side modules for execution.

Before the first PHP request, the runner sets the SAPI name and php.ini entries including `mysqli.allow_persistent=0`. The default `uwsgi` configuration uses the Playground file cache with JIT off. Set `MYSQLND_SAPI=wasm` for the default SAPI with OPcache off. Each request loads the session class and supplies the environment variables `MYSQL_SQLITE_BRIDGE_PATH` and `MYSQL_SQLITE_BRIDGE_DBNAME`. Both frontends must select `bridge.invalid`, default port and empty credentials. They exercise the same PDO SQLite connection as their session, including inside the transaction and the translator.

```sh
cd "$BUILD/runner"
MYSQLND_CHECK=1 node run.mjs node stock
MYSQLND_CHECK=1 node run.mjs chromium dynamic-both
MYSQLND_CORPUS=1 node run.mjs firefox dynamic-both
WASM_ISOLATION=1 node run.mjs webkit dynamic-mysqli
WASM_CACHE=1 node run.mjs chrome dynamic-pdo_mysql
node run.mjs chromium dynamic-both-pdo-c
```

For the separate [Unicode experiment](https://github.com/erseco/mysql-shim/commit/38344b1ceb9626e79e3adf01cb91ba7949d60b22), build its PHP 8.3 JSPI module using the same O2 script. Set `MYSQLND_UNICODE_MODULE` to the directory containing its manifest and `MYSQLND_UNICODE_COPY` to a separate installed copy with `scan,classify,expressions,functions,collations,unicode` enabled by that checkout's `enable.php`. Replace the `-c` suffix with `-u7`. The probe requires both the native comparison counter and the native scalar fold counter to increase.

The separate Node control for loading all four side modules needs a MySQL-free Node runtime. Build `sh static.sh control node jspi` in `$HARNESS`, set `MYSQLND_NODE_CONTROL` to its absolute `build/native-wasm/control-node-jspi` directory and run `node run.mjs node dynamic-both`. The stock host is never given conflicting frontend modules.

## Static browser builds

Use the same inputs for the matched control and each variant. Run these commands from `tests/native/mysqlnd-wasm`. The build stages the Playground Dockerfiles and extensions in a temporary directory. It exports the paired PHP loader and WASM locally. It never tags or publishes an image.

```sh
export WASM_BUILD_JOBS=2
for mode in jspi asyncify; do
  make static RUNTIME=none MODE="$mode" BRIDGE=off
  for frontend in mysqli pdo_mysql both; do
    make static RUNTIME="$frontend" MODE="$mode" BRIDGE=plugin
  done
  make static RUNTIME=both MODE="$mode" BRIDGE=plus
done
cd "$BUILD/runner"
MYSQLND_CHECK=1 node run.mjs chromium static-both
WASM_MODE=asyncify node run.mjs firefox static-both-pdo-c
WASM_MODE=asyncify node run.mjs webkit static-mysqli
node run.mjs safari static-both-c
```

`BRIDGE=plus` links the accelerator too. A generated header exposes the plugin's module entry for the PHP build system. The matched control omits the three MySQL modules and the bridge. All builds retain the same SQLite, WebAssembly stack, PHP optimization and optional extension settings. A recent BuildKit can cap each RUN step with `WASM_BUILD_MEMORY=2800m`. The unmodified Playground recipe applies its own patches to OPcache, PHP file handling, Zend allocation and [mysqlnd localhost resolution](https://github.com/WordPress/wordpress-playground/blob/baf0247dacde173b27df990fe8b7bd1b93588cd6/packages/php-wasm/compile/php/apply-mysqlnd-patch.sh). The plugin requires zero additional php-src patches and accepts only its explicit lab host. Use `WASM_MODE=asyncify` on JSPI-capable browsers to load a genuine Asyncify binary through `@php-wasm/universal`. Safari uses the browser adapter's own selection via an isolated WebDriver window. WebKit under Playwright is a separate target.

## Measurement protocol

Start in `$BUILD/runner`. Keep other builds and benchmarks idle throughout each series.

```sh
node bench.mjs node 8.3 portable stock stock-pdo stock-c stock-pdo-c > ../node.json
node bench.mjs chromium 8.3 portable dynamic-mysqli dynamic-pdo_mysql dynamic-both dynamic-both-pdo dynamic-both-c dynamic-both-pdo-c > ../web.json
WASM_MODE=asyncify node bench.mjs chromium 8.3 static-none static-both static-both-c > ../asyncify.json
node report.mjs ../node.json ../web.json ../asyncify.json
```

The first backend is the reference. Ten fresh cold sessions alternate order. Two further independent sessions per backend, one per order, discard three warm-up batches and retain 15 batches and 15 subsequent requests each. The fixture creates 1,000 deterministic labels and checks translator entry, a direct query, an uncommitted write seen via the same SQLite handle, rollback, duplicate key mapping, a committed insert and the reopened row count. The browser restores only the SQLite file into a fresh runtime on reload. Every backend uses DELETE journal and FULL synchronous settings.

Each batch checks all 100 varying primary-key lookups and all 100 parameterized lookups. The portable case calls Engine and its binder. The PDO case keeps a native statement with emulation disabled, then enables emulation for subsequent text queries. The mysqli case binds a variable by reference. Results must be identical. These tests estimate frontend overhead. Actual application measurements must use the corresponding PHP adapters and application workflows.

Cold totals include loading the runtime and executing the first PHP request. They exclude launching the browser, building the JS test harness and copying PHP fixtures. Separate profiles measure buffered gzip decoding, compilation, instantiation and a minimal PHP request. The server uses loopback. `WASM_CACHE=1` counts actual gzip HTTP response bodies for runtime assets, excluding fixtures and headers. Do not mix profiling, cache, corpus or client-contract probes into timing runs.

Size totals include the complete PHP WASM binary, its generated JS loader, every selected JSPI side module and manifest and the browser runner's bundled JavaScript. They exclude PHP application data and the external Node installation. Compression is per asset, gzip level 9 and Brotli quality 6. The reported PHP peak is per request. Linear memory is sampled heap capacity and can include unused space. Browser RSS is unmeasured. Use the matched custom control for static deltas, and each platform's stock portable runtime for dynamic deltas.

The separate `php_payload` field includes the installed library, translator and optional plugin session in one sorted PHP source file map encoded as JSON. It excludes fixtures, application data and bootstrap settings. It supplies a stable source-size reference independent of the packaging used by each Playground.

## Initial linkage evidence

The [binary inventory](results/linkage.json) comes from an Apple Silicon host running Node 26.15.1 and the pinned arm64 Docker compiler. A fresh side-module build took 103.84 seconds with a warm image cache and concurrent work. The four binaries and manifests matched the previous test artifacts byte for byte. This observation is for reproducibility, not a build-time guarantee.

| JSPI host and client | Extra raw bytes | Extra gzip bytes | Extra Brotli bytes |
|---|---:|---:|---:|
| Stock Node, both clients built in | 9,349 | 4,519 | 4,386 |
| Stock web, mysqli | 266,259 | 88,718 | 80,564 |
| Stock web, PDO MySQL | 172,196 | 66,563 | 60,659 |
| Stock web, both clients | 282,793 | 95,867 | 87,391 |

These are complete side-module increments over the corresponding stock runtime. They include every required manifest. The common PHP session costs another 4,443 raw bytes or 1,590 gzip bytes as a standalone file. The accelerator is optional. Since the dynamic modules are independent, apps can share one stock runtime, the same mysqlnd and the same plugin while loading only their own frontend.

With the library at [7e7cea5](https://github.com/erseco/mysql-shim/commit/7e7cea50ff155777200bf789a33a9b8343d28f7d), the 100-reopen contract passed in Chromium, Firefox, WebKit and installed Chrome on stock JSPI with both official clients. The same browsers also passed with a custom Asyncify build containing both clients, the plugin and the accelerator. These checks cover the database layer. They do not measure complete Playground workflows.

The clean build at `67e81375c1843a01a26e8b757941d4e6e31fea1c` ran the portable reference against each frontend in Node and Chromium. Each frontend matched 24,735 statements including 73 errors. Both SAPIs passed the original 100-reopen contract on both hosts. Chromium, Firefox and WebKit additionally passed the 15 browser cases covering the portable engine, either client and both clients in isolated instances.
