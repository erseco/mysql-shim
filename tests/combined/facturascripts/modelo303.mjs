// The one plugin of the list that computes with DECIMAL in its statements: Modelo303 reads
// ROUND(CAST(SUM(…) AS DECIMAL(20, 6)), 2) from the ledger. The tax return of the quarter of the
// invoice of the core flow, its amounts on the page and the accounting entry that it makes:
//
//   node modelo303.mjs <host checkout> <base URL> <arm> <plugin ZIP> <output json> [browser]
import { writeFileSync } from "node:fs";
import { boot, buildProbe, fillInvoice, INVOICE, launch, newLogs, open, openSite, probe, reload, remote, save, stagePlugin } from "./lib.mjs";
import { SEED } from "./renewals.mjs";

const [, , host, base, arm, zip, output, browserName = "chromium"] = process.argv;
if (!output) throw new Error("usage: modelo303.mjs <host> <base URL> <arm> <plugin ZIP> <output json> [browser]");
const STEPS = {
  barcodes: ["UPDATE variantes SET codbarras = referencia"],
  invoice: INVOICE.statements,
  sums: ["SELECT p.codsubcuenta, p.iva, ROUND(CAST(SUM(p.baseimponible) AS DECIMAL(20, 6)), 2), ROUND(CAST(SUM(p.haber) AS DECIMAL(20, 6)), 2) FROM partidas p JOIN asientos a ON a.idasiento = p.idasiento WHERE a.operacion IS NULL OR a.operacion = '' GROUP BY p.codsubcuenta, p.iva ORDER BY p.codsubcuenta, p.iva"],
  entry: ["SELECT a.concepto, a.importe, p.codsubcuenta, p.debe, p.haber FROM asientos a JOIN partidas p ON p.idasiento = a.idasiento ORDER BY a.idasiento, p.codsubcuenta, p.idpartida",
    "SELECT periodo, bloquear, idasiento IS NOT NULL FROM regularizacionimpuestos"],
};
const pluginZip = stagePlugin(host, `${arm}-modelo303-zip`, zip, "Modelo303.zip");
const probeZip = buildProbe(host, `${arm}-modelo303`, STEPS);
const browser = await launch(host, browserName);
const site = await openSite(browser, base);
const result = { arm, browser: browserName };
const read = async (step) => (await probe(site, { step })).answers;
// Only the amounts of the page, in its order.
const amounts = async () => {
  await open(site, "/EditRegularizacionImpuesto?code=1");
  return remote(site).locator("body").evaluate((body) => [...body.querySelectorAll("td, input")].flatMap((element) => (element.tagName === "INPUT" ? element.value : element.textContent).match(/-?\d[\d.]*[.,]\d+/gu) ?? []));
};
try {
  await boot(site, { landingPage: "/", plugins: [pluginZip, probeZip].map((path) => new URL(path, base).href), seed: SEED });
  const first = await probe(site, {});
  Object.assign(result, { php: first.php, library: first.library?.sha256 ?? null, server_info: first.library?.server_info ?? null });
  await read("barcodes");
  await open(site, "/EditFacturaCliente?codcliente=000001");
  const form = await fillInvoice(site);
  result.invoice_saved = (await save(site, () => form.getByRole("button", { name: "Guardar" }).last().click(), /F\d{4}A1/u)).ui;
  result.invoice = await read("invoice");
  await open(site, "/EditRegularizacionImpuesto");
  const edit = remote(site).locator("#formEditRegularizacionImpuesto");
  await edit.locator('select[name="periodo"]').selectOption("T4");
  const saved = await save(site, () => edit.locator('button[type="submit"].btn-primary:not([onclick])').first().click(), /correctamente/u);
  Object.assign(result, { saved: saved.ui, errors: saved.errors });
  result.sums = await read("sums");
  result.amounts_on_the_page = await amounts();
  result.entry_made = await remote(site).locator("body").evaluate(async () => {
    const data = new FormData();
    for (const [key, value] of Object.entries({ multireqtoken: document.querySelector('input[name="multireqtoken"]')?.value ?? "", action: "create-accounting-entry", code: "1" })) data.append(key, value);
    return (await fetch("EditRegularizacionImpuesto?code=1", { method: "POST", body: data })).status;
  });
  result.entry = await read("entry");
  result.amounts_after_the_entry = await amounts();
  await reload(site);
  result.equal_after_the_reload = JSON.stringify([result.entry, result.sums === null]) === JSON.stringify([await read("entry"), false]) && JSON.stringify(result.amounts_after_the_entry) === JSON.stringify(await amounts());
  const logged = await newLogs(site, {});
  Object.assign(result, { logged_errors: logged.errors, crashes: logged.crashes });
} finally {
  result.page_errors = [...new Set(site.pageErrors)].slice(0, 10);
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await browser.close();
}
console.log(`${arm} ${browserName}: invoice ${result.invoice_saved}, return ${result.saved}, entry HTTP ${result.entry_made}, ${result.amounts_on_the_page?.length} amounts on the page, equal after the reload: ${result.equal_after_the_reload}, ${result.logged_errors?.length} errors logged`);
