// The core flows of FacturaScripts in the Playground, through its real pages, with the numbers
// read back from the database before and after a reload.
//
//   node core-flows.mjs <host checkout> <base URL> <arm> <output json> [chromium|firefox|webkit]
//
// The host checkout must be the one that the server at <base URL> serves. Each form keeps two
// verdicts: `ui` is the confirmation that the page shows after saving, and the read-back says
// what the database has. A saved record under a blank confirmation page is a persistence pass
// and a UI failure.
//
// PLAYGROUND_TRACE=<file> keeps the statements of the session, when the arm was built with a
// copy of the library that its tests/workload/instrument.php has instrumented (never the arm
// that is measured): each line has the flow, the statement, the path it took and its result.
import { writeFileSync } from "node:fs";
import { boot, buildProbe, fillInvoice, INVOICE, launch, newLogs, open, openSite, probe, probeText, reload, remote, save as saveOn } from "./lib.mjs";

const [, , host, base, arm, output, browserName = "chromium"] = process.argv;
if (!output) throw new Error("usage: core-flows.mjs <host> <base URL> <arm> <output json> [browser]");

const NAME = "Fabricante O'Brien ñ";
const PRODUCTS = INVOICE.products;
// What MySQL 8.4 stores for this invoice and its credit note: the figures of the host's own
// tests/e2e/mysql-shim.spec.mjs and of the earlier credit fixture.
const EXPECTED = {
  invoice: INVOICE.expected("1"),
  credit: [
    [["R", "-92.28", "-15.26", "-107.54"]],
    [["0001", "-3", "19.99", "0", "21", "-59.97"], ["1", "-7", "1.35", "0", "4", "-9.45"], ["01", "-2", "12.7", "10", "10", "-22.86"]],
    [["4300000001", "0", "107.54"], ["4770000004", "0.38", "0"], ["4770000010", "2.29", "0"], ["4770000021", "12.59", "0"], ["7080000000", "92.28", "0"]],
    [["2", "0", "0", "0"]],
  ],
};
const STEPS = {
  imports: ["paises", "provincias", "ciudades", "codigos_postales", "impuestos", "formaspago", "series", "divisas", "cuentas", "subcuentas", "ejercicios", "empresas", "almacenes", "productos", "variantes"]
    .map((table) => `SELECT COUNT(*) FROM ${table}`),
  zipcodes: ["SELECT COUNT(*), COUNT(DISTINCT number, idciudad), MIN(number), MAX(number) FROM codigos_postales"],
  manufacturer: ["SELECT codfabricante, nombre FROM fabricantes ORDER BY codfabricante"],
  customer: ["SELECT codcliente, nombre, cifnif, regimeniva FROM clientes ORDER BY codcliente",
    "SELECT COUNT(*) FROM contactos WHERE codcliente IS NOT NULL"],
  products: ["SELECT p.referencia, p.descripcion, p.codimpuesto, p.precio, v.precio FROM productos p JOIN variantes v ON v.idproducto = p.idproducto WHERE p.referencia IN ('0001', '1', '01') ORDER BY p.idproducto"],
  barcodes: ["UPDATE variantes SET codbarras = referencia"],
  invoice: INVOICE.statements,
  credit: [
    "SELECT r.codserie, r.neto, r.totaliva, r.total FROM facturascli r JOIN facturascli s ON s.idfactura=r.idfacturarect",
    "SELECT referencia, cantidad, pvpunitario, dtopor, iva, pvptotal FROM lineasfacturascli WHERE idlinearect IS NOT NULL ORDER BY idlinea",
    "SELECT p.codsubcuenta, p.debe, p.haber FROM partidas p JOIN facturascli f ON f.idasiento=p.idasiento WHERE f.idfacturarect IS NOT NULL ORDER BY p.codsubcuenta",
    "SELECT COUNT(*), ROUND(SUM(neto), 2), ROUND(SUM(totaliva), 2), ROUND(SUM(total), 2) FROM facturascli",
  ],
  ledger: [
    "SELECT a.numero, a.importe, ROUND(SUM(p.debe), 2), ROUND(SUM(p.haber), 2), ROUND(SUM(p.debe) - SUM(p.haber), 2), COUNT(*) FROM asientos a JOIN partidas p ON p.idasiento = a.idasiento GROUP BY a.idasiento, a.numero, a.importe ORDER BY a.idasiento",
    "SELECT COUNT(*) FROM asientos",
  ],
  taxes: [
    "SELECT iva, ROUND(SUM(pvptotal), 2), ROUND(SUM(pvptotal * iva / 100), 2) FROM lineasfacturascli GROUP BY iva ORDER BY iva",
    "SELECT codserie, neto, totaliva, totalirpf, totalrecargo, total FROM facturascli ORDER BY idfactura",
    "SELECT codsubcuenta, ROUND(SUM(debe), 2), ROUND(SUM(haber), 2) FROM partidas WHERE codsubcuenta LIKE '477%' GROUP BY codsubcuenta ORDER BY codsubcuenta",
  ],
  csv: [
    "SELECT idproducto, referencia, descripcion, precio, codimpuesto FROM productos WHERE referencia LIKE 'CSV-%' ORDER BY referencia",
    "SELECT idvariante, idproducto, referencia, precio FROM variantes WHERE referencia LIKE 'CSV-%' ORDER BY referencia",
    "SELECT idproducto, referencia, descripcion, precio FROM productos WHERE referencia LIKE 'KEY-%' ORDER BY referencia",
    "SELECT COUNT(*), COUNT(DISTINCT referencia) FROM productos",
  ],
  // The same three imports by the unique key, one statement at a time, to read the affected
  // rows and the ids that MySQL would report. Only observed here: compare them with MySQL.
  upsert: [
    "CREATE TABLE bridge_probe_upsert (id INTEGER NOT NULL AUTO_INCREMENT, ref VARCHAR(30) NOT NULL, label TEXT, price DOUBLE PRECISION DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY uniq_bridge_probe_ref (ref)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci",
    "INSERT INTO bridge_probe_upsert (label, price, ref) VALUES ('Clavo','0.1','KEY-A'),('Chincheta','0.2','KEY-B'),('Grapa','0.3','KEY-C') ON DUPLICATE KEY UPDATE label = VALUES(label), price = VALUES(price), ref = VALUES(ref)",
    "SELECT LAST_INSERT_ID()",
    "INSERT INTO bridge_probe_upsert (label, price, ref) VALUES ('Clavo','0.1','KEY-A'),('Chincheta','0.2','KEY-B'),('Grapa','0.3','KEY-C') ON DUPLICATE KEY UPDATE label = VALUES(label), price = VALUES(price), ref = VALUES(ref)",
    "SELECT LAST_INSERT_ID()",
    "INSERT INTO bridge_probe_upsert (label, price, ref) VALUES ('Clavo','0.1','KEY-A'),('Chincheta dorada','0.45','KEY-B'),('Grapa','0.3','KEY-C') ON DUPLICATE KEY UPDATE label = VALUES(label), price = VALUES(price), ref = VALUES(ref)",
    "SELECT LAST_INSERT_ID()",
    "INSERT INTO bridge_probe_upsert (ref) VALUES ('KEY-NEXT')",
    "SELECT LAST_INSERT_ID()",
    "SELECT ROW_COUNT()",
    "SELECT id, ref, label, price FROM bridge_probe_upsert ORDER BY id",
    "DROP TABLE bridge_probe_upsert",
  ],
  // After three imports by the unique key, which id does the next product get?
  next: ["INSERT INTO productos (referencia, descripcion) VALUES ('KEY-NEXT', 'after the imports')",
    "SELECT idproducto FROM productos WHERE referencia = 'KEY-NEXT'", "DELETE FROM productos WHERE referencia = 'KEY-NEXT'"],
};
// Products with their ids, as the core's own Data/Codpais/ESP/productos.csv, and without them,
// where only the unique key `referencia` tells that a row is already there.
const withIds = (price, text) => ({
  products: `"codimpuesto";"descripcion";"idproducto";"precio";"referencia"\n"IVA21";"Tornillo";9001;1.5;"CSV-A"\n"IVA10";"${text}";9002;${price};"CSV-B"\n"IVA4";"Arandela ñ";9003;0.25;"CSV-C"\n`,
  variants: `codbarras;coste;idproducto;idvariante;margen;precio;referencia;stockfis\n"";0;9001;9001;0;1.5;CSV-A;0\n"";0;9002;9002;0;${price};CSV-B;0\n"";0;9003;9003;0;0.25;CSV-C;0\n`,
});
const byKey = (price, text) => `"codimpuesto";"descripcion";"precio";"referencia"\n"IVA21";"Clavo";0.1;"KEY-A"\n"IVA21";"${text}";${price};"KEY-B"\n"IVA21";"Grapa";0.3;"KEY-C"\n`;
const CSV = {
  "products-1": { table: "productos", content: withIds("2.75", "Tuerca").products },
  "variants-1": { table: "variantes", content: withIds("2.75", "Tuerca").variants },
  "products-2": { table: "productos", content: withIds("3.1", "Tuerca M8").products },
  "variants-2": { table: "variantes", content: withIds("3.1", "Tuerca M8").variants },
  "key-1": { table: "productos", content: byKey("0.2", "Chincheta") },
  "key-2": { table: "productos", content: byKey("0.45", "Chincheta dorada") },
};

