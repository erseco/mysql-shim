// One fresh FacturaScripts Playground site for each plugin, in a real browser:
//
//   install and enable (the blueprint, the way the Playground documents, then the Rebuild
//   button of the plugin page) -> its tables ->
//   each of its pages -> a sales invoice with the plugin active -> a record of the plugin:
//   create, list or search, update -> reload and read it again -> disable -> remove
//
//   node run-plugins.mjs <host checkout> <base URL> <arm> <plugins.json> <zip dir> <output dir> [Name,Name] [browser]
//
// A stage is "pass", "fail", "skipped" (with the reason) or "n/a". After every stage the probe
// reads the rows that FacturaScripts logged: a database error keeps its statement there.
// Results are written after each plugin, and a plugin with a result is not run again: delete
// its file to repeat it.
import { execFileSync } from "node:child_process";
import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { boot, buildProbe, fillInvoice, INVOICE, launch, messages, newLogs, open, openSite, probe, reload, remote, save, shellLog, stagePlugin } from "./lib.mjs";
import { SCENARIOS } from "./scenarios.mjs";

const [, , host, base, arm, manifestPath, zipDir, outDir, only = "", browserName = "chromium"] = process.argv;
if (!outDir) throw new Error("usage: run-plugins.mjs <host> <base URL> <arm> <plugins.json> <zip dir> <output dir> [names] [browser]");
const manifest = JSON.parse(readFileSync(manifestPath, "utf8"));
const wanted = only.split(",").filter(Boolean);
const selected = manifest.plugins.filter((plugin) => plugin.eligible && (plugin.cohort_position || plugin.groups.includes("targeted")))
  .filter((plugin) => wanted.length === 0 || wanted.includes(plugin.name));
mkdirSync(outDir, { recursive: true });

const SEED = {
  customers: [{ codcliente: "000001", nombre: "José Muñoz", cifnif: "12345678Z" }],
  suppliers: [{ codproveedor: "000001", nombre: "Café de prueba", cifnif: "B12345674" }],
  products: INVOICE.products.map(([referencia, descripcion, precio, codimpuesto]) => ({ referencia, descripcion, precio: Number(precio), codimpuesto, ventasinstock: true })),
};
const PAGE_TIMEOUT = 90_000;
const PLUGIN_TIMEOUT = 8 * 60_000;
const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const today = new Date().toISOString().slice(0, 10);

// What the ZIP has, without running any of it.
function contents(zip) {
  const names = execFileSync("unzip", ["-Z1", zip], { encoding: "utf8", maxBuffer: 64 << 20 }).split("\n");
  const root = names[0].split("/")[0];
  const top = (folder) => names.filter((file) => file.startsWith(`${root}/${folder}/`) && file.endsWith(".php") && file.split("/").length === 3)
    .map((file) => file.split("/").pop().replace(/\.php$/u, ""));
  return { controllers: top("Controller"), models: top("Model") };
}

// What to type in an autocomplete widget, by the table it searches: the seeded records.
const SEARCH = { clientes: "Muñoz", productos: "Pan", variantes: "Pan", proveedores: "prueba" };

