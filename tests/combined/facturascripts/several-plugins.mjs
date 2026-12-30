// Two checks that need more than one plugin or more than one visit, on a site whose browser
// keeps its storage in a directory:
//
//   node several-plugins.mjs <host checkout> <base URL> <arm> <plugins.json> <zip dir> <output json> [browser]
//
//   together   nine plugins enabled in one site: their tables and pages, the invoice of the
//              core flow with the nine active, a record of two of them, ledger and taxes
//   again      the browser is closed and started again, and the site opened at its address:
//              everything read once more, then a new record and one more reload
import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { buildProbe, fillInvoice, INVOICE, launch, messages, newLogs, open, openSite, probe, ready, reload, remote, save, stagePlugin, storeNow } from "./lib.mjs";
import { newRenewal, SEED } from "./renewals.mjs";

const [, , host, base, arm, manifestPath, zipDir, output, browserName = "chromium"] = process.argv;
if (!output) throw new Error("usage: several-plugins.mjs <host> <base URL> <arm> <plugins.json> <zip dir> <output json> [browser]");
const SET = ["Informes", "StockAvanzado", "Servicios", "Proyectos", "Comisiones", "PlazosPago", "QuickCreate", "CommandPalette", "ServiceRenewals"];
const manifest = JSON.parse(readFileSync(manifestPath, "utf8"));
const plugins = SET.map((name) => manifest.plugins.find((plugin) => plugin.name === name));
const CORE = ["facturascli", "lineasfacturascli", "asientos", "partidas", "recibospagoscli", "clientes", "productos", "variantes", "stocks", "ciudades", "codigos_postales", "users", "settings"];
const tables = [...plugins.flatMap((plugin) => plugin.tables), ...CORE];
const STEPS = {
  counts: tables.map((table) => `SELECT COUNT(*) FROM ${table}`),
  barcodes: ["UPDATE variantes SET codbarras = referencia"],
  invoice: INVOICE.statements,
  totals: [
    "SELECT iva, ROUND(SUM(pvptotal), 2), ROUND(SUM(pvptotal * iva / 100), 2) FROM lineasfacturascli GROUP BY iva ORDER BY iva",
    "SELECT ROUND(SUM(debe), 2), ROUND(SUM(haber), 2), COUNT(*) FROM partidas",
    "SELECT codserie, neto, totaliva, totalirpf, totalrecargo, total FROM facturascli ORDER BY idfactura",
  ],
  records: [
    "SELECT referencia, descripcion, precio FROM productos ORDER BY idproducto",
    "SELECT id, codcustomer, idproduct, title, service_identifier, idempresa, status, price_override FROM service_renewals ORDER BY id",
    "SELECT codcliente, nombre FROM clientes ORDER BY codcliente",
  ],
};
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const probeZip = buildProbe(host, `${arm}-several`, STEPS);
const zips = plugins.map((plugin) => stagePlugin(host, `${arm}-several`, join(zipDir, plugin.artifact_file), `${plugin.name}.zip`));
const profile = mkdtempSync(`${output}.profile-`);
const address = `/?blueprint=${Buffer.from(JSON.stringify({ landingPage: "/", plugins: [...zips, probeZip].map((path) => new URL(path, base).href), seed: SEED })).toString("base64url")}&scope=${crypto.randomUUID()}`;
const result = { arm, browser: browserName, plugins: plugins.map((plugin) => `${plugin.name} ${plugin.artifact_version}`), started_at: new Date().toISOString(), stages: {}, sql_errors: [], app_errors: [], crashes: [] };
const state = {};
let site;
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
const start = async () => {
  site = await openSite(await launch(host, browserName, [], profile), base);
  await site.page.goto(address);
  // The address box is enabled in the page as it is served, and disabled when the start begins:
  // with a stored profile WebKit was seen in between.
  await site.page.waitForFunction(() => document.querySelector("#site-frame")?.src.includes("remote.html"), null, { timeout: 60_000 });
  await ready(site);
};
const everything = async () => {
  const read = {};
  for (const step of ["counts", "invoice", "totals", "records"]) read[step] = (await probe(site, { step })).answers;
  read.counts = Object.fromEntries(tables.map((table, index) => [table, read.counts?.[index]?.[0]?.[0] ?? read.counts?.[index]]));
  return read;
};
let before;
try {
  await stage("install", async () => {
    await start();
    const answer = await probe(site, {});
    Object.assign(result, { php: answer.php, library: answer.library?.sha256, server_info: answer.library?.server_info, versions: answer.versions });
    const missing = SET.filter((name) => !answer.enabled?.includes(name));
    return { status: missing.length ? "fail" : "pass", missing };
  });
  await stage("rebuild", async () => {
    await open(site, "/AdminPlugins");
    const answered = site.page.waitForResponse((response) => /action=rebuild/u.test(response.url()), { timeout: 90_000 });
    await remote(site).locator('a[href*="action=rebuild"]').first().click();
    const response = await answered;
    await remote(site).locator("body").waitFor({ state: "attached" });
    const shown = await messages(site);
    return { status: response.status() === 200 && !shown.crash ? "pass" : "fail", errors: shown.errors, crash: shown.crash };
  });
  await stage("schema", async () => {
    const bad = [];
    for (const plugin of plugins) {
      const answer = await probe(site, { models: plugin.name });
      for (const model of answer.models ?? [{ thrown: answer.thrown ?? answer.unparsed ?? "no answer" }]) if (model.thrown || (model.table && !model.exists)) bad.push({ plugin: plugin.name, ...model });
    }
    return { status: bad.length ? "fail" : "pass", bad };
  });
  await stage("pages", async () => {
    const pages = [...new Set([...plugins.flatMap((plugin) => pagesOf(plugin)), "Dashboard", "ListFacturaCliente", "ListProducto", "ListCliente", "ListAsiento", "ListPais"])];
    const bad = [];
    for (const page of pages) {
      const http = await open(site, `/${page}`, 90_000).catch((error) => String(error).split("\n")[0]);
      const shown = await messages(site);
      if (http !== 200 || shown.crash || shown.blank) bad.push({ page, http, crash: shown.crash, blank: shown.blank });
    }
    return { status: bad.length ? "fail" : "pass", visited: pages.length, bad };
  });
  await stage("invoice", async () => {
    await probe(site, { step: "barcodes" });
    await open(site, "/EditFacturaCliente?codcliente=000001");
    const form = await fillInvoice(site);
    const saved = await save(site, () => form.getByRole("button", { name: "Guardar" }).last().click(), /F\d{4}A1/u);
    const rows = (await probe(site, { step: "invoice" })).answers;
    return { status: saved.ui === "pass" && equal(rows, INVOICE.expected("000001")) ? "pass" : "fail", ui: saved.ui, errors: saved.errors, rows };
  });
  await stage("record of QuickCreate", async () => {
    await open(site, "/EditFacturaCliente?code=1");
    const answer = await remote(site).locator("body").evaluate(async () => {
      const data = new FormData();
      for (const [key, value] of Object.entries({ multireqtoken: document.querySelector('input[name="multireqtoken"]')?.value ?? "", action: "create-product", referencia: "QUICK-1", descripcion: "Producto rápido ñ", precio: "4.5", codimpuesto: "IVA21", ventasinstock: "TRUE" })) data.append(key, value);
      const response = await fetch("QuickCreateAction", { method: "POST", body: data });
      return { http: response.status, text: (await response.text()).slice(0, 300) };
    });
    const rows = (await probe(site, { step: "records" })).answers[0];
    return { status: answer.http === 200 && rows.some((row) => equal(row, ["QUICK-1", "Producto rápido ñ", "4.5"])) ? "pass" : "fail", ...answer };
  });
  await stage("record of ServiceRenewals", async () => {
    const saved = await newRenewal(site, "Dominio ñ", "uno.example");
    const rows = (await probe(site, { step: "records" })).answers[1];
    return { status: saved.ui === "pass" && rows.length === 1 && rows[0][3] === "Dominio ñ" ? "pass" : "fail", ui: saved.ui, errors: saved.errors, alerts: saved.alerts, rows };
  });
  await stage("reload", async () => {
    before = await everything();
    await reload(site);
    const after = await everything();
    return { status: equal(before, after) ? "pass" : "fail", equal: Object.fromEntries(Object.keys(before).map((key) => [key, equal(before[key], after[key])])) };
  });
  await stage("closed and opened again", async () => {
    before = await everything();
    result.values = before;
    await storeNow(site);
    await site.context.close();
    await start();
    const after = await everything();
    const answer = await probe(site, {});
    await open(site, "/ListFacturaCliente");
    const listed = await remote(site).locator("#formListFacturaCliente tr.clickableListRow").count();
    const kept = Object.fromEntries(Object.keys(before).map((key) => [key, equal(before[key], after[key])]));
    // What differs, if anything: a site that was installed again would have none of the records.
    const different = Object.keys(before.counts).filter((table) => before.counts[table] !== after.counts[table]).map((table) => `${table}: ${before.counts[table]} -> ${after.counts[table]}`);
    return { status: Object.values(kept).every(Boolean) && listed === 1 && answer.library?.sha256 === result.library ? "pass" : "fail", kept, different, invoices_listed: listed, library: answer.library?.sha256, enabled: answer.enabled?.length };
  });
  await stage("a new record after it", async () => {
    const saved = await newRenewal(site, "Alojamiento", "dos.example");
    await reload(site);
    const rows = (await probe(site, { step: "records" })).answers[1];
    return { status: saved.ui === "pass" && equal(rows.map((row) => [row[0], row[3]]), [["1", "Dominio ñ"], ["2", "Alojamiento"]]) ? "pass" : "fail", ui: saved.ui, errors: saved.errors, rows };
  });
} finally {
  result.console = [...new Set(site?.console ?? [])].filter((line) => !/ERR_BLOCKED_BY_CLIENT|ERR_NAME_NOT_RESOLVED/u.test(line)).slice(0, 20);
  result.page_errors = [...new Set(site?.pageErrors ?? [])].slice(0, 20);
  result.finished_at = new Date().toISOString();
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await site?.context.close().catch(() => {});
  rmSync(profile, { recursive: true, force: true });
}
const failed = Object.entries(result.stages).filter(([, entry]) => entry.status !== "pass").map(([name]) => name);
console.log(`${arm} ${browserName}: ${Object.keys(result.stages).length - failed.length}/${Object.keys(result.stages).length} stages, ${result.sql_errors.length} SQL errors, ${result.crashes.length} crashes${failed.length ? `; failed: ${failed.join(", ")}` : ""}`);
process.exitCode = failed.length ? 1 : 0;

// The pages that a plugin ships, without the ones that only answer an action.
function pagesOf(plugin) {
  const skip = new Set(["QuickCreateAction"]);
  return execFileSync("unzip", ["-Z1", join(zipDir, plugin.artifact_file)], { encoding: "utf8" }).split("\n").filter((file) => /^[^/]+\/Controller\/[^/]+\.php$/u.test(file)).map((file) => file.split("/").pop().replace(/\.php$/u, "")).filter((name) => !name.startsWith("Api") && !skip.has(name));
}
