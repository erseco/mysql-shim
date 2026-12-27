# Native Unicode collation experiment

This opt-in experiment compares seven ways to sort and search mixed text. [Results and limitations](results.md) include the discrepancies against two reference servers. Nothing in this directory changes a published package, the application defaults or a user's indexes.

## Test the optional extension

Use a fresh disposable checkout and the [accelerator prerequisites](../accelerator/). The earlier hybrid behavior remains the default in that harness. The optional module needs the same SQLite library as PDO and the same PHP minor and mbstring case map as the target runtime.

~~~sh
composer install
a=tests/native/accelerator
u=tests/native/unicode
make -C "$a" test
extension="$PWD/build/native/modules/mysql_sqlite_bridge.so"
~~~

The Makefile builds `weights.h` by asking `Accents::fold` for the weight of each Unicode scalar value. Only changed blocks of 32 codepoints occupy the weight table. A zero block number means identity. The generator rejects unrepresentable expansions or cross-plane mappings. Compilation rejects a header from a different PHP minor.

The comparator streams two explicit byte ranges without allocating keys or calling PHP. It retains embedded NUL, the dotted-I contraction, Spanish ñ and traditional ch and ll. Other locale rules and accent-sensitive aliases stay in PHP. Binary aliases retain byte ordering. `native_unicode` counts folded comparisons including ASCII. `native_folds` counts non-ASCII scalar folds. `unicode` counts individual calls back into PHP, including functions other than `mysql_fold`.

For the comparison, set `php_src` to a clean portable checkout and `hybrid_src` to a separate checkout of the hybrid accelerator. See the [pinned revisions](data/context.json). Run these commands from this experiment's root.

~~~sh
for copy in portable hybrid weights tables; do
  sh "$php_src/bin/build-dist.sh" "$PWD/build/$copy"
done
php "$hybrid_src/tests/native/accelerator/enable.php" build/hybrid
php "$a/enable.php" build/weights scan,classify,expressions,collations,unicode
php "$a/enable.php" build/tables scan,classify,expressions,functions,collations,unicode
make -C "$hybrid_src/tests/native/accelerator" build BUILD="$PWD/build/hybrid-extension"
hybrid="$PWD/build/hybrid-extension/modules/mysql_sqlite_bridge.so"
php "$u/check.php" build/portable php
php -d extension="$hybrid" "$u/check.php" build/hybrid hybrid
php -d extension="$extension" "$u/check.php" build/weights native
php -d extension="$extension" "$u/check.php" build/tables native-functions
php "$u/check.php" build/weights php
~~~

`collations,unicode` selects flag 6 at connection open. Use this flag with existing PHP expression indexes. Adding `functions` selects flag 7, accelerating the `mysql_fold` scalar too. Its numeric types and NULL handling follow the earlier accelerator. The C functions retain their non-deterministic registration. Keep flag 7 off for schemas with expression indexes. A missing extension leaves the portable implementation active. The tests reject unexpected fallback. Never retry a failed write through another backend.

The installer compares `Accents.php` and `Collations.php` with the checkout supplying the generator. Keep mbstring in UTF-8 with its default question-mark substitution. An accelerated open rejects other settings. Changing these settings during use, reusing tables with a different PHP case map or changing the accent rules can change comparator results. Before changing weights, check for collisions under new uniqueness rules. Rebuild affected indexes under exclusive application control after resolving collisions. The fixture verifies both successful `REINDEX` and failure when changed equality would create a duplicate.

To reproduce a real uniqueness collision, run from PHP 8.4 and set `php83bin` to the directory containing PHP 8.3 and its matching build tools. Both interpreters must use the same SQLite. The test only opens its own temporary file and requires both case maps to reproduce the recorded difference.

~~~sh
PATH="$php83bin:$PATH" make -C "$a" build BUILD="$PWD/build/earlier"
earlier="$PWD/build/earlier/modules/mysql_sqlite_bridge.so"
php "$u/cross-version.php" build/weights "$php83bin/php"
php -d extension="$extension" "$u/cross-version.php" build/weights "$php83bin/php" "$earlier"
~~~

## Reference servers and alternative libraries

The live reference uses two disposable, already cached `mysql:8.4` and `mariadb:11.8` images, generated credentials, loopback-only ports and temporary tables. Use PHP with PDO MySQL enabled.

~~~sh
sh "$a/reference.sh" "$extension" build/tables
~~~