// Fill the fields that a new record needs. `marker` goes to the first field that a list can
// search; a form with only numbers gets a number. An autocomplete widget is a text box that
// searches on the server and a hidden field with the code: it is typed in and picked from.
async function fillForm(frame, form, scenario, marker) {
  const fields = scenario.fields ?? {};
  const described = await form.evaluate((element) => [...element.elements].map((field) => ({
    name: field.name, tag: field.tagName, type: field.type, required: field.required, value: field.value,
    readonly: field.readOnly || field.disabled, max: field.maxLength > 0 ? field.maxLength : 0,
    options: field.tagName === "SELECT" ? [...field.options].map((option) => option.value) : [],
  })).filter((field) => field.name && !["hidden", "submit", "button", "reset", "file"].includes(field.type)));
  const labels = ["nombre", "name", "descripcion", "description", "titulo", "title", "concepto", "observaciones"];
  const texts = described.filter((field) => !field.readonly && (field.type === "text" || field.tag === "TEXTAREA"));
  const numbers = described.filter((field) => !field.readonly && field.type === "number");
  const choices = described.filter((field) => !field.readonly && field.tag === "SELECT" && field.options.filter(Boolean).length >= 2);
  const label = scenario.label ?? labels.find((name) => texts.some((field) => field.name === name)) ?? texts.find((field) => field.required)?.name ?? texts[0]?.name ?? numbers[0]?.name ?? choices[0]?.name ?? null;
  const numeric = numbers.some((field) => field.name === label);
  // A form with nothing to type in: the record is told apart by one of its lists of options.
  const options = choices.find((field) => field.name === label)?.options.filter(Boolean) ?? null;
  const filled = {};
  for (const field of described) {
    if (field.readonly) continue;
    const locator = form.locator(`[name="${field.name}"]`).first();
    let value = fields[field.name];
    if (value === undefined && field.name === label) value = options ? options[marker.option] : numeric ? marker.number : field.max ? marker.text.slice(0, field.max) : marker.text;
    if (value === undefined && field.required && field.value === "") {
      if (field.tag === "SELECT") value = field.options.find((option) => option !== "") ?? null;
      else if (field.type === "number") value = "1";
      else if (field.type === "date") value = today;
      else if (field.type === "time") value = "10:00";
      else if (field.type === "datetime-local") value = `${today}T10:00`;
      else if (field.type === "email") value = "probe@example.com";
      else if (field.type === "checkbox" || field.type === "radio") value = true;
      else value = field.max ? `B${field.name}`.slice(0, field.max) : `Bridge ${field.name}`;
    }
    if (value === undefined || value === null) continue;
    if (field.tag === "SELECT") await locator.selectOption(String(value), { force: true, timeout: 10_000 });
    else if (field.type === "checkbox" || field.type === "radio") await locator.setChecked(Boolean(value), { force: true, timeout: 10_000 });
    else await locator.fill(String(value), { force: true, timeout: 10_000 });
    filled[field.name] = value;
  }
  const widgets = await form.locator("input.widget-autocomplete").evaluateAll((list) => list.map((element, index) => ({ index, field: element.dataset.field, source: element.dataset.source, required: element.required, value: element.value })));
  for (const widget of widgets) {
    const term = scenario.search?.[widget.field] ?? (widget.required && !widget.value ? SEARCH[widget.source] ?? "a" : null);
    if (!term) continue;
    const box = form.locator("input.widget-autocomplete").nth(widget.index);
    await box.click({ timeout: 10_000 });
    await box.pressSequentially(term, { delay: 40 });
    const item = frame.locator("ul.ui-autocomplete li.ui-menu-item").filter({ visible: true }).first();
    await item.waitFor({ timeout: 20_000 });
    await item.click();
    filled[widget.field] = await form.locator(`input[type="hidden"][name="${widget.field}"]`).first().inputValue({ timeout: 5_000 }).catch(() => null);
  }
  return { label, numeric, options, filled, value: filled[label] };
}

// The button that saves an edit form: not one of the buttons that send another action.
const saveButton = async (form) => {
  const plain = form.locator('button[type="submit"].btn-primary:not([onclick])');
  return (await plain.count()) ? plain.first() : form.locator('button[type="submit"]').last();
};

// A forced click does not wait until the page is still: in Firefox the button was seen to move
// 361 px in between, and the click fell beside it. So force it only when it cannot be clicked,
// as on a tab that is not shown.
const press = (button) => button.click({ timeout: 5_000 }).catch(() => button.click({ force: true }));

// When the blueprint could not install a plugin, FacturaScripts' own upload form tells why:
// on a site without it, upload the ZIP there and read the messages. Then try to enable it.
async function uploadThroughForm(browser, plugin, zip, probeZip) {
  const site = await openSite(browser, base);
  try {
    await boot(site, { landingPage: "/", plugins: [new URL(probeZip, base).href] });
    await open(site, "/AdminPlugins", PAGE_TIMEOUT);
    const form = remote(site).locator("#f_add_plugins");
    await form.locator('input[type="file"]').setInputFiles(zip);
    const answered = site.page.waitForResponse((response) => response.request().method() === "POST" && /AdminPlugins/u.test(response.url()), { timeout: PAGE_TIMEOUT });
    await form.evaluate((element) => element.requestSubmit());
    await answered;
    await remote(site).locator("body").waitFor({ state: "attached", timeout: PAGE_TIMEOUT });
    await site.page.waitForTimeout(800);
    const shown = await messages(site);
    const enabled = await probe(site, { plugin: plugin.name, action: "enable" });
    return { errors: shown.errors, warnings: shown.warnings, enable: enabled.plugin ?? null, enable_messages: (enabled.logged ?? []).map((item) => item.message) };
  } catch (error) {
    return { error: String(error).split("\n")[0].slice(0, 300) };
  } finally {
    await site.context.close().catch(() => {});
  }
}

