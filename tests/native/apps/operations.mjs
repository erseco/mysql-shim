// Instrument the original assertions, using only application-visible operations.
import assert from "node:assert/strict";
import { replace } from "./stage.mjs";

export function operations(app, text) {
  const moodle = app === "moodle";
  const omeka = app === "omeka-s";
  const title = moodle ? "grades are stored" : omeka ? "items in several languages" : "an invoice has the lines";
  const from = text.indexOf('test("' + title);
  const end = text.indexOf(moodle ? "\n  });" : "\n});", from);
  assert.ok(from > 0 && end > from, "Review workload " + title);
  let body = text.slice(from, end);
  const start = "const bridgeWrite = performance.now();";
  const written = "const write_ms = performance.now() - bridgeWrite;";
  const read = "const bridgeRead = performance.now();";
  const verified = "const read_ms = performance.now() - bridgeRead;";
  const complex = "const bridgeComplex = performance.now();";
  const finish = "const complex_ms = performance.now() - bridgeComplex;";
  const boot = omeka ? "await bootWithProbe(" : "await boot(";
  body = replace(body, boot, "const workflowStart = performance.now();\n" + boot);
  if (moodle) {
    // The existing grade operation also reads the grades back. Measure a
    // separate, repeated read before visiting the rendered gradebook.
    const action = 'expect(\n      (\n        await probe(page, {\n          do: "grade",';
    body = replace(body, action, start + "\n" + action);
    const report = "const report = async (search, students) => {";
    body = replace(body, report, [written, read,
      "expect((await probe(page, {sql: stored})).answers).toEqual([expected]);", verified, report].join("\n"));
    const page = 'const rows = await report("", all);';
    body = replace(body, page, [complex, page, finish].join("\n"));
  } else if (omeka) {
    const loop = "for (const [title, language] of items) {";
    body = replace(body, loop, "let write_ms;\n" + loop);
    const submit = 'await remote.locator(\'button[name="add-item-submit"]\').click();';
    body = replace(body, submit, start + "\n" + submit);
    const created = 'await expect(remote.locator("h1")).toContainText(title);';
    body = replace(body, created, created + "\n    write_ms ??= performance.now() - bridgeWrite;");
    const rows = "expect((await probe(page, [stored])).answers).toEqual(expected);";
    assert.ok(body.includes(rows));
    body = body.replace(rows, [read, rows, verified].join("\n"));
    const search = 'await expectItems(byTitle("cancion"), songs);';
    assert.ok(body.includes(search));
    body = body.replace(search, [complex, search, finish].join("\n"));
  } else {
    const submit = 'await form.getByRole("button", { name: "Guardar" }).last().click();';
    body = replace(body, submit, start + "\n" + submit);
    const invoice = 'await expectAnswers(page, "invoice");';
    assert.ok(body.includes(invoice));
    body = body.replace(invoice, [written, read, invoice, verified].join("\n"));
    const listing = 'await open(page, "/ListFacturaCliente");';
    body = replace(body, listing, complex + "\n" + listing) + "\n" + finish;
  }
  // Include reload and the last persisted assertion, exclude Playwright setup and teardown.
  body += "\nconst workflow_ms = performance.now() - workflowStart;\n" +
    "test.info().annotations.push({type: 'operation', description: JSON.stringify({write_ms, read_ms, complex_ms, workflow_ms})});";
  return text.slice(0, from) + body + text.slice(end);
}
