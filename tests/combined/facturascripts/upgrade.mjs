// A plugin with data is replaced by its next release in the application's own upload form, in
// the Playground or on a real server (FS_NATIVE, see native.mjs):
//
//   node upgrade.mjs <host checkout> <base URL> <arm> <ZIP of ServiceRenewals 1.6> <ZIP of 1.7> <output json> [browser]
//
// ServiceRenewals 1.7 adds a column to a table of 1.6 (service_renewals.idempresa) with a
// foreign key to a table of the core, and its update() fills it in the rows that are there.
import { writeFileSync } from "node:fs";
import { boot, buildProbe, launch, messages, newLogs, open, openSite, probe, reload, remote, save, stagePlugin } from "./lib.mjs";
import { NATIVE } from "./native.mjs";
import { newRenewal, SEED } from "./renewals.mjs";

const [, , host, base, arm, before, after, output, browserName = "chromium"] = process.argv;
if (!output) throw new Error("usage: upgrade.mjs <host> <base URL> <arm> <old ZIP> <new ZIP> <output json> [browser]");
const STEPS = {
  columns: ["SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'service_renewals' ORDER BY ordinal_position"],
  keys: ["SELECT constraint_name FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'service_renewals' ORDER BY constraint_name"],
  rows: ["SELECT id, codcustomer, idproduct, title, service_identifier, expiration_date, price_override, status, notes FROM service_renewals ORDER BY id"],
  company: ["SELECT id, idempresa FROM service_renewals ORDER BY id"],
  others: ["SELECT COUNT(*) FROM service_renewal_cycles", "SELECT COUNT(*) FROM service_renewal_notifications", "SELECT COUNT(*) FROM service_renewal_profiles", "SELECT COUNT(*) FROM settings", "SELECT COUNT(*) FROM clientes", "SELECT COUNT(*) FROM productos"],
};
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const probeZip = buildProbe(host, `${arm}-upgrade`, STEPS);
const oldZip = stagePlugin(host, `${arm}-upgrade`, before, "ServiceRenewals.zip");
const result = { arm, browser: browserName, server: NATIVE ? "FacturaScripts on PHP-FPM with a MySQL server" : "FacturaScripts Playground", started_at: new Date().toISOString(), stages: {}, sql_errors: [], app_errors: [], crashes: [] };
const browser = await launch(host, browserName);
const site = await openSite(browser, base);
const state = {};
const read = async () => Object.fromEntries(await Promise.all(Object.keys(STEPS).map(async (step) => [step, (await probe(site, { step })).answers])));
const stage = async (name, body) => {
  const started = Date.now();
  let entry;
  try {
    entry = await body();
  } catch (error) {
    entry = { status: "fail", error: String(error).split("\n")[0].slice(0, 300) };
  }
  entry.ms = Date.now() - started;
  const logged = await newLogs(site, state).catch((error) => ({ errors: [], crashes: [], unreadable: String(error).slice(0, 200) }));
  for (const item of logged.errors) (item.channel === "database" || item.sql ? result.sql_errors : result.app_errors).push({ stage: name, ...item });
  for (const crash of logged.crashes) result.crashes.push({ stage: name, ...crash });
  if (logged.unreadable) entry.log_unreadable = logged.unreadable;
  result.stages[name] = entry;
  console.error(`  ${name}: ${entry.status} ${entry.error ?? ""} ${entry.ms} ms`);
};
let old;
try {
  await stage("install 1.6", async () => {
    await boot(site, { landingPage: "/", plugins: [oldZip, probeZip].map((path) => new URL(path, base).href), seed: SEED });
    const answer = await probe(site, { models: "ServiceRenewals" });
    Object.assign(result, { php: answer.php, library: answer.library?.sha256 ?? null, server_info: answer.library?.server_info ?? null });
    return { status: answer.versions?.ServiceRenewals === "1.6" && answer.enabled?.includes("ServiceRenewals") ? "pass" : "fail", version: answer.versions?.ServiceRenewals, models: answer.models };
  });
  await stage("two records", async () => {
    const saved = [await newRenewal(site, "Dominio ñ", "uno.example", { price_override: "15.5" }), await newRenewal(site, "Alojamiento", "dos.example")];
    old = await read();
    return { status: saved.every((entry) => entry.ui === "pass") && old.rows[0]?.length === 2 ? "pass" : "fail", ui: saved.map((entry) => entry.ui), errors: saved.flatMap((entry) => entry.errors), values: old };
  });
  await stage("upload 1.7", async () => {
    await open(site, "/AdminPlugins");
    const form = remote(site).locator("#f_add_plugins");
    await form.locator('input[type="file"]').setInputFiles(after);
    const answered = site.page.waitForResponse((response) => response.request().method() === "POST" && /AdminPlugins/u.test(response.url()), { timeout: 90_000 });
    await form.evaluate((element) => element.requestSubmit());
    const response = await answered;
    await remote(site).locator("body").waitFor({ state: "attached" });
    await site.page.waitForTimeout(800);
    const shown = await messages(site);
    const home = await open(site, "/ListServiceRenewal");
    const listed = await remote(site).locator("#formListServiceRenewal tr.clickableListRow").count();
    const answer = await probe(site, { models: "ServiceRenewals" });
    return { status: response.status() === 200 && !shown.crash && !shown.errors.length && home === 200 && listed === 2 && answer.versions?.ServiceRenewals === "1.7" ? "pass" : "fail",
      http: response.status(), alerts: shown.alerts, errors: shown.errors, crash: shown.crash, version: answer.versions?.ServiceRenewals, listed, models: answer.models };
  });
  await stage("the data after it", async () => {
    const now = await read();
    const kept = equal(old.rows, now.rows) && equal(old.others.slice(4), now.others.slice(4));
    const added = !old.columns[0].some((row) => row[0] === "idempresa") && now.columns[0].some((row) => row[0] === "idempresa");
    return { status: kept && added && equal(now.company, [[["1", "1"], ["2", "1"]]]) ? "pass" : "fail", rows_kept: kept, column_added: added, values: now };
  });
  await stage("save in 1.7", async () => {
    await open(site, "/EditServiceRenewal?code=1");
    const form = remote(site).locator("#formEditServiceRenewal").first();
    await form.locator('[name="title"]').first().fill("Dominio ñ renovado");
    const saved = await save(site, () => form.locator('button[type="submit"].btn-primary:not([onclick])').first().click(), /correctamente|successfully/u, 20_000);
    const third = await newRenewal(site, "Correo", "tres.example");
    const now = await read();
    return { status: saved.ui === "pass" && third.ui === "pass" && now.rows[0].length === 3 && now.rows[0][0][3] === "Dominio ñ renovado" ? "pass" : "fail", ui: [saved.ui, third.ui], sent: [saved.sent, third.sent], errors: [...saved.errors, ...third.errors], values: now };
  });
  await stage("reload", async () => {
    const kept = await read();
    await reload(site);
    const now = await read();
    const answer = await probe(site, {});
    // The Playground puts back the ZIP of its blueprint: the files are those of 1.6 again, and the
    // core then drops the foreign key that 1.6 does not declare. The rows and columns stay.
    const different = Object.keys(kept).filter((name) => !equal(kept[name], now[name]));
    return { status: different.every((name) => name === "keys") ? "pass" : "fail", version_of_the_files: answer.versions?.ServiceRenewals, different: Object.fromEntries(different.map((name) => [name, { before: kept[name], after: now[name] }])) };
  });
} finally {
  result.page_errors = [...new Set(site.pageErrors)].slice(0, 20);
  result.finished_at = new Date().toISOString();
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await browser.close();
}
const failed = Object.entries(result.stages).filter(([, entry]) => entry.status !== "pass").map(([name]) => name);
console.log(`${arm} ${browserName}: ${Object.keys(result.stages).length - failed.length}/${Object.keys(result.stages).length} stages, ${result.sql_errors.length} SQL errors, ${result.crashes.length} crashes${failed.length ? `; failed: ${failed.join(", ")}` : ""}`);
process.exitCode = failed.length ? 1 : 0;
