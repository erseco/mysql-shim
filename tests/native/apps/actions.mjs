// Separate operation clocks for the existing plugin, accounting and quiz fixtures.
// These stages must never enter bench.mjs. Keep setup and verification boundaries explicit.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync, writeFileSync } from "node:fs";
import { read, rebuild, replace, stage } from "./stage.mjs";

const { dir, path, spec, metadata, save } = stage(...process.argv.slice(2, 4));
assert.ok(metadata.plugins && !metadata.instrumented && metadata.mode === "normal");
let source = read(path(spec));
const hash = text => createHash("sha256").update(text).digest("hex");
assert.equal(hash(source), metadata.spec_sha256);

function instrument(title, ranges) {
  const match = source.indexOf('test("' + title);
  const start = source.indexOf("=> {", match) + 4;
  const end = source.indexOf("\n});", start);
  assert.ok(match >= 0 && start > match && end > start, title);
  let body = source.slice(start, end);
  for (const [name, first, last = first] of ranges) {
    const from = body.indexOf(first);
    const to = body.indexOf("\n", body.indexOf(last, from) + last.length);
    assert.ok(from >= 0 && body.indexOf(last, from) >= from, name);
    const stop = to < 0 ? body.length : to;
    body = body.slice(0, from) + "const begin_" + name + " = performance.now();\n" +
      body.slice(from, stop) + "\nobserved." + name + " ??= performance.now() - begin_" + name + ";" + body.slice(stop);
  }
  source = source.slice(0, start) + "\nconst observed = {};\n" + body +
    '\ntest.info().annotations.push({type: "operation", description: JSON.stringify(observed)});' + source.slice(end);
}

if (metadata.app === "moodle") {
  instrument("a quiz grades", [
    ["quiz_and_file", 'expect((await probe(page, { do: "quiz"'],
    ["quiz_reopen", "await page.reload(", 'expect((await probe(page, { sql })'],
  ]);
  const quiz = 'const begin_quiz_and_file = performance.now();';
  // Use the host's own per-step clocks. Only read their durations.
  source = source.replace(quiz, [
    'const text = await page.locator("#log-panel").textContent();',
    'const steps = JSON.parse(text.match(/\\[blueprint-perf\\] (.*?) \\[\\/blueprint-perf\\]/u)[1]).steps;',
    'for (const name of ["createUsers", "createCourse", "enrolUsers"]) {',
    '  const step = steps.find(item => item.step === name);',
    '  expect(step.status).toBe("success");',
    '  observed[name] = step.ms;',
    '}', quiz,
  ].join("\n"));
} else if (metadata.app === "facturascripts") {
  // All three lists share one PHP request. Time the original model saves in place.
  const file = path("src/runtime/addons.js");
  let addons = read(file);
  for (const name of ["customers", "suppliers", "products"]) {
    const line = addons.split("\n").find(s => s.startsWith("foreach ($payload['" + name + "']"));
    assert.ok(line);
    addons = replace(addons, line, "$start = hrtime(true);\n" + line +
      "\n$result['" + name + "']['ms'] = (hrtime(true) - $start) / 1e6;");
  }
  const parse = "if (!result?.ok) throw new Error(`Blueprint seed execution failed: ${text}`);";
  writeFileSync(file, replace(addons, parse, parse + '\n  console.info("bridge-seed", JSON.stringify(result));'));
  rebuild(dir);
  for (const [file, , digest] of JSON.parse(read(new URL("./inputs.json", import.meta.url)))) {
    if (file.startsWith("MultiCompany")) assert.equal(hash(readFileSync(path("dist/local-inputs/" + file))), digest);
  }
  metadata.worker_sha256 = hash(read(path("dist/php-worker.bundle.js")));
  instrument("a purchase persists", [
    ["boot_with_supplier", "await boot("],
    ["purchase_save", 'await form.getByRole("button"', 'await expectAnswers(page, "purchase")'],
  ]);
  const boot = "const begin_boot_with_supplier = performance.now();";
  source = replace(source, boot, [
    'let seed;',
    'page.on("console", e => { if (e.text().startsWith("bridge-seed ")) seed = JSON.parse(e.text().slice(12)); });',
    boot,
  ].join("\n"));
  const save = "const begin_purchase_save = performance.now();";
  source = replace(source, save, [
    'for (const [name, count] of Object.entries({customers: 1, suppliers: 1, products: 3})) {',
    '  expect(seed[name].created + seed[name].updated).toBe(count);',
    '  expect(seed[name].ms).toBeGreaterThanOrEqual(0);',
    '  observed[name] = seed[name].ms;',
    '}', save,
  ].join("\n"));
  instrument("a full credit note", [
    ["sales_report", "await checkReport(/92"],
    ["credit_save", "await refund.locator(", 'await expectAnswers(page, "credit")'],
    ["credit_reopen", "await page.reload(", 'await expectAnswers(page, "credit")'],
    ["ledger_search", "await report.locator(", 'await expect(report.locator("tr.clickableListRow")).toContainText'],
    ["reversal_report", "await checkReport(/^"],
  ]);
  instrument("MultiCompany demo", [
    ["company_install", "await page.goto(", "await expect(cards.first()).toBeVisible()"],
    ["switch_and_list", 'await open(page, "/SelectCompany")', 'await expect(remote(page).locator("#formListFacturaCliente'],
  ]);
} else {
  assert.equal(metadata.app, "omeka-s");
  instrument("Omeka provisions", [
    ["provision", "await startAddonSite(", 'landingPage: "/admin" },\n  });'],
    ["upload", 'await addonRequest(page, "upload")'],
    ["item_sets", 'expect((await addonRequest(page, "item_sets"))'],
    ["templates", 'expect((await addonRequest(page, "resource_templates"))'],
    ["rest_searches", "for (const query of", "\n    }"],
    ["public_page", 'await open(page, "/s/demo")', 'toContainText("Demo Site")'],
  ]);
}
writeFileSync(path(spec), source);
execFileSync(process.execPath, ["--check", path(spec)]);
metadata.spec_sha256 = hash(source);
save();
