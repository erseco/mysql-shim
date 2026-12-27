# Streaming an EasyAdmin table export through mysqlnd

## Scope

EasyAdmin 3.4.55 uses the MySQL buffering attribute and then calls `PDO::query` on a whole table. The #38 backend returns error 1235. The replacement PDO driver returns IM001 for the option. The portable adapter exports the test rows after the host substitutes a numeric constant, but reads the result into PHP first.

This experiment adds one path to #38. It keeps `mysqli` and `pdo_mysql` unmodified. The caller still has to opt into the isolated bridge, patch a **disposable** copy of the library, request a text-protocol result and use the exact form ``SELECT * FROM `item``` with a quoted ASCII table name. Other unbuffered text queries still fail with 1235. Native prepared statements use the previous buffered path.

The driver learns whether the consumer wants to buffer **after** it has issued the query. The [lab-only patch](cursor.patch) lets `Result::read` return metadata and a pending PDO statement for a direct read on the original connection. The PHP session restores the flag even on an exception. Translated queries retain their existing behavior.

* `store_result` reads that same cursor into the existing row format. No second execution is needed.
* `use_result` attaches mysqlnd's unbuffered cursor and requests one numeric row at a time. The text protocol still converts numbers and reports byte lengths. The result holds a mysqlnd reference until the stock destructor runs.
* Closing an export early releases the statement. A concurrent command on that connection gets error 2014. A read failure becomes 1105 and never looks like a successful partial export. SQLite errors during initial execution retain the engine's normal mapping.

## Reproduce

Follow the [native build](README.md#reproduce) to create `tmp`, `module` and `n`. To use the comparison baseline, create `"$tmp/dist"` with `bin/build-dist.sh` from commit `7e7cea50ff155777200bf789a33a9b8343d28f7d` instead. Use a fresh directory for each run.

```sh
cp -R "$tmp/dist" "$tmp/export"
patch -d "$tmp/export" -p1 --fuzz=0 <"$n/cursor.patch"
for case in check cursor memory; do
    php -d mysqli.allow_persistent=0 -d memory_limit=256M -d extension="$module" \
        "$n/$case.php" "$tmp/export"
done
python3 "$n/worker.py" /path/to/php-fpm "$module" "$tmp/export"
```

The cursor test counts visits to a view to detect eager reads even when the client fetches just one row. It injects an overflow on row two, exercises byte lengths, early closure, disconnect, concurrent commands, restoring buffering and reference release. The worker leaves a cursor open while another connection has an uncommitted write at shutdown. The memory check hashes every typed row in order, compares both paths, and requires one pull per row plus EOF. PHP 8.1 reports a null memory delta because it cannot reset the peak mid-request.

For PHP-WASM, use the [#42 build](https://github.com/erseco/mysql-shim/pull/42) with `PLUGIN` pointing at this branch's `tests/native/mysqlnd`. Rebuild `mysqlnd_bridge`, keeping the official modules and their manifests. Run its `make stage` with this same `PLUGIN`. From the staged runner use the following commands.

```sh
export MYSQLND_DIST="$tmp/export" MYSQLND_CHECK=0 MYSQLND_CURSOR=1 MYSQLND_INT64=1
node run.mjs node stock
for browser in chromium firefox webkit chrome; do
    node run.mjs "$browser" dynamic-both
done
```

For the application probe, follow the [#40 Omeka setup](https://github.com/erseco/mysql-shim/pull/40) at `796d258ca6d53cabcb17c04f55fb413f57df9679`. Prepare the stock control using `BRIDGE_DIST="$tmp/export"`, then run its `driver.mjs` with `mysqlnd`, the newly compiled modules directory and this branch's `Session.php`. Qualify the result against #33, stage `extras.mjs` with the locked add-on inputs and run `node run.mjs "$extra" chromium export`. Rebuild any worker **before** staging local inputs. A clean worker build removes the test modules and add-ons. The authenticated PHP fixture calls the real `DatabaseBackup::exportTableData` method on a synthetic item table. It discards the chunks and checks the insert marker, completion and at least two unbuffered pulls.

## Evidence and limits

[Measurements](data/cursors.json) cover only this experiment. On PHP 8.4.29, 20,000 rows with a 1,024-byte text column required 30,474,024 extra bytes of peak PHP allocation while buffering and 23,384 while streaming. Both measurements repeated on macOS ARM64 with SQLite 3.55.0 and Debian ARM64 with SQLite 3.46.1. The source database was already in memory and identical for both paths. These deltas exclude the SQLite heap and resident memory outside Zend.

The application test passed with the official DBAL driver in Omeka S 4.3.0 on Chromium, Firefox, WebKit and installed Chrome. It exercised the data writer for one table. Archive creation, restoration, other export modes and Safari remain unverified. No speed claim follows from the memory result.

The change adds 117 net C lines, 33 net session lines and patches in two library files, Engine and Result. The cursor plugin and manifest cost 4,968 gzip bytes. With mysqlnd and pdo_mysql the three modules and manifests cost 67,012 bytes. Adding mysqli brings that to 96,316. The session adds 2,017 bytes and the two patched PHP files add another 63 bytes relative to #33, counting each file separately at gzip level 9. The host, application, shared loader and test code are excluded from these increments.

Keep the experiment separate. One row per callback is a memory trade-off. The prototype adds lifecycle and version-specific code for one query shape. A maintainable, opt-in cursor interface in the portable library would need its own review, including the semantics of translated statements. Never install this test plugin in a shared runtime.