const result = { arm, browser: browserName, started_at: new Date().toISOString(), base, flows: [], readback: {} };
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const probeZip = buildProbe(host, `${arm}-core`, STEPS, CSV);
const browser = await launch(host, browserName);
result.browser_version = browser.version();
const site = await openSite(browser, base);
const state = {};
const read = async (step) => (await probe(site, { step })).answers;
// With a library that writes a trace (see BridgeProbe/probe.php), each flow is named in it.
// The trace is a temporary file of the PHP runtime: a reload starts it again, so it is read
// before the reload and at the end.
const TRACE = process.env.PLAYGROUND_TRACE ?? "";
const traced = [];
const keepTrace = async () => TRACE && traced.push(await probeText(site, { trace: "1" }).catch((error) => `{"unreadable":${JSON.stringify(String(error))}}\n`));
const flow = async (name, body) => {
  const entry = { flow: name, started_ms: Date.now() };
  if (TRACE && result.flows.length) await probe(site, { mark: name });
  result.flows.push(entry);
  try {
    Object.assign(entry, await body());
  } catch (error) {
    entry.error = String(error).split("\n")[0].slice(0, 400);
  }
  entry.ms = Date.now() - entry.started_ms;
  delete entry.started_ms;
  Object.assign(entry, { logged: await newLogs(site, state).catch((error) => ({ unreadable: String(error) })) });
  console.error(`${name}: ${entry.error ?? entry.ui ?? "done"} ${entry.database ?? ""} ${entry.ms} ms`);
};
const save = (action, text) => saveOn(site, action, text);
const check = (found, expected) => (equal(found, expected) ? "pass" : "fail");