async function runPlugin(browser, plugin, holder) {
  const scenario = SCENARIOS[plugin.name] ?? {};
  const zip = join(zipDir, plugin.artifact_file);
  const shipped = contents(zip);
  const record = {
    arm, browser: browserName, name: plugin.name, version: plugin.artifact_version, sha256: plugin.sha256, rank: plugin.rank,
    groups: plugin.groups, runtime: scenario.runtime ?? "php83", started_at: new Date().toISOString(),
    stages: {}, sql_errors: [], sql_errors_same_on_mysql: [], app_errors: [], crashes: [], php_errors: [], notes: scenario.notes ?? [],
  };
  const pages = (scenario.pages ?? shipped.controllers.filter((name) => !name.startsWith("Api"))).filter((name) => !(scenario.skipPages ?? []).includes(name));
  const steps = {
    tables: plugin.tables.map((table) => `SELECT COUNT(*) FROM ${table}`),
    invoice: INVOICE.statements,
    barcodes: ["UPDATE variantes SET codbarras = referencia"],
    verify: scenario.verify ?? [],
    ...(scenario.steps ?? {}),
  };
  const probeZip = buildProbe(host, `${arm}-${plugin.name}`, steps);
  const pluginZip = stagePlugin(host, `${arm}-${plugin.name}`, zip, `${plugin.name}.zip`);
  const site = await openSite(browser, base);
  holder.site = site;
  const state = {};
  // Close a stage: its verdict, and what the application logged while it ran.
  const stage = async (name, body) => {
    const started = Date.now();
    let entry;
    try {
      entry = await body();
    } catch (error) {
      const message = String(error).split("\n")[0].slice(0, 300);
      entry = { status: /Timeout|timed out/iu.test(message) ? "timeout" : "fail", error: message };
    }
    entry.ms = Date.now() - started;
    const logged = await newLogs(site, state).catch((error) => ({ errors: [], warnings: [], crashes: [], unreadable: String(error).slice(0, 200) }));
    for (const item of logged.errors) {
      const known = (scenario.sameOnMySQL ?? []).find(([pattern]) => pattern.test(String(item.sql)));
      if (known) record.sql_errors_same_on_mysql.push({ stage: name, ...item, same_on_mysql: known[1] });
      else (item.channel === "database" || item.sql ? record.sql_errors : record.app_errors).push({ stage: name, ...item });
    }
    for (const crash of logged.crashes) record.crashes.push({ stage: name, ...crash });
    if (logged.unreadable) entry.log_unreadable = logged.unreadable;
    if (logged.errors.length || logged.crashes.length) entry.logged = { errors: logged.errors.length, crashes: logged.crashes.length };
    record.stages[name] = entry;
    console.error(`  ${plugin.name} ${name}: ${entry.status}${entry.error ? ` (${entry.error.slice(0, 110)})` : ""}${entry.reason ? ` (${entry.reason.slice(0, 110)})` : ""} ${entry.ms} ms`);
    return entry;
  };
  const skip = (reason) => ({ status: "skipped", reason });
  // A request as a script of the page sends it, with the token of a form of that page.
  const post = (path, fields) => remote(site).locator("body").evaluate(async (body, [target, values]) => {
    const data = new FormData();
    data.append("multireqtoken", document.querySelector('input[name="multireqtoken"]')?.value ?? "");
    for (const [key, value] of Object.entries(values)) data.append(key, value);
    const answer = await fetch(target, { method: "POST", body: data });
    return { status: answer.status, text: (await answer.text()).slice(0, 3000) };
  }, [path, fields]);
  const context = () => ({ site, plugin, probe: (query) => probe(site, query).then(collect), open: (path) => open(site, path, PAGE_TIMEOUT), remote: remote(site),
    save: (action, text) => save(site, action, text), messages: () => messages(site), post, assets: site.assets,
    fill: (form, options, marker) => fillForm(remote(site), form, options, marker),
    submit: async (form, text = /correctamente|successfully/u) => {
      const button = await saveButton(form);
      return save(site, () => press(button), text, 20_000);
    } });
  const collect = (answer) => {
    for (const item of answer?.logged ?? []) (item.channel === "database" ? record.sql_errors : record.app_errors).push({ stage: "probe", channel: item.channel, level: item.level, message: item.message, sql: item.context?.sql ?? null });
    for (const item of answer?.php_errors ?? []) record.php_errors.push(item);
    return answer;
  };

  try {
    const installed = await stage("install", async () => {
      const blueprint = { landingPage: "/", plugins: [new URL(pluginZip, base).href, new URL(probeZip, base).href], seed: SEED, ...(scenario.blueprint ?? {}) };
      try {
        const ms = await boot(site, blueprint, scenario.runtime ?? null);
        return { status: "pass", boot_ms: ms };
      } catch (error) {
        const log = await shellLog(site);
        const reason = /Failed to (?:install|activate) plugin[^\n]*|Plugin blueprint execution failed[^\n]*|PHP script [^\n]*failed[^\n]*/u.exec(log)?.[0] ?? String(error).split("\n")[0];
        return { status: /Timeout/u.test(String(error)) && !/Failed to/u.test(log) ? "timeout" : "fail", error: reason.slice(0, 500), shell_log_tail: log.split("\n").filter((line) => !/\[sw\]/u.test(line)).slice(-12).join("\n").slice(-1500) };
      }
    });
    if (installed.status !== "pass") {
      await site.context.close().catch(() => {});
      installed.upload_form = await uploadThroughForm(browser, plugin, zip, probeZip);
      console.error(`  ${plugin.name} upload form: ${JSON.stringify(installed.upload_form).slice(0, 300)}`);
      for (const name of ["enable", "schema", "pages", "invoice", "create", "list", "update", "reload", "disable", "uninstall"]) record.stages[name] = skip("the site did not start with the plugin");
      return record;
    }
    const first = collect(await probe(site, {}));
    record.library = first.library;
    record.php = first.php;
    await stage("enable", async () => {
      if (!first.enabled?.includes(plugin.name)) return { status: "fail", error: `enabled plugins: ${JSON.stringify(first.enabled ?? first)}`.slice(0, 300) };
      // What the plugin asks of the user before any page opens.
      const prepared = scenario.prepare ? await scenario.prepare(context()) : undefined;
      if (prepared && prepared.status !== "pass") return { status: "fail", prepared };
      // FacturaScripts empties its cache when a plugin is enabled on its own page; the blueprint
      // does not, and a model then ignores the columns that the plugin adds to a core table.
      // So press what that page offers for it: Rebuild.
      await open(site, "/AdminPlugins", PAGE_TIMEOUT);
      const answered = site.page.waitForResponse((response) => /action=rebuild/u.test(response.url()), { timeout: PAGE_TIMEOUT });
      await remote(site).locator('a[href*="action=rebuild"]').first().click();
      const response = await answered;
      await remote(site).locator("body").waitFor({ state: "attached", timeout: PAGE_TIMEOUT });
      const shown = await messages(site);
      return { status: response.status() === 200 && !shown.crash ? "pass" : "fail", prepared, rebuild: { http: response.status(), errors: shown.errors.length ? shown.errors : undefined, crash: shown.crash ?? undefined } };
    });

    let modelsBefore = [];
    await stage("schema", async () => {
      const answer = collect(await probe(site, { models: plugin.name, step: "tables" }));
      modelsBefore = answer.models ?? [];
      const tables = Object.fromEntries(plugin.tables.map((table, index) => [table, answer.answers?.[index]]));
      // A table file that no model of the plugin names is never created, on any server.
      const used = new Set(modelsBefore.map((model) => model.table).filter(Boolean));
      const absent = Object.entries(tables).filter(([, value]) => !Array.isArray(value));
      const missing = absent.filter(([table]) => used.has(table)).map(([table, value]) => `${table}: ${value?.message ?? "no answer"}`);
      const unused = absent.filter(([table]) => !used.has(table)).map(([table]) => table);
      const thrown = modelsBefore.filter((model) => model.thrown).map((model) => `${model.model}: ${model.thrown}`);
      return { status: missing.length || thrown.length || answer.thrown ? "fail" : "pass", tables: plugin.tables.length, models: modelsBefore.length,
        missing, tables_without_a_model: unused.length ? unused : undefined, thrown, error: answer.thrown ?? answer.unparsed ?? undefined, engine: answer.library?.stats };
    });

    await stage("pages", async () => {
      const visited = [];
      for (const name of pages) {
        const entry = { page: name };
        try {
          entry.http = await open(site, `/${name}`, PAGE_TIMEOUT);
          const shown = await messages(site);
          if (shown.crash) entry.crash = shown.crash;
          if (shown.blank) entry.blank = true;
          if (shown.errors.length) entry.errors = shown.errors;
          // PLAYGROUND_DUMP_FORMS=1 keeps what each page offers, to write a scenario from it.
          if (process.env.PLAYGROUND_DUMP_FORMS === "1") entry.forms = await remote(site).locator("form").evaluateAll((forms) => forms.map((form) => ({
            id: form.id || form.name, action: form.querySelector('input[name="action"]')?.value ?? null,
            fields: [...form.elements].filter((field) => field.name && !["hidden", "submit", "button", "reset"].includes(field.type)).slice(0, 60)
              .map((field) => `${field.name}:${field.type}${field.required ? "*" : ""}${field.tagName === "SELECT" ? `{${[...field.options].slice(0, 5).map((option) => option.value).join("|")}}` : ""}${field.readOnly || field.disabled ? "(ro)" : ""}`),
            buttons: [...form.querySelectorAll("button[onclick], a[onclick]")].slice(0, 12).map((button) => (button.getAttribute("onclick") ?? "").slice(0, 90)),
          }))).catch(() => []);
        } catch (error) {
          entry.error = String(error).split("\n")[0].slice(0, 200);
        }
        visited.push(entry);
      }
      const bad = visited.filter((entry) => entry.error || entry.crash || entry.blank || entry.http >= 500);
      return { status: pages.length === 0 ? "n/a" : bad.length ? "fail" : "pass", visited: visited.length, bad, alerts: visited.filter((entry) => entry.errors).map((entry) => ({ page: entry.page, errors: entry.errors })),
        forms: process.env.PLAYGROUND_DUMP_FORMS === "1" ? visited.map((entry) => ({ page: entry.page, forms: entry.forms })) : undefined };
    });

    // The same invoice as the core flow, saved while the plugin is active.
    await stage("invoice", async () => {
      if (scenario.invoice === false) return skip(scenario.invoiceReason ?? "the scenario leaves the invoice out");
      await probe(site, { step: "barcodes" });
      await open(site, "/EditFacturaCliente?codcliente=000001", PAGE_TIMEOUT);
      const form = await fillInvoice(site);
      const saved = await save(site, () => form.getByRole("button", { name: "Guardar" }).last().click(), /F\d{4}A1/u);
      const rows = (await probe(site, { step: "invoice" })).answers;
      const same = equal(rows, INVOICE.expected("000001"));
      return { status: saved.ui === "pass" && same ? "pass" : "fail", ui: saved.ui, database: same ? "pass" : "fail", errors: saved.errors, crash: saved.crash ?? undefined, rows: same ? undefined : rows };
    });

    // A record of the plugin, through its own edit page.
    const edit = scenario.edit ?? shipped.controllers.find((name) => name.startsWith("Edit") && shipped.models.includes(name.slice(4)) && shipped.controllers.includes(`List${name.slice(4)}`))
      ?? shipped.controllers.find((name) => name.startsWith("Edit") && shipped.models.includes(name.slice(4))) ?? null;
    const model = scenario.model ?? edit?.slice(4) ?? null;
    const list = scenario.list ?? (model && shipped.controllers.includes(`List${model}`) ? `List${model}` : null);
    const markers = [{ text: scenario.markers?.[0] ?? `BRIDGE-${plugin.name}-1`.slice(0, 30), number: "7", option: 0 }, { text: scenario.markers?.[1] ?? `BRIDGE-${plugin.name}-2`.slice(0, 30), number: "9", option: 1 }];
    let created1 = null;
    let code = null;
    let label = null;
    let rowBefore = null;
    const created = await stage("create", async () => {
      if (scenario.operation) return scenario.operation(context());
      if (scenario.dependency) return skip(scenario.dependency);
      if (!edit) return skip("the plugin has no edit page for a model of its own, and no operation is written for it");
      await open(site, `/${edit}${scenario.editQuery ?? ""}`, PAGE_TIMEOUT);
      const form = remote(site).locator(scenario.form ?? `#form${edit}`).first();
      await form.waitFor({ state: "attached", timeout: 20_000 });
      const filled = await fillForm(remote(site), form, scenario, markers[0]);
      label = filled.label;
      created1 = filled;
      // A field that the browser holds back stops the form before it is sent.
      const invalid = await form.evaluate((element) => [...element.querySelectorAll(":invalid")].map((field) => field.name || field.dataset.field || field.id).filter(Boolean));
      const button = await saveButton(form);
      const saved = await save(site, () => press(button), /correctamente|successfully/u, 20_000);
      code = /[?&]code=([^&\s]+)/u.exec(saved.responses.map((entry) => `${entry.refresh ?? ""} ${entry.path}`).join(" "))?.[1] ?? null;
      if (code) code = decodeURIComponent(code);
      if (code) {
        const answer = collect(await probe(site, { row: model, code }));
        rowBefore = answer.row ?? null;
      }
      return { status: saved.ui === "pass" && code && rowBefore ? "pass" : "fail", page: edit, model, code, label, filled: filled.filled, ui: saved.ui,
        database: rowBefore ? "pass" : "fail", errors: saved.errors, alerts: saved.ui === "pass" ? undefined : saved.alerts, crash: saved.crash ?? undefined,
        invalid_fields: invalid.length ? invalid : undefined, responses: saved.ui === "pass" ? undefined : saved.responses };
    });
    const generic = !scenario.operation;

    await stage("list", async () => {
      if (scenario.listOperation) return scenario.listOperation(context());
      if (!generic) return { status: "n/a", reason: "the operation of this plugin has no list" };
      if (created.status !== "pass") return skip("no record was created");
      if (!list) {
        // No list page: open the record again and read the field.
        await open(site, `/${edit}?code=${encodeURIComponent(code)}`, PAGE_TIMEOUT);
        const shown = label ? await remote(site).locator(`${scenario.form ?? `#form${edit}`} [name="${label}"]`).first().inputValue({ timeout: 10_000 }).catch(() => null) : null;
        return { status: shown !== null && Number(shown) === Number(created1.value) || shown === String(created1.value) ? "pass" : "fail", how: "reopened the record: the plugin has no list page of its own", field: label, shown };
      }
      await open(site, `/${list}`, PAGE_TIMEOUT);
      const form = remote(site).locator(`#form${list}`).first();
      const all = await form.locator("tr.clickableListRow").count();
      const query = form.locator('input[name="query"]').first();
      if ((await query.count()) === 0) return { status: all >= 1 ? "pass" : "fail", how: "listed without a search box", rows: all };
      const searched = site.page.waitForResponse((response) => response.request().method() === "POST" && new URL(response.url()).pathname.endsWith(`/${list}`), { timeout: 30_000 }).catch(() => null);
      await query.fill(scenario.listQuery ?? (created1.numeric || created1.options || created1.value == null ? "" : String(created1.value).slice(0, 20)));
      await query.press("Enter");
      await searched;
      await site.page.waitForTimeout(400);
      const found = await remote(site).locator(`#form${list} tr.clickableListRow`).count();
      const shown = await messages(site);
      return { status: all >= 1 && found >= 1 && !shown.crash ? "pass" : "fail", page: list, rows: all, found, errors: shown.errors, crash: shown.crash ?? undefined };
    });

    let rowAfter = null;
    await stage("update", async () => {
      if (scenario.updateOperation) return scenario.updateOperation(context());
      if (!generic) return { status: "n/a", reason: "the operation of this plugin has no update" };
      if (created.status !== "pass") return skip("no record was created");
      if (!label) return skip("the form has no field that can be changed and read back");
      await open(site, `/${edit}?code=${encodeURIComponent(code)}`, PAGE_TIMEOUT);
      const form = remote(site).locator(scenario.form ?? `#form${edit}`).first();
      const field = form.locator(`[name="${label}"]`).first();
      const state = await field.evaluate((element) => ({ tag: element.tagName, locked: element.readOnly || element.disabled }));
      if (state.locked || (created1.options && state.tag !== "SELECT")) return skip(`the form does not let "${label}" be changed once the record is saved, and no other field is named for it`);
      const max = Number(await field.getAttribute("maxlength")) || 0;
      const value = created1.options ? created1.options[1] : created1.numeric ? markers[1].number : max ? markers[1].text.slice(0, max) : markers[1].text;
      if (created1.options) await field.selectOption(value, { force: true });
      else await field.fill(value, { force: true });
      const button = await saveButton(form);
      const saved = await save(site, () => press(button), /correctamente|successfully/u, 20_000);
      rowAfter = collect(await probe(site, { row: model, code })).row ?? null;
      const stored = rowAfter?.[label];
      const same = created1.numeric ? Number(stored) === Number(value) : stored === value;
      return { status: saved.ui === "pass" && same ? "pass" : "fail", ui: saved.ui, database: same ? "pass" : "fail", field: label, value, stored, errors: saved.errors, crash: saved.crash ?? undefined,
        responses: saved.ui === "pass" && same ? undefined : saved.responses };
    });

    await stage("reload", async () => {
      const before = collect(await probe(site, { models: plugin.name, step: "tables" }));
      const invoiceBefore = (await probe(site, { step: "invoice" })).answers;
      const verifyBefore = steps.verify.length ? (await probe(site, { step: "verify" })).answers : null;
      const ms = await reload(site);
      const after = collect(await probe(site, { models: plugin.name, step: "tables" }));
      const invoiceAfter = (await probe(site, { step: "invoice" })).answers;
      const verifyAfter = steps.verify.length ? (await probe(site, { step: "verify" })).answers : null;
      const row = code && model && generic ? collect(await probe(site, { row: model, code })).row ?? null : null;
      const checks = {
        plugin_enabled: Boolean(after.enabled?.includes(plugin.name)),
        tables_equal: equal(before.answers, after.answers),
        models_equal: equal(before.models, after.models),
        invoice_equal: equal(invoiceBefore, invoiceAfter),
        record_equal: code && generic ? equal(row, rowAfter ?? rowBefore) : null,
        verify_equal: verifyBefore ? equal(verifyBefore, verifyAfter) : null,
        same_library: after.library?.sha256 === record.library?.sha256,
      };
      return { status: Object.values(checks).every((value) => value !== false) ? "pass" : "fail", reload_ms: ms, checks, rows: after.answers?.map((answer) => answer?.[0]?.[0] ?? answer), verify: verifyAfter ?? undefined };
    });

    // Disable and remove with the switch and the button of the plugin administration page.
    const disabled = await stage("disable", async () => {
      await open(site, "/AdminPlugins", PAGE_TIMEOUT);
      const control = remote(site).locator(`[onclick*="action=disable&plugin=${plugin.name}&"]`).first();
      if ((await control.count()) === 0) return { status: "fail", error: "the administration page has no disable switch for it" };
      const done = site.page.waitForResponse((response) => /action=disable/u.test(response.url()), { timeout: PAGE_TIMEOUT });
      await control.click({ force: true });
      const response = await done;
      await remote(site).locator("body").waitFor({ state: "attached", timeout: PAGE_TIMEOUT });
      await site.page.waitForTimeout(500);
      const shown = await messages(site);
      const answer = collect(await probe(site, {}));
      const off = Array.isArray(answer.enabled) && !answer.enabled.includes(plugin.name);
      return { status: off && !shown.crash ? "pass" : "fail", http: response.status(), errors: shown.errors, crash: shown.crash ?? undefined, enabled: answer.enabled };
    });
    await stage("uninstall", async () => {
      if (disabled.status !== "pass") return skip("the plugin was not disabled");
      await open(site, "/AdminPlugins", PAGE_TIMEOUT);
      const control = remote(site).locator(`[onclick*="action=remove&plugin=${plugin.name}&"], a[href*="action=remove&plugin=${plugin.name}&"]`).first();
      if ((await control.count()) === 0) {
        const answer = collect(await probe(site, { plugin: plugin.name, action: "remove" }));
        return { status: answer.plugin?.done && !answer.plugin.installed ? "pass" : "fail", how: "Plugins::remove() through the probe: no remove control found on the page", answer: answer.plugin ?? answer };
      }
      const done = site.page.waitForResponse((response) => /action=remove/u.test(response.url()), { timeout: PAGE_TIMEOUT });
      await control.click({ force: true });
      const confirm = remote(site).locator('.modal.show .btn-danger, .modal.show button[type="submit"], .modal.show a.btn-danger').last();
      if (await confirm.count().catch(() => 0)) await confirm.click({ force: true }).catch(() => {});
      const response = await done;
      await remote(site).locator("body").waitFor({ state: "attached", timeout: PAGE_TIMEOUT });
      await site.page.waitForTimeout(500);
      const shown = await messages(site);
      const gone = (await remote(site).locator(`[onclick*="plugin=${plugin.name}&"]`).count()) === 0;
      const home = await open(site, "/", PAGE_TIMEOUT);
      const after = await messages(site);
      return { status: gone && home === 200 && !after.crash && !shown.crash ? "pass" : "fail", http: response.status(), home, errors: shown.errors, crash: shown.crash ?? after.crash ?? undefined };
    });
    return record;
  } finally {
    record.blocked_requests = [...new Set(site.blocked)];
    record.console = [...new Set(site.console)].filter((line) => !/ERR_BLOCKED_BY_CLIENT|ERR_NAME_NOT_RESOLVED/u.test(line)).slice(0, 15);
    record.page_errors = [...new Set(site.pageErrors)].slice(0, 10);
    record.finished_at = new Date().toISOString();
    await site.context.close().catch(() => {});
  }
}

// Exactly one label for each plugin, from what the stages saw. A scenario only says why a
// stage cannot be run here (a service, a dependency): it never turns a failure into a pass.
function classify(record, scenario) {
  const stages = record.stages;
  const names = (status) => Object.entries(stages).filter(([, entry]) => entry.status === status).map(([name]) => name);
  const failed = names("fail");
  const timeouts = names("timeout");
  const skipped = names("skipped");
  if (record.sql_errors.length) return ["SQL incompatibility", `${record.sql_errors.length} database error(s) logged, first in stage ${record.sql_errors[0].stage}: ${record.sql_errors[0].message}`];
  if (stages.install.status !== "pass" || stages.enable?.status !== "pass") {
    const form = stages.install.upload_form ?? {};
    const said = [...(form.errors ?? []), ...(form.warnings ?? []), ...(form.enable_messages ?? [])].join(" | ") || stages.install.error || stages.enable?.error || "";
    if (/extensi[oó]n|extension/iu.test(said)) return ["unsupported PHP-WASM extension", `PHP ${record.php ?? record.runtime}: ${said}`];
    if (/php \d|versi[oó]n de php|php version/iu.test(said)) return ["incompatible host version", `runtime ${record.runtime}: ${said}`];
    if (timeouts.includes("install")) return ["timeout", "the site did not start"];
    return ["baseline failure", said || "install or enable failed"];
  }
  if (timeouts.length) return ["timeout", `stages: ${timeouts.join(", ")}`];
  const own = ["create", "list", "update"];
  if (record.crashes.length || failed.length) {
    if (scenario.external && failed.every((name) => own.includes(name)) && !record.crashes.length) return ["external-service dependency", `${scenario.external}; stages that need it: ${failed.join(", ")}`];
    return ["baseline failure", `failed stages: ${failed.join(", ") || "-"}; crashes: ${record.crashes.length}`];
  }
  if (scenario.external) return ["external-service dependency", scenario.external];
  if (scenario.dependency) return ["unavailable dependency", scenario.dependency];
  if (scenario.unproven) return ["unverified", `every stage passed, but ${scenario.unproven}`];
  if (skipped.length) return ["unverified", `stages not run: ${skipped.map((name) => `${name} (${stages[name].reason})`).join("; ")}`];
  return ["verified pass", "every stage that applies passed"];
}

const browser = await launch(host, browserName);
const summary = [];
try {
  for (const plugin of selected) {
    const file = join(outDir, `${plugin.name}.json`);
    if (existsSync(file)) {
      summary.push(JSON.parse(readFileSync(file, "utf8")));
      continue;
    }
    console.error(`${plugin.name} ${plugin.artifact_version}`);
    let record;
    let timer;
    const holder = {};
    try {
      record = await Promise.race([
        runPlugin(browser, plugin, holder),
        new Promise((_, reject) => { timer = setTimeout(() => reject(new Error(`no result in ${PLUGIN_TIMEOUT / 60_000} minutes`)), PLUGIN_TIMEOUT); }),
      ]);
    } catch (error) {
      await holder.site?.context.close().catch(() => {});
      record = { arm, browser: browserName, name: plugin.name, version: plugin.artifact_version, sha256: plugin.sha256, rank: plugin.rank, groups: plugin.groups,
        stages: { install: { status: "timeout", error: String(error).split("\n")[0].slice(0, 300) } }, sql_errors: [], sql_errors_same_on_mysql: [], app_errors: [], crashes: [], php_errors: [] };
    }
    clearTimeout(timer);
    [record.classification, record.reason] = classify(record, SCENARIOS[plugin.name] ?? {});
    writeFileSync(file, `${JSON.stringify(record, null, 1)}\n`);
    summary.push(record);
    console.error(`  => ${record.classification}: ${record.reason}`);
  }
} finally {
  await browser.close();
}
const names = ["install", "enable", "schema", "pages", "invoice", "create", "list", "update", "reload", "disable", "uninstall"];
console.log(["plugin", ...names, "classification"].join("\t"));
for (const record of summary) console.log([record.name, ...names.map((name) => record.stages[name]?.status ?? "-"), record.classification].join("\t"));