Optional comparisons require existing ICU via `pkg-config icu-i18n` and a local `utf8proc` source directory at [2.11.3](https://github.com/JuliaStrings/utf8proc/tree/e5e799221b45bbb90f5fdc5c69b6b8dfbf017e78). Keep the [MIT and Unicode notices](https://github.com/JuliaStrings/utf8proc/blob/e5e799221b45bbb90f5fdc5c69b6b8dfbf017e78/LICENSE.md) with any separately built artifacts. Neither dependency ships here.

~~~sh
sh "$u/libraries.sh" "$utf8proc"
libraries="$PWD/build/unicode-libraries/modules/mysql_sqlite_bridge.so"
icu="$PWD/build/unicode-icu/modules/mysql_sqlite_bridge.so"
utf="$PWD/build/unicode-utf8proc/modules/mysql_sqlite_bridge.so"
sh "$a/reference.sh" "$libraries" build/tables
~~~

These separate builds accept only in-memory bridge connections. The live comparison uses both libraries, with distinct names for ICU primary strength in root, modern Spanish and traditional Spanish, and for utf8proc case folding, canonical decomposition and combining-mark stripping. Any library error invalidates the run. The timing runs load each library separately.

## Paired measurements

Use Node 26 and the same PHP, SQLite, compiler settings and installed sources for each pair. The final two module arguments are optional.

~~~sh
node "$u/run.mjs" build/portable build/hybrid build/tables "$hybrid" "$extension" "$icu" "$utf" > build/sorts.json
~~~

Each block reverses process order on the same deterministic mixed text. A separate 10,000-row ASCII control uses only printable ASCII. SQLite uses an in-memory database, in-memory temporary storage and one insert transaction. Each sort fetches every ordered id. A warm-up precedes the timed samples. Indexed searches run in batches of 100. Every sample checks the ordered ids outside its timer. Callback profiling runs after timing. CLI startup includes starting and terminating a fresh process. Open includes autoloading the package and creating its connection.

For application searches, set `profile` to `tests/native/profile` from the separate profiling experiment. Only use trusted synthetic traces. Never publish inputs, snapshots or individual query hashes.

~~~sh
php "$u/observed.php" build/portable "$trace"
node "$u/search.mjs" "$profile" "$trace" "$database" build/portable build/hybrid build/tables "$hybrid" "$extension"
~~~

The probe replays the original request boundaries through portable PHP. It then reopens a temporary copy of the committed final database with `query_only` enabled. An optional last argument names a private scratch directory to cache that database between runs. Its trace, Engine and snapshot hashes and database name are checked on reuse. Remove the directory after testing.

The warm reads reuse recorded SELECTs containing LIKE, MATCH, REGEXP or RLIKE, omitting INTO and multiple statements. These measurements reflect the final database state. A digest covers every ordered answer and SQL error across iterations and variants. Only successful calls contribute to the elapsed query time. Counts and errors are reported separately.

After timing, separate instrumented copies count the SQLite callbacks registered through the bridge's PHP scalar and comparison helpers. The total adds native calls back to PHP. The count of PHP scalar folds is a subset of PHP scalar calls. The diagnostic process repeats the warm-up and verifies the answers and native counters against the timed copy. If the total number of scalar calls differs between PHP and the hybrid, one more diagnostic removes the deterministic flag from the four corresponding PHP functions.

## PHP-WASM

Set `wasm_src` to the pinned PHP-WASM experiment checkout. Follow its setup instructions for Node, Docker and JSPI. Use PHP 8.3 with mbstring for header generation. The wrapper stages a copy of the compiler, including the additional headers. No changes are made to the compiler checkout's source files.

~~~sh
compiler="$wasm_src/tests/native/wasm"
(cd "$compiler" && npm ci && sh build.sh 8.3 2)
export PHP83=php8.3
for variant in tables icu utf8proc; do
  sh "$u/wasm-build.sh" "$compiler" "$variant" "$utf8proc"
done
runner=build/wasm-tables/tests/native/unicode
old="$wasm_src/build/native-wasm/O2"
tables=build/wasm-tables/build/native-wasm/O2
icu_side=build/wasm-icu/build/native-wasm/O2
utf_side=build/wasm-utf8proc/build/native-wasm/O2
node "$runner/wasm.mjs" "$old" "$tables" build/weights build/tables "$icu_side" "$utf_side" > build/wasm.json
node "$runner/run.mjs" --wasm build/portable build/hybrid build/tables "$old" "$tables" "$icu_side" "$utf_side" > build/wasm-sorts.json
~~~

The stock symbol check inspects Node and web builds for JSPI and Asyncify. Execution here uses Node JSPI. The ICU side module targets the four public ICU 74 exports of the optional `intl` module in this pinned release. Changing that ABI requires a new check. The runtime timer starts after Node imports and includes local runtime loading, extension installation and PHP configuration. Staging copies the installed PHP files into the virtual filesystem. The measurements exclude network requests and browser rendering.
