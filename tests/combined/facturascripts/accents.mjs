// Letters with and without an accent in the application: the unique key of the references and
// the searches of the lists, on a Playground arm or on a real server (FS_NATIVE, native.mjs):
//
//   node accents.mjs <host checkout> <base URL> <arm> <output json> [browser]
//
// Nothing is judged here: the answers of two arms or of a server are compared afterwards.
import { writeFileSync } from "node:fs";
import { boot, buildProbe, launch, newLogs, open, openSite, probe, reload, remote, save } from "./lib.mjs";
import { NATIVE } from "./native.mjs";

const [, , host, base, arm, output, browserName = "chromium"] = process.argv;
if (!output) throw new Error("usage: accents.mjs <host> <base URL> <arm> <output json> [browser]");
const NAMES = ["Zapata", "Álvarez", "Ñandú", "Nuñez", "Oliva", "José Muñoz", "JOSE MUNOZ"];
const SQL = {
  products: ["SELECT referencia, descripcion FROM productos ORDER BY idproducto", "SELECT referencia FROM variantes ORDER BY idvariante"],
  reading: [
    "SELECT referencia FROM variantes WHERE referencia = 'cafe-01' ORDER BY idvariante",
    "SELECT referencia FROM variantes WHERE referencia IN ('CAFE-01', 'x') ORDER BY idvariante",
    "SELECT COUNT(*) FROM clientes WHERE nombre = 'jose munoz'",
    "SELECT nombre FROM clientes WHERE LOWER(nombre) LIKE LOWER('%munoz%') ORDER BY codcliente",
    "SELECT codcliente FROM clientes WHERE nombre LIKE 'nandu%'",
    "SELECT codcliente, nombre FROM clientes ORDER BY nombre, codcliente",
    "SELECT COUNT(DISTINCT nombre) FROM clientes",
    "SELECT MIN(codcliente), COUNT(*) FROM clientes GROUP BY nombre ORDER BY MIN(codcliente)",
    "SELECT p.referencia, v.referencia FROM productos p JOIN variantes v ON v.referencia = p.referencia ORDER BY p.idproducto, v.idvariante",
    "SELECT nick FROM users WHERE nick = 'ADMIN'",
  ],
  writing: [
    "INSERT INTO variantes (idproducto, referencia) SELECT idproducto, 'Cafe-01' FROM productos ORDER BY idproducto LIMIT 1",
    "INSERT INTO variantes (idproducto, referencia, precio) SELECT idproducto, 'cafe-01', 7 FROM productos ORDER BY idproducto LIMIT 1 ON DUPLICATE KEY UPDATE precio = VALUES(precio)",
    "SELECT referencia, precio FROM variantes ORDER BY idvariante",
    "UPDATE clientes SET observaciones = 'x' WHERE nombre = 'ALVAREZ'",
    "UPDATE clientes SET observaciones = NULL",
  ],
};
const probeZip = buildProbe(host, `${arm}-accents`, SQL);
const browser = await launch(host, browserName);
const site = await openSite(browser, base);
const result = { arm, browser: browserName, server: NATIVE ? "FacturaScripts on PHP-FPM with a MySQL server" : "FacturaScripts Playground" };
const state = {};
const answers = async (step) => (await probe(site, { step })).answers?.map((answer, index) => ({ sql: SQL[step][index], answer }));
const search = async (list, query) => {
  await open(site, `/${list}`);
  const box = remote(site).locator(`#form${list} input[name="query"]`).first();
  const searched = site.page.waitForResponse((response) => response.request().method() === "POST" && new URL(response.url()).pathname.endsWith(`/${list}`), { timeout: 30_000 });
  await box.fill(query);
  await box.press("Enter");
  await searched;
  await site.page.waitForTimeout(400);
  const rows = await remote(site).locator(`#form${list} tr.clickableListRow`).allTextContents();
  return { list, query, found: rows.length, names: [...NAMES, "CAFÉ-01", "cafe-01"].filter((name) => rows.some((row) => row.includes(name))) };
};
const product = async (reference, description) => {
  await open(site, "/EditProducto");
  const form = remote(site).locator("#formEditProducto");
  await form.locator('input[name="referencia"]').fill(reference);
  await form.locator('textarea[name="descripcion"]').fill(description);
  const saved = await save(site, () => form.locator('input[name="referencia"]').press("Enter"), /Registro actualizado correctamente/u);
  const logged = await newLogs(site, state);
  return { reference, saved: saved.ui, alerts: saved.alerts, crash: saved.crash, logged: logged.errors.map(({ channel, message, sql }) => ({ channel, message, sql })) };
};
try {
  await boot(site, { landingPage: "/", plugins: [new URL(probeZip, base).href], seed: { customers: NAMES.map((nombre, index) => ({ codcliente: String(index + 1).padStart(6, "0"), nombre, cifnif: `1234567${index}X` })) } });
  const first = await probe(site, {});
  Object.assign(result, { php: first.php, library: first.library?.sha256 ?? null, server_info: first.library?.server_info ?? null });
  await newLogs(site, state);
  result.products_by_form = [await product("CAFÉ-01", "Con acento"), await product("cafe-01", "Sin acento"), await product("TE-01", "Otro")];
  result.products = await answers("products");
  result.searches = [];
  for (const [list, query] of [["ListProducto", "cafe"], ["ListProducto", "CAFÉ"], ["ListCliente", "munoz"], ["ListCliente", "MUÑOZ"], ["ListCliente", "nandu"], ["ListCliente", "alvarez"], ["ListCliente", "nunez"]]) result.searches.push(await search(list, query));
  result.reading = await answers("reading");
  result.writing = await answers("writing");
  await reload(site);
  result.products_after_the_reload = await answers("products");
  result.logged = (await newLogs(site, state)).errors;
} finally {
  result.page_errors = [...new Set(site.pageErrors)].slice(0, 10);
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await browser.close();
}
console.log(`${arm} ${browserName}: ${result.products_by_form?.map((entry) => `${entry.reference}: ${entry.saved}`).join(", ")}; ${result.searches?.map((entry) => `${entry.query} ${entry.found}`).join(", ")}`);
