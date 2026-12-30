// Which library answers in each browser: the driver class, the Engine file,
// the checksum of the PHP files that are installed in the browser's file
// system, and the number of statements that the engine executed.
//
//   node runtime-proof.mjs --arm <arm> --base http://127.0.0.1:8285 --name b0 \
//        --out <directory> [--browsers chromium,firefox,webkit] [--expect <sha256>]
import { join } from "node:path";
import { launch, libraryProof, observer, openSite, options, prepareInputs, writeJson } from "./harness.mjs";

const given = options({ browsers: "chromium,firefox,webkit" });
prepareInputs(given.arm);
const results = [];
for (const browserName of given.browsers.split(",")) {
  const browser = await launch(given.arm, browserName);
  const row = { arm: given.name, browser: browserName, version: browser.version() };
  try {
    const site = await openSite(browser, {
      arm: given.arm,
      base: given.base,
      blueprint: { modules: [observer(given.base)], "x-playground": { landingPage: "/admin" } },
    });
    const first = await libraryProof(site);
    await site.request("/admin/item");
    const second = await libraryProof(site);
    Object.assign(row, first, {
      extensions: undefined,
      extension_count: first.extensions.length,
      boot_ms: site.bootMs,
      blocked_requests: site.network.blocked(),
      served_locally: site.network.captured(),
      console_errors: site.consoleErrors,
      // The counters are per PHP request: a second request has its own.
      statements_second_request: second.statements_executed,
      expected_sha256: given.expect ?? null,
      ok:
        first.driver === "MysqlSqliteBridge\\Doctrine\\Dbal2\\Driver" &&
        first.engine_file === "/www/omeka/mysql-shim/src/Engine.php" &&
        first.matches_source &&
        first.statements_executed > 0 &&
        (!given.expect || given.expect === first.installed_sha256),
    });
    await site.close();
  } catch (error) {
    row.ok = false;
    row.error = String(error.message);
  }
  await browser.close();
  results.push(row);
  console.log(JSON.stringify(row));
}
if (given.out) writeJson(join(given.out, "runtime-proof.json"), results);
process.exit(results.every((row) => row.ok) ? 0 : 1);
