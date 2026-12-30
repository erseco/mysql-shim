// What FacturaScripts does with a product reference of 31 characters, where
// productos.referencia and variantes.referencia hold 30, on a Playground arm or on a real
// server (FS_NATIVE, see native.mjs):
//
//   node long-reference.mjs <host checkout> <base URL> <arm> <output json>
//
//   typed    a user types it into the product form: the field has maxlength="30"
//   sent     the form sends the 31 characters (the limit of the field taken away first)
//   direct   the INSERT itself and INSERT IGNORE, through the application's connection
//   mode     the SQL mode of that connection, which decides between refusing and cutting
import { writeFileSync } from "node:fs";
import { boot, buildProbe, launch, open, openSite, probe, remote, save } from "./lib.mjs";
import { NATIVE, versions } from "./native.mjs";

const [, , host, base, arm, output] = process.argv;
if (!output) throw new Error("usage: long-reference.mjs <host> <base URL> <arm> <output json>");
const long = (letter) => `${letter}234567890123456789012345678901`; // 31 characters
const STEPS = {
  mode: ["SELECT @@sql_mode", "SELECT VERSION()"],
  rows: ["SELECT referencia, CHAR_LENGTH(referencia) FROM productos ORDER BY idproducto", "SELECT referencia, CHAR_LENGTH(referencia) FROM variantes ORDER BY idvariante"],
  direct: [`INSERT INTO productos (referencia, descripcion) VALUES ('${long("D")}', 'direct')`, "SELECT referencia, CHAR_LENGTH(referencia) FROM productos WHERE descripcion = 'direct'",
    `INSERT IGNORE INTO productos (referencia, descripcion) VALUES ('${long("I")}', 'ignore')`, "SELECT referencia, CHAR_LENGTH(referencia) FROM productos WHERE descripcion = 'ignore'",
    "DELETE FROM productos WHERE descripcion IN ('direct', 'ignore')"],
};
const probeZip = buildProbe(host, `${arm}-long-reference`, STEPS);
const browser = await launch(host, "chromium");
const site = await openSite(browser, base);
const result = { arm, server: NATIVE ? "FacturaScripts on PHP-FPM with a MySQL server" : "FacturaScripts Playground", reference_characters: 31, column: "productos.referencia and variantes.referencia, character varying(30)" };
const statements = (step, answers) => STEPS[step].map((sql, index) => ({ sql, answer: answers?.[index] ?? null }));
// The product form with one reference, saved with Enter as a user does.
async function product(reference, description, { asTyped }) {
  await open(site, "/EditProducto");
  const form = remote(site).locator("#formEditProducto");
  const field = form.locator('input[name="referencia"]');
  const limit = await field.getAttribute("maxlength");
  if (asTyped) await field.pressSequentially(reference);
  else {
    await field.evaluate((element) => element.removeAttribute("maxlength"));
    await field.fill(reference);
  }
  const inTheField = await field.inputValue();
  await form.locator('textarea[name="descripcion"]').fill(description);
  const saved = await save(site, () => field.press("Enter"), /Registro actualizado correctamente/u);
  const after = await probe(site, { step: "rows" });
  return { limit_of_the_field: limit, characters_in_the_field: inTheField.length, saved: saved.ui === "pass", alerts: saved.alerts, errors: saved.errors, crash: saved.crash,
    responses: saved.responses.map(({ method, path, status }) => ({ method, path, status })),
    products: after.answers?.[0], variants: after.answers?.[1], logged: (after.logged ?? []).map(({ level, message, context }) => ({ level, message, sql: context?.sql })) };
}
try {
  await boot(site, { landingPage: "/", plugins: [new URL(probeZip, base).href] });
  const first = await probe(site, { step: "mode" });
  Object.assign(result, { php: first.php, library: first.library ? { sha256: first.library.sha256, server_info: first.library.server_info } : null });
  if (NATIVE) result.native = versions();
  result.mode = statements("mode", first.answers);
  result.typed = await product(long("T"), "typed", { asTyped: true });
  result.sent = await product(long("S"), "sent", { asTyped: false });
  const direct = await probe(site, { step: "direct" });
  result.direct = statements("direct", direct.answers);
} finally {
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  await browser.close();
}
const kept = (list) => JSON.stringify((list ?? []).map((row) => row[1]));
console.log(`${arm}: typed: ${result.typed?.characters_in_the_field} characters in the field, saved ${result.typed?.saved}; sent: saved ${result.sent?.saved}, alerts ${JSON.stringify(result.sent?.alerts)}, lengths in productos ${kept(result.sent?.products)}; direct INSERT: ${JSON.stringify(result.direct?.[0]?.answer)?.slice(0, 160)}; INSERT IGNORE kept ${JSON.stringify(result.direct?.[3]?.answer)}; sql_mode ${JSON.stringify(result.mode?.[0]?.answer)}`);