try {
  await flow("boot and initial imports", async () => {
    const boot_ms = await boot(site, { landingPage: "/", plugins: [new URL(probeZip, base).href] });
    const answer = await probe(site, { step: "imports" });
    result.library = answer.library;
    result.php = answer.php;
    const counts = Object.fromEntries(STEPS.imports.map((sql, index) => [sql.split(" ").pop(), Number(answer.answers[index]?.[0]?.[0])]));
    return { boot_ms, counts, database: counts.ciudades > 0 && counts.provincias > 0 ? "pass" : "fail" };
  });

  await flow("postal codes: restore from the data file twice", async () => {
    const before = (await read("zipcodes"))[0][0];
    const runs = [];
    for (let run = 0; run < 2; run++) {
      await open(site, "/ListPais?activetab=ListCodigoPostal");
      const frame = remote(site);
      const saved = await save(async () => {
        await frame.locator('button[onclick*="restore-zip-codes"]').first().click();
        await frame.locator('.modal.show button.btn-warning, .modal.show button[type="submit"]').last().click();
      }, /correctamente/u);
      runs.push({ ui: saved.ui, alerts: saved.alerts, counts: (await read("zipcodes"))[0][0] });
    }
    const stable = runs.every((run) => equal(run.counts, before));
    return { ui: runs.every((run) => run.ui === "pass") ? "pass" : "fail", before, runs, database: stable ? "pass" : "fail" };
  });

  await flow("manufacturer save", async () => {
    await open(site, "/EditFabricante");
    const input = remote(site).locator('input[name="nombre"]');
    await input.fill(NAME);
    // The original assertion of tests/e2e/database.spec.mjs: the page shows the name again.
    const saved = await save(() => input.press("Enter"), NAME);
    const rows = (await read("manufacturer"))[0];
    // FacturaScripts stores the text without HTML: the apostrophe as its entity.
    return { ...saved, rows, database: check(rows.map((row) => row[1]), [NAME.replace("'", "&#39;")]) };
  });

  await flow("customer creation", async () => {
    await open(site, "/EditCliente");
    const form = remote(site).locator("#formEditCliente");
    await form.locator('input[name="nombre"]').fill("José Muñoz");
    await form.locator('input[name="cifnif"]').fill("12345678Z");
    const saved = await save(() => form.locator('input[name="nombre"]').press("Enter"), /Registro actualizado correctamente/u);
    const answers = await read("customer");
    return { ...saved, rows: answers, database: check(answers[0], [["1", "José Muñoz", "12345678Z", "General"]]) };
  });

  await flow("product creation", async () => {
    const verdicts = [];
    for (const [reference, description, price, tax] of PRODUCTS) {
      await open(site, "/EditProducto");
      const form = remote(site).locator("#formEditProducto");
      await form.locator('input[name="referencia"]').fill(reference);
      await form.locator('textarea[name="descripcion"]').fill(description);
      await form.locator('select[name="codimpuesto"]').selectOption(tax);
      await form.locator('input[name="ventasinstock"]').check();
      const created = await save(() => form.locator('input[name="referencia"]').press("Enter"), /Registro actualizado correctamente/u);
      // The price belongs to the variant, on the second tab of the same page.
      const code = /code=(\d+)/u.exec(created.responses.map((entry) => entry.refresh ?? entry.path).join(" "))?.[1]
        ?? (await read("products"))[0].length + 9;
      await open(site, `/EditProducto?code=${code}&activetab=EditVariante`);
      const variant = remote(site).locator("#formEditVariante0");
      await variant.locator('input[name="precio"]').fill(price, { force: true });
      const priced = await save(() => variant.locator('button[type="submit"]').click({ force: true }), /Registro actualizado correctamente/u);
      verdicts.push({ reference, created: created.ui, priced: priced.ui, blank_page: created.blank_page || priced.blank_page });
    }
    const rows = (await read("products"))[0];
    await read("barcodes");
    return {
      ui: verdicts.every((entry) => entry.created === "pass" && entry.priced === "pass") ? "pass" : "fail", verdicts, rows,
      database: check(rows, PRODUCTS.map(([reference, description, price, tax]) => [reference, description, tax, price, price])),
    };
  });

  await flow("sales invoice with a discount and three VAT rates", async () => {
    await open(site, "/EditFacturaCliente?codcliente=1");
    const form = await fillInvoice(site);
    const saved = await save(() => form.getByRole("button", { name: "Guardar" }).last().click(), /F\d{4}A1/u);
    const answers = await read("invoice");
    return { ...saved, rows: answers, database: check(answers, EXPECTED.invoice) };
  });

  await flow("credit note for the whole invoice", async () => {
    await open(site, "/EditFacturaCliente?code=1&activetab=refunds");
    const refund = remote(site).locator('form:has(input[name="action"][value="new-refund"])');
    const amounts = refund.locator("input.to_refund");
    await amounts.nth(2).waitFor({ state: "attached", timeout: 30_000 });
    for (const [line, quantity] of ["3", "7", "2"].entries()) await amounts.nth(line).fill(quantity, { force: true });
    const saved = await save(() => refund.locator('button[type="submit"]').click({ force: true }), /F\d{4}R1/u);
    const answers = await read("credit");
    return { ...saved, series: await refund.locator('select[name="codserie"]').inputValue().catch(() => null), rows: answers, database: check(answers, EXPECTED.credit) };
  });

  await flow("ledger entries: debit equals credit", async () => {
    const [entries, [[count]]] = await read("ledger");
    return { rows: entries, entries: Number(count), database: Number(count) === 2 && entries.every((entry) => Number(entry[4]) === 0 && entry[2] === entry[3]) ? "pass" : "fail" };
  });

  await flow("tax totals", async () => {
    const answers = await read("taxes");
    const expected = [
      [["4", "0", "0"], ["10", "0", "0"], ["21", "0", "0"]],
      [["A", "92.28", "15.26", "0", "0", "107.54"], ["R", "-92.28", "-15.26", "0", "0", "-107.54"]],
      [["4770000004", "0.38", "0.38"], ["4770000010", "2.29", "2.29"], ["4770000021", "12.59", "12.59"]],
    ];
    return { rows: answers, database: check(answers, expected) };
  });

  await flow("CSV import of products twice, then one changed row", async () => {
    const runs = [];
    const run = async (label, files) => {
      const imports = [];
      for (const file of files) {
        const { csv } = await probe(site, { csv: file });
        imports.push({ file, table: csv.table, done: csv.done, affected_rows: csv.affected_rows, insert_id: csv.insert_id, error: csv.error || null, sql: csv.sql });
      }
      runs.push({ label, imports, rows: await read("csv") });
    };
    await run("first", ["products-1", "variants-1", "key-1"]);
    await run("same again", ["products-1", "variants-1", "key-1"]);
    await run("one row changed", ["products-2", "variants-2", "key-2"]);
    const next = await read("next");
    const upsert = STEPS.upsert.map((sql) => [sql]);
    const observed = await read("upsert");
    const [first, again, changed] = runs.map((entry) => entry.rows);
    const ids = (rows) => rows.map((row) => `${row[0]}:${row[1]}`);
    const stable = equal(first, again) && equal(ids(first[0]), ids(changed[0])) && equal(ids(first[2]), ids(changed[2]))
      && first[2].length === 3 && changed[3][0][0] === first[3][0][0] && changed[3][0][0] === changed[3][0][1];
    const updated = equal(changed[0][1].slice(2, 4), ["Tuerca M8", "3.1"]) && equal(changed[2][1].slice(2), ["Chincheta dorada", "0.45"])
      && equal(changed[0][0], first[0][0]) && equal(changed[2][0], first[2][0]);
    return { importer: "FacturaScripts\\Core\\Lib\\Import\\CSVImport::importFileSQL($table, $file, true), the core's own (no page for products)",
      runs, next_insert: next, statement_by_statement: upsert.map(([sql], index) => ({ sql, answer: observed[index] })), database: stable && updated && runs.every((entry) => entry.imports.every((item) => item.done)) ? "pass" : "fail" };
  });

  // Everything again after the site is stored and opened again.
  const names = ["imports", "zipcodes", "manufacturer", "customer", "products", "invoice", "credit", "ledger", "taxes", "csv"];
  const before = {};
  for (const name of names) before[name] = await read(name);
  await keepTrace();
  await flow("reload", async () => {
    const reload_ms = await reload(site);
    if (TRACE) await probe(site, { mark: "reload" });
    const after = {};
    for (const name of names) after[name] = await read(name);
    result.readback = { before, after, equal: Object.fromEntries(names.map((name) => [name, equal(before[name], after[name])])) };
    const reopened = await probe(site, {});
    result.library_after_reload = reopened.library;
    await open(site, "/ListFacturaCliente");
    const rows = await remote(site).locator("#formListFacturaCliente tr.clickableListRow").allTextContents();
    const listed = rows.map((row) => row.replace(/\s+/gu, " ").trim());
    await open(site, "/ListFabricante");
    const makers = await remote(site).locator("tr.clickableListRow", { hasText: NAME }).count();
    return { reload_ms, ui: listed.length === 2 && listed.some((row) => row.includes("107,54")) && makers === 1 ? "pass" : "fail", listed_invoices: listed.length, listed_manufacturers: makers,
      database: Object.values(result.readback.equal).every(Boolean) ? "pass" : "fail" };
  });
} finally {
  result.network = site.network;
  result.intercepted = site.intercepted;
  result.external_requests = [...new Set(site.external)];
  result.blocked_requests = [...new Set(site.blocked)];
  result.console = [...new Set(site.console)].slice(0, 40);
  result.page_errors = [...new Set(site.pageErrors)].slice(0, 20);
  result.finished_at = new Date().toISOString();
  if (TRACE) {
    await keepTrace();
    const trace = traced.join("");
    writeFileSync(TRACE, trace);
    result.trace = { statements: trace.split("\n").filter(Boolean).length, bytes: Buffer.byteLength(trace) };
  }
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await browser.close();
}
const failed = result.flows.filter((entry) => entry.error || entry.ui === "fail" || entry.database === "fail");
console.log(`${arm} ${browserName}: ${result.flows.length - failed.length}/${result.flows.length} flows without a failure`);
for (const entry of failed) console.log(`  ${entry.flow}: ui=${entry.ui ?? "-"} database=${entry.database ?? "-"} ${entry.error ?? ""}`);
process.exitCode = failed.length ? 1 : 0;
