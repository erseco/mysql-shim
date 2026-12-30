// The statements of sql-cases.json on FacturaScripts' own connection in the Playground:
//
//   node sql-cases.mjs <host checkout> <base URL> <arm> <output json> [cases.json]
//
// sql-cases.php gives the same statements to a MySQL or MariaDB server, in the same form.
import { readFileSync, writeFileSync } from "node:fs";
import { boot, buildProbe, launch, openSite, probe } from "./lib.mjs";

const [, , host, base, arm, output, file = new URL("./sql-cases.json", import.meta.url).pathname] = process.argv;
if (!output) throw new Error("usage: sql-cases.mjs <host> <base URL> <arm> <output json> [cases.json]");
const cases = JSON.parse(readFileSync(file, "utf8"));
const browser = await launch(host, "chromium");
try {
  const site = await openSite(browser, base);
  await boot(site, { landingPage: "/", plugins: [new URL(buildProbe(host, `${arm}-sql-cases`, Object.fromEntries(cases.map((entry) => [entry.id, entry.statements]))), base).href] });
  const result = { arm, on: null, cases: [] };
  for (const entry of cases) {
    const answer = await probe(site, { step: entry.id });
    result.on = `${answer.library?.server_info} (library ${answer.library?.sha256?.slice(0, 12)}, SQLite ${answer.library?.sqlite}, PHP ${answer.php})`;
    result.cases.push({ id: entry.id, answers: entry.statements.map((statement, index) => ({ statement, answer: answer.answers?.[index] ?? answer.thrown ?? null })) });
  }
  writeFileSync(output, `${JSON.stringify(result, null, 1)}\n`);
  console.log(`${output}: ${result.on}`);
} finally {
  await browser.close();
}
