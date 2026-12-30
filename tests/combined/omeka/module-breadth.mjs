// Every selected Omeka S module on its own fresh browser site: install,
// activate, use what the module adds, create an item, list and search, update,
// reload, uninstall. One record per module, with the outcome of each stage and
// every statement that failed.
//
//   node module-breadth.mjs --arm <arm> --base http://127.0.0.1:8285 --name b0 \
//        --manifest modules.json --artifacts <directory of ZIPs> --out <results directory> \
//        [--evidence <private directory>] [--captured <directory>] [--only A,B] [--redo] [--limit 300000]
//
// A site holds the observer module, the module's documented dependencies
// (active) and the module itself (only downloaded: the run installs it from
// the admin page). The run is resumable: a module that already has a line in
// <evidence>/module-breadth.jsonl is not run again unless --redo is given.
//
// The result is <out>/module-breadth.json: one row per module, the modules that
// the inventory excluded included, so that nothing leaves the denominator.
import { appendFileSync, existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { isDeepStrictEqual } from "node:util";
import { failure, inputUrl, launch, loadManifest, messages, moduleAction, observer, openSite, options, prepareInputs, within, writeJson } from "./harness.mjs";

const given = options({ limit: "300000" });
const { manifest, byName, withDependencies } = loadManifest(given.manifest);
const evidence = given.evidence ?? given.out;
const journal = join(evidence, "module-breadth.jsonl");
const selected = [...new Set([...manifest.cohort, ...manifest.targeted])].filter((name) => !given.only || String(given.only).split(",").includes(name));
const done = new Map();
if (existsSync(journal)) {
  for (const line of readFileSync(journal, "utf8").split("\n").filter(Boolean)) {
    const record = JSON.parse(line);
    if (record.arm === given.name) done.set(record.module, record);
  }
}
// --redo runs the selected modules again; the others keep their journal line.
if (given.redo) for (const name of selected) done.delete(name);

// Public catalog files that the host or a module asks an external service
// for, answered from copies captured once (see their index.json).
const capturedDir = given.captured ?? join(given.artifacts, "captured");
const captured = {};
if (existsSync(join(capturedDir, "index.json"))) {
  for (const [url, copy] of Object.entries(JSON.parse(readFileSync(join(capturedDir, "index.json"), "utf8")).files)) {
    captured[url] = { path: join(capturedDir, copy.file), type: copy.type };
  }
}

const literal = (value, lang) => ({ type: "literal", property_id: "auto", "@value": value, ...(lang ? { "@language": lang } : {}) });
const scrub = (text) => String(text).replace(/key_(identity|credential)=[^&\s"']*/gu, "key_$1=…");
const cut = (text, length = 2000) => (String(text).length > length ? `${String(text).slice(0, length)}…` : String(text));
const words = (html) => String(html ?? "").replace(/<(script|style)[\s\S]*?<\/\1>/giu, " ").replace(/<[^>]+>/gu, " ").replace(/\s+/gu, " ").trim();
const quick = (response) => {
  const problem = failure(response);
  return { status: response.status, problem: problem && response.status >= 500 ? `${problem}: ${cut(scrub(words(response.text)), 300)}` : problem, ms: response.ms };
};

// What only one module can do, where a few lines are enough to do it for real.
const SPECIFIC = {
  Mapping: async ({ api, site, item }) => {
    const made = await api("POST", "mapping_features", { json: { "o:item": { "o:id": item.api }, "o:label": "A marker", "o-module-mapping:geography-type": "Point", "o-module-mapping:geography-coordinates": [-16.25, 28.46] } });
    const rows = await site.rows("SELECT label, ST_AsText(geography) FROM mapping_feature");
    return { what: "a marker through POST /api/mapping_features, read from mapping_feature", ok: made.status === 200 && isDeepStrictEqual(rows, [["A marker", "POINT(-16.25 28.46)"]]), observed: { status: made.status, rows } };
  },
  DataTypeGeometry: async ({ api, site }) => {
    const made = await api("POST", "items", { json: { "dcterms:title": [literal("A place")], "dcterms:spatial": [{ type: "geography", property_id: "auto", "@value": "POINT(-16.25 28.46)" }] } });
    const rows = await site.rows("SELECT ST_AsText(value), ST_SRID(value) FROM data_type_geography WHERE resource_id = ?", [made.body?.["o:id"] ?? 0]);
    // MySQL 8 prints the latitude first once the value has the SRID 4326, which the module gives it after the insert.
    const text = Number(rows[0]?.[1]) === 4326 ? "POINT(28.46 -16.25)" : "POINT(-16.25 28.46)";
    return { what: "a geography value on the item, read from data_type_geography", ok: made.status === 200 && rows.length === 1 && rows[0][0] === text, observed: { status: made.status, rows } };
  },
  CustomVocab: async ({ api, site }) => {
    const vocab = await api("POST", "custom_vocabs", { json: { "o:label": "Colours", "o:terms": ["red", "green", "blue"] } });
    const id = vocab.body?.["o:id"];
    const made = id ? await api("POST", "items", { json: { "dcterms:title": [literal("A colour")], "dcterms:subject": [{ type: `customvocab:${id}`, property_id: "auto", "@value": "green" }] } }) : { status: null };
    const rows = await site.rows("SELECT value, type FROM value WHERE type LIKE 'customvocab:%'");
    return { what: "a vocabulary through POST /api/custom_vocabs and a value of its type", ok: vocab.status === 200 && made.status === 200 && rows.length === 1 && rows[0][0] === "green", observed: { vocab: vocab.status, value: made.status, rows } };
  },
  NumericDataTypes: async ({ api, site }) => {
    const made = await api("POST", "items", {
      json: { "dcterms:title": [literal("A number")], "dcterms:extent": [{ type: "numeric:integer", property_id: "auto", "@value": "42" }], "dcterms:date": [{ type: "numeric:timestamp", property_id: "auto", "@value": "2020-05-17" }] },
    });
    const above = await api("GET", "items?numeric[int][gt][val]=40");
    const below = await api("GET", "items?numeric[int][lt][val]=40");
    const tables = await site.sql(["SELECT value FROM numeric_data_types_integer", "SELECT COUNT(*) FROM numeric_data_types_timestamp"]);
    return {
      what: "numeric:integer and numeric:timestamp values, and the search numeric[int][gt|lt]",
      // The column is NUMERIC(32, 16): MySQL answers "42.0000000000000000". The number is compared, the text is kept.
      ok: made.status === 200 && above.body?.length === 1 && below.body?.length === 0 && tables[0].rows?.length === 1 && Number(tables[0].rows[0][0]) === 42 && isDeepStrictEqual(tables[1].rows, [[1]]),
      observed: { status: made.status, greater_than_40: above.body?.length ?? above.status, less_than_40: below.body?.length ?? below.status, tables: tables.map((answer) => answer.rows ?? answer.error?.message) },
    };
  },
  // The CSV export of the core workflows: Omeka S itself has none.
  BulkExport: async ({ site, slug }) => {
    const items = await site.rows("SELECT id, title FROM resource WHERE resource_type = 'Omeka\\\\Entity\\\\Item' ORDER BY id");
    const formats = {};
    const fetchAll = async (label) => {
      for (const [format, path] of [["admin csv", "/admin/item.csv"], ["admin tsv", "/admin/item.tsv"], ["public csv", `/s/${slug}/item.csv`], ["public json-ld", `/s/${slug}/item.json-ld`]]) {
        const response = await site.request(path);
        formats[`${format}, ${label}`] = { status: response.status, type: response.type, characters: response.text.length, lines: response.text.split("\n").filter(Boolean).length, header: cut(response.text.split("\n")[0], 300), items_whose_title_is_there: items.filter(([, title]) => response.text.includes(title)).length };
      }
    };
    // As installed, the module's columns are identifiers only.
    await fetchAll("columns as installed");
    // The columns of the module's own setting, written where its form writes them.
    const columns = JSON.stringify(["o:id", "dcterms:title", "dcterms:description"]);
    await site.sql([
      { sql: "UPDATE setting SET value = ? WHERE id = 'bulkexport_metadata'", params: [columns] },
      { sql: "UPDATE site_setting SET value = ? WHERE id = 'bulkexport_metadata'", params: [columns] },
    ]);
    await fetchAll("columns id, title, description");
    const withTitles = ["admin csv", "admin tsv", "public csv"].map((format) => formats[`${format}, columns id, title, description`]);
    return {
      what: "CSV, TSV and JSON-LD of the items through /admin/item.<format> and /s/<site>/item.<format>, compared with the table",
      ok: items.length > 0 && Object.values(formats).every((one) => one.status === 200 && one.lines >= 2) && withTitles.every((one) => one.items_whose_title_is_there === items.length && one.lines === items.length + 1) && formats["public json-ld, columns as installed"].items_whose_title_is_there === items.length,
      observed: { items_in_table: items.length, formats },
    };
  },
};

async function runModule(browser, name) {
  const module = byName.get(name);
  const names = withDependencies(name);
  const record = { arm: given.name, module: name, version: module.artifact_version, rank: module.rank, dependencies: names.slice(0, -1).map((one) => `${one} ${byName.get(one).artifact_version}`), stages: {}, started: new Date().toISOString() };
  const slug = "site";
  prepareInputs(given.arm, { artifacts: given.artifacts, files: names.map((one) => byName.get(one).artifact_file) });
  let site;
  const began = Date.now();
  try {
    site = await openSite(browser, {
      arm: given.arm,
      base: given.base,
      captured,
      blueprint: {
        modules: [observer(given.base), ...names.map((one) => ({ name: one, source: inputUrl(given.base, byName.get(one).artifact_file), ...(one === name ? { state: "download" } : {}) }))],
        sites: [{ title: "Breadth", slug, setAsDefault: true }],
        "x-playground": { landingPage: "/admin" },
      },
    });
  } catch (error) {
    record.stages.boot = { ok: false, ms: Date.now() - began, thrown: cut(error.message, 600), timeout: Boolean(error.timeout) || /timeout/iu.test(error.message) };
    return record;
  }
  record.stages.boot = { ok: true, ms: site.bootMs };

  try {
    const key = await site.probe({ do: "apikey", email: "admin@example.com" });
    const credentials = `key_identity=${key.identity}&key_credential=${key.credential}`;
    const api = async (method, path, { json } = {}) => {
      const response = await site.request(`/api/${path}${path.includes("?") ? "&" : "?"}${credentials}`, { method, json });
      let body = null;
      try {
        body = JSON.parse(response.text);
      } catch {
        body = null;
      }
      return { status: response.status, body, total: response.total, text: body ? undefined : cut(response.text.replace(/\s+/gu, " "), 300) };
    };
    const dependenciesState = await site.rows("SELECT id, is_active FROM module ORDER BY id");
    record.modules_before = Object.fromEntries(dependenciesState);
    const missing = names.slice(0, -1).filter((one) => Number(record.modules_before[one]) !== 1);
    if (missing.length) record.dependencies_not_active = missing;

    const item = {};
    const context = { site, api, item, slug };
    // One stage between two drains of the observer.
    const stage = async (id, run) => {
      await site.drain(false);
      const started = Date.now();
      let outcome;
      try {
        outcome = await run();
      } catch (error) {
        outcome = { ok: false, thrown: cut(error.message, 600), timeout: Boolean(error.timeout) };
      }
      let drained = { failed: [], exceptions: [], php: [], omeka_log: "" };
      try {
        drained = await site.drain();
      } catch (error) {
        outcome = { ...outcome, ok: false, drain_failed: cut(error.message, 300) };
      }
      const failed = new Map();
      for (const one of drained.failed) {
        const entry = failed.get(one.sql) ?? { sql: cut(one.sql), params: one.params, types: one.types, request: scrub(one.request), error: one.error ?? null, times: 0 };
        entry.times += 1;
        failed.set(one.sql, entry);
      }
      record.stages[id] = {
        ...outcome,
        ms: Date.now() - started,
        failed_sql: [...failed.values()],
        exceptions: drained.exceptions.map(({ where, chain }) => ({ where, chain: chain.map(({ class: type, code, sqlstate, message }) => ({ class: type, code, sqlstate, message: cut(scrub(message), 1200) })) })).slice(0, 5),
        php_errors: [...new Map(drained.php.map((one) => [`${one.message}@${one.at}`, { level: one.level, message: cut(one.message, 400), at: one.at }])).values()].slice(0, 10),
        log_errors: String(drained.omeka_log ?? "").split("\n").filter((line) => /\b(?:ERR|CRIT|ALERT|EMERG)\b/u.test(line)).map((line) => cut(scrub(line), 400)).slice(0, 5),
        // What Omeka's front script caught and wrote with error_log(): the first line of each entry.
        uncaught: String(drained.php_log ?? "").split("\n").filter((line) => /^\[[^\]]+\] (?!#|\s)(?!PHP (?:Deprecated|Notice|Warning))/u.test(line) && !/^\[[^\]]+\] (?:#\d|Stack trace|Next |\s)/u.test(line)).map((line) => cut(scrub(line.replace(/^\[[^\]]+\] /u, "")), 500)).slice(0, 4),
      };
      // What a failed read says when it is asked again alone, where the
      // observer could not read the error from the connection.
      for (const entry of record.stages[id].failed_sql) {
        if (entry.error || !/^\s*(?:SELECT|SHOW)\b/iu.test(entry.sql) || entry.sql.endsWith("…") || JSON.stringify(entry.params ?? []).includes("[[") || Object.values(entry.params ?? {}).some((value) => value !== null && typeof value === "object")) continue;
        const [answer] = await site.sql([{ sql: entry.sql, params: entry.params ?? [] }]).catch(() => [{}]);
        entry.replayed = answer?.error ? { code: answer.error.code, sqlstate: answer.error.sqlstate, message: cut(answer.error.message, 400) } : answer?.rows ? "answered when asked again alone" : null;
      }
      // "No such table": is the table really not there? Asked of the site itself.
      for (const entry of record.stages[id].failed_sql) {
        const error = errorOf(entry);
        const table = error && Number(error.code) === 1146 ? /Table '(?:[^'.]*\.)?([^']+)' doesn't exist/u.exec(error.message ?? "")?.[1] : null;
        if (table) entry.table_absent = await site.rows("SHOW TABLES LIKE ?", [table]).then((rows) => rows.length === 0, () => null);
        entry.kind = kindOf(entry);
      }
      const s = record.stages[id];
      console.log(`  ${s.ok ? "ok  " : "FAIL"} ${id} ${s.ms} ms${s.failed_sql.length ? ` — ${s.failed_sql.length} failed statement(s)` : ""}${s.thrown ? ` — ${s.thrown.slice(0, 120)}` : ""}`);
      return s;
    };

    const installed = await stage("install", async () => {
      const result = await moduleAction(site, "install", name);
      return { ok: result.state === "active" && !result.problem, ...result };
    });
    if (!installed.ok) return record;

    await stage("activate", async () => {
      const off = await moduleAction(site, "deactivate", name);
      const on = await moduleAction(site, "activate", name);
      return { ok: off.state === "not active" && on.state === "active" && !on.problem && !off.problem, deactivate: { state: off.state, problem: off.problem, messages: off.messages }, activate: { state: on.state, problem: on.problem, messages: on.messages } };
    });

    await stage("create", async () => {
      const siteId = (await api("GET", "sites")).body?.[0]?.["o:id"];
      const made = await api("POST", "items", { json: { "o:site": [{ "o:id": siteId }], "dcterms:title": [literal("Breadth lighthouse")], "dcterms:description": [literal("A beacon by the sea"), literal("Un faro junto al mar", "es")] } });
      item.api = made.body?.["o:id"] ?? null;
      const form = await site.submit("/admin/item/add", { set: { values_json: JSON.stringify({ "dcterms:title": [{ type: "literal", property_id: 1, "@value": "Breadth form item", is_public: "1" }] }) } });
      const rows = await site.rows("SELECT id, title FROM resource WHERE resource_type = 'Omeka\\\\Entity\\\\Item' ORDER BY id");
      item.form = rows.find(([, title]) => title === "Breadth form item")?.[0] ?? null;
      return {
        ok: made.status === 200 && Boolean(item.api) && Boolean(item.form) && !failure(form.sent ?? form.page),
        api: { status: made.status, error: made.body?.errors ?? made.text ?? null },
        admin_form: { found: Boolean(form.form), status: form.sent?.status ?? null, problem: failure(form.sent ?? form.page), messages: form.sent ? messages(form.sent.text).slice(0, 3) : [] },
        rows,
      };
    });

    // What the module adds, and each of those things asked for once.
    await stage("operate", async () => {
      const facts = await site.probe({ do: "module", id: name });
      const adds = facts.adds ?? {};
      const out = { adds: { admin_pages: adds.admin_pages?.length ?? 0, routes: adds.routes?.length ?? 0, api_resources: adds.api_resources ?? [], data_types: (adds.data_types ?? []).filter((one) => typeof one === "string").length, block_layouts: adds.block_layouts ?? [], config_form: Boolean(adds.config_form), listeners: Boolean(adds.listeners), tables: module.database?.creates_tables ?? [] }, exercised: [], hard_failures: [], soft_failures: [] };
      const note = (kind, what, response, soft = false) => {
        const problem = response.problem ?? null;
        if (problem) (soft ? out.soft_failures : out.hard_failures).push({ kind, what, problem, status: response.status ?? null });
        else out.exercised.push(`${kind}: ${what}`);
      };
      if (SPECIFIC[name]) {
        const result = await SPECIFIC[name](context);
        out.specific = result;
        if (result.ok) out.exercised.push(`specific: ${result.what}`);
        else out.hard_failures.push({ kind: "specific", what: result.what, problem: "the result is not the expected one" });
      }
      for (const page of [...new Map((adds.admin_pages ?? []).map((one) => [one.url, one])).values()].slice(0, 8)) {
        const url = page.url.replace(/^.*?(?=\/admin(?:\/|\?|$))/u, "");
        note("admin page", url, quick(await site.request(url)));
      }
      for (const resource of (adds.api_resources ?? []).slice(0, 6)) {
        const answer = await api("GET", `${resource}?per_page=5`);
        // 403/404/405 are answers of the application; 500 is a failure.
        note("api resource", resource, { status: answer.status, problem: answer.status >= 500 ? `HTTP ${answer.status}: ${cut(answer.body?.errors?.error ?? answer.text ?? "", 300)}` : null });
      }
      if (adds.config_form) {
        const sent = await site.submit(`/admin/module/configure?id=${name}`);
        note("configuration form", "read and sent unchanged", { status: sent.sent?.status ?? sent.page.status, problem: failure(sent.sent ?? sent.page) });
      }
      if (adds.block_layouts?.length) {
        const siteId = (await api("GET", "sites")).body?.[0]?.["o:id"];
        const blocks = adds.block_layouts.slice(0, 6);
        const page = await api("POST", "site_pages", { json: { "o:site": { "o:id": siteId }, "o:slug": "blocks", "o:title": "Blocks", "o:block": blocks.map((layout) => ({ "o:layout": layout, "o:data": {} })) } });
        // Blocks without any settings are not a use the module promises.
        note("block layouts", `${blocks.join(", ")} on a page`, { status: page.status, problem: page.status >= 400 ? `HTTP ${page.status}: ${cut(page.body?.errors ? JSON.stringify(page.body.errors) : (page.text ?? ""), 300)}` : null }, true);
        if (page.status === 200) note("block layouts", "the page as a visitor sees it", quick(await site.request(`/s/${slug}/page/blocks`)), true);
      }
      for (const type of (adds.data_types ?? []).filter((one) => typeof one === "string").slice(0, 4)) {
        const answer = await api("POST", "items", { json: { "dcterms:title": [literal(`Typed ${type}`)], "dcterms:relation": [{ type, property_id: "auto", "@value": "1", "@id": "https://example.org/one", "o:label": "one" }] } });
        // A value that the type refuses (422) is an answer, not a failure.
        if (answer.status >= 500) out.soft_failures.push({ kind: "data type", what: type, problem: `HTTP ${answer.status}: ${cut(answer.body?.errors?.error ?? answer.text ?? "", 300)}`, status: answer.status });
        else if (answer.status === 200) out.exercised.push(`data type: ${type} (a value was stored)`);
      }
      // Omeka's own pages, with the module's listeners attached.
      const marked = [];
      for (const path of ["/admin", "/admin/item", `/admin/item/${item.api}`, `/admin/item/${item.api}/edit`, "/admin/setting", `/admin/site/s/${slug}`, `/admin/site/s/${slug}/navigation`, `/admin/site/s/${slug}/page`, "/admin/user/1/edit", `/s/${slug}`, `/s/${slug}/item`, `/s/${slug}/item/${item.api}`]) {
        const raw = await site.request(path);
        const response = quick(raw);
        if (response.problem) out.hard_failures.push({ kind: "omeka page", what: path, problem: response.problem, status: response.status });
        // Laminas writes the slashes of an address as &#x2F;; the Playground gives them back as slashes.
        else if (String(raw.text ?? "").replaceAll("&#x2F;", "/").includes(`/modules/${name}/`)) marked.push(path);
      }
      if (marked.length) out.exercised.push(`its assets are loaded by ${marked.length} of Omeka's pages (${marked.slice(0, 3).join(", ")})`);
      return { ok: out.hard_failures.length === 0, ...out };
    });

    await stage("list_search", async () => {
      const browse = quick(await site.request("/admin/item?sort_by=title&sort_order=asc"));
      const text = await api("GET", "items?fulltext_search=lighthouse");
      const property = await api("GET", "items?property[0][property]=4&property[0][type]=in&property[0][text]=faro");
      const publicBrowse = quick(await site.request(`/s/${slug}/item?fulltext_search=lighthouse`));
      const all = await api("GET", "items?per_page=100&sort_by=id");
      const has = (answer) => Array.isArray(answer.body) && answer.body.some((one) => one["o:id"] === item.api);
      return { ok: !browse.problem && !publicBrowse.problem && has(text) && has(property) && has(all), admin_browse: browse, public_search: publicBrowse, fulltext: { status: text.status, found: has(text), error: text.body?.errors ?? text.text ?? null }, property: { status: property.status, found: has(property), error: property.body?.errors ?? property.text ?? null }, items: all.body?.length ?? null };
    });

    await stage("update", async () => {
      const patched = await api("PATCH", `items/${item.api}`, { json: { "dcterms:title": [literal("Breadth lighthouse, renamed")] } });
      const form = await site.submit(`/admin/item/${item.form}/edit`, { set: { values_json: JSON.stringify({ "dcterms:title": [{ type: "literal", property_id: 1, "@value": "Breadth form item, edited", is_public: "1" }] }) } });
      const rows = await site.rows("SELECT id, title FROM resource WHERE id IN (?, ?) ORDER BY id", [item.api, item.form]);
      const expected = [[item.api, "Breadth lighthouse, renamed"], [item.form, "Breadth form item, edited"]].sort(([a], [b]) => a - b);
      return { ok: patched.status === 200 && !failure(form.sent ?? form.page) && isDeepStrictEqual(rows, expected), api: { status: patched.status, error: patched.body?.errors ?? patched.text ?? null }, admin_form: { status: form.sent?.status ?? null, problem: failure(form.sent ?? form.page) }, rows };
    });

    // The inventory reads table names from the module's code, old upgrade
    // steps included: count only the tables that the site has.
    const present = new Set((await site.rows("SHOW TABLES").catch(() => [])).map(([table]) => table));
    const tables = (module.database?.creates_tables ?? []).filter((table) => present.has(table));
    const snapshot = async () => {
      const answers = await site.sql([
        "SELECT id, is_active, version FROM module ORDER BY id",
        "SELECT id, title, is_public FROM resource ORDER BY id",
        "SELECT resource_id, property_id, type, value, uri, lang FROM value ORDER BY id",
        "SELECT COUNT(*) FROM setting",
        ...tables.map((table) => `SELECT COUNT(*) FROM \`${table}\``),
      ]);
      return answers.map((answer) => answer.rows ?? { error: answer.error?.message });
    };
    await stage("reload", async () => {
      const before = await snapshot();
      await site.reload();
      const after = await snapshot();
      const admin = quick(await site.request("/admin"));
      const state = Number(Object.fromEntries(after[0].map(([id, active]) => [id, active]))[name]);
      // A module may write while the site starts again (a log of events):
      // its tables may grow, not shrink. Everything else must be identical.
      const grew = Object.fromEntries(tables.map((table, index) => [table, [before[4 + index]?.[0]?.[0], after[4 + index]?.[0]?.[0]]]).filter(([, [was, is]]) => Number(is) > Number(was)));
      const kept = isDeepStrictEqual(before.slice(0, 4), after.slice(0, 4)) && tables.every((table, index) => Number.isFinite(Number(before[4 + index]?.[0]?.[0])) && Number(after[4 + index]?.[0]?.[0]) >= Number(before[4 + index]?.[0]?.[0]));
      return { ok: kept && !admin.problem && state === 1, identical: isDeepStrictEqual(before, after), kept, grew, module_active_after: state === 1, admin, resources: after[1]?.length ?? null, values: after[2]?.length ?? null, module_table_rows: Object.fromEntries(tables.map((table, index) => [table, after[4 + index]?.[0]?.[0] ?? after[4 + index]])) };
    });

    await stage("uninstall", async () => {
      const result = await moduleAction(site, "uninstall", name);
      const left = [];
      for (const table of tables) {
        if ((await site.rows("SHOW TABLES LIKE ?", [table])).length) left.push(table);
      }
      const admin = quick(await site.request("/admin/item"));
      const kept = await site.rows("SELECT COUNT(*) FROM resource WHERE id = ?", [item.api]);
      return { ok: result.state === "not installed" && !result.problem && !admin.problem && Number(kept[0][0]) === 1, ...result, tables_left: left, admin_after: admin, item_kept: Number(kept[0][0]) === 1 };
    });
  } catch (error) {
    record.thrown = cut(error.message, 600);
    record.timeout = Boolean(error.timeout) || /^timeout|timed out/iu.test(error.message);
  } finally {
    record.console_errors = [...new Set(site.consoleErrors)].slice(0, 10);
    record.network = { blocked: site.network.blocked(), served_locally: site.network.captured() };
    record.ms = Date.now() - began;
    await site.close().catch(() => {});
  }
  return record;
}

// A module may ask for a table of another module to learn whether it is
// installed. Error 1146 for a table that the site does not have is the answer
// MySQL gives too, so it is a question about the schema and not a refusal.
// Every other error counts as a refused statement.
const errorOf = (entry) => entry.error ?? (entry.replayed && typeof entry.replayed === "object" ? entry.replayed : null);
function kindOf(entry) {
  const error = errorOf(entry);
  if (!error) return "error not read";
  return Number(error.code) === 1146 && entry.table_absent === true ? "state of the schema (no such table, and the site has no such table)" : "refused statement";
}

const ORDER = ["boot", "install", "activate", "create", "operate", "list_search", "update", "reload", "uninstall"];
// Exactly one label per module.
export function classify(record) {
  const stages = record.stages ?? {};
  // A question about the schema's state that the module handles is not a refusal.
  const counts = (id) => (stages[id]?.failed_sql ?? []).filter((one) => !(stages[id].ok && /^state of the schema/u.test(one.kind ?? kindOf(one))));
  const failedSql = ORDER.flatMap(counts);
  const failedStages = ORDER.filter((id) => stages[id] && !stages[id].ok);
  const text = JSON.stringify([record.thrown ?? "", ...ORDER.map((id) => [stages[id]?.messages, stages[id]?.thrown, stages[id]?.exceptions, stages[id]?.php_errors, stages[id]?.hard_failures, stages[id]?.uncaught])]);
  const missing = ORDER.filter((id) => !stages[id]);
  if (record.timeout || ORDER.some((id) => stages[id]?.timeout)) return ["timeout", `stage ${failedStages[0] ?? missing[0] ?? "?"}`];
  if (stages.boot && !stages.boot.ok) return ["browser/runtime failure", `the site did not start: ${stages.boot.thrown}`];
  if (record.dependencies_not_active?.length) return ["unavailable dependency", `not active after provisioning: ${record.dependencies_not_active.join(", ")}`];
  if (failedSql.length) {
    const surfaced = failedStages.filter((id) => counts(id).length);
    return ["SQL incompatibility", surfaced.length ? `a statement failed and stage ${surfaced.join(", ")} failed` : `every stage passed; ${failedSql.length} statement(s) failed and the module went on`];
  }
  if (failedStages.length || record.thrown) {
    const extension = /requires? (?:the )?(?:PHP )?(?:(\w+) )?extension|PHP extension "?(\w+)|Undefined constant \\*"?(?:[\w\\]*\\)?(PDO::MYSQL|SODIUM|LDAP|CURL|IMAGICK|XSL)\w*|Call to undefined function (\w+)|Class \\*"(Imagick|IntlDateFormatter|SoapClient|ZipArchive|XSLTProcessor)\\*" not found/iu.exec(text);
    if (extension) return ["unsupported PHP-WASM extension", `stage ${failedStages[0] ?? "?"}: ${cut(extension[0].replace(/\\+"?/gu, " ").trim(), 120)}`];
    if (/module "?[A-Za-z]+"? (?:is required|must be|should be)|requires? (?:the )?modules?|dependenc/iu.test(text) && failedStages[0] === "install") return ["unavailable dependency", "the installer asked for a module that is not there"];
    // The module says itself that it needs a service that is not there.
    const service = /Missing \w+ API URL|API (?:key|URL|endpoint) (?:is )?(?:missing|required|not (?:set|configured))/iu.exec(text);
    if (service) return ["external-service dependency", `stage ${failedStages[0] ?? "?"}: ${service[0]}`];
    const external = Object.keys(record.network?.blocked ?? {}).filter((key) => !/codejar/u.test(key));
    if (external.length) return ["external-service dependency", `stage ${failedStages[0] ?? "?"}; refused: ${external.slice(0, 3).join(", ")}`];
    // What failed first, and the last exception of that stage, in the reason.
    const first = stages[failedStages[0]] ?? {};
    const hard = first.hard_failures?.[0];
    const cause = first.exceptions?.[0]?.chain?.at(-1)?.message ?? first.uncaught?.[0];
    const detail = [hard ? `${hard.kind} ${hard.what}: ${String(hard.problem).split(":")[0]}` : (first.thrown ?? first.problem ?? null), cause ? cut(cause, 160) : null].filter(Boolean).join(" — ");
    return ["baseline failure", record.thrown && !failedStages.length ? `the run stopped: ${record.thrown}` : `stage ${failedStages.join(", ")}${detail ? `: ${detail}` : ""}`];
  }
  if (missing.length) return ["unverified", `stages not run: ${missing.join(", ")}`];
  if (!(stages.operate.exercised ?? []).length) return ["unverified", "every stage passed with the module active and no statement failed, but it adds no page, API resource, form, block, data type or asset of its own that could be asked for"];
  return ["verified pass", `${stages.operate.exercised.length} of the module's own features answered`];
}

let browser = await launch(given.arm, given.browser);
let since = 0;
for (const name of selected) {
  if (done.has(name)) continue;
  console.log(`${name} ${byName.get(name).artifact_version}`);
  // A new browser now and then keeps its memory small.
  if ((since += 1) % 20 === 0) {
    await browser.close();
    browser = await launch(given.arm, given.browser);
  }
  let record;
  try {
    record = await within(Number(given.limit), runModule(browser, name), `module ${name}`);
  } catch (error) {
    record = { arm: given.name, module: name, version: byName.get(name).artifact_version, stages: {}, thrown: cut(error.message, 600), timeout: true };
    // The site of a module that ran out of time is still open: start clean.
    await browser.close().catch(() => {});
    browser = await launch(given.arm, given.browser);
  }
  [record.classification, record.reason] = classify(record);
  console.log(`  => ${record.classification} (${record.reason})`);
  appendFileSync(journal, `${JSON.stringify(record)}\n`);
  done.set(name, record);
}
const chromium = browser.version();
await browser.close();

// The summary: every selected module, and every module the inventory excluded.
const rows = [...new Set([...manifest.cohort, ...manifest.targeted])].map((name) => {
  const record = done.get(name);
  if (!record) return { module: name, version: byName.get(name).artifact_version, classification: "skipped", reason: "not run in this invocation (--only)" };
  const stages = Object.fromEntries(ORDER.map((id) => [id, record.stages[id] ? (record.stages[id].ok ? "ok" : "failed") : "not run"]));
  // The rule of this script, also for lines that an earlier run wrote.
  [record.classification, record.reason] = classify(record);
  return {
    module: name,
    version: record.version,
    rank: record.rank ?? null,
    dependencies: record.dependencies ?? [],
    classification: record.classification,
    reason: record.reason,
    stages,
    ms: record.ms ?? null,
    exercised: record.stages.operate?.exercised ?? [],
    soft_failures: record.stages.operate?.soft_failures ?? [],
    hard_failures: record.stages.operate?.hard_failures ?? [],
    specific: record.stages.operate?.specific ?? null,
    failed_sql: ORDER.flatMap((id) => (record.stages[id]?.failed_sql ?? []).map((one) => ({ stage: id, ...one, kind: one.kind ?? kindOf(one) }))),
    exceptions: ORDER.flatMap((id) => (record.stages[id]?.exceptions ?? []).map((one) => ({ stage: id, ...one }))).slice(0, 6),
    php_errors: ORDER.flatMap((id) => (record.stages[id]?.php_errors ?? []).map((one) => ({ stage: id, ...one }))).slice(0, 10),
    stage_notes: Object.fromEntries(ORDER.filter((id) => record.stages[id] && !record.stages[id].ok).map((id) => [id, { thrown: record.stages[id].thrown, problem: record.stages[id].problem, messages: record.stages[id].messages, api: record.stages[id].api, admin_form: record.stages[id].admin_form, fulltext: record.stages[id].fulltext, property: record.stages[id].property, identical: record.stages[id].identical, tables_left: record.stages[id].tables_left }])),
    console_errors: record.console_errors ?? [],
    blocked_network: record.network?.blocked ?? {},
  };
});
for (const excluded of manifest.exclusions ?? []) {
  rows.push({ module: excluded.name, version: excluded.latest_version ?? null, rank: excluded.rank ?? null, classification: "incompatible host version", reason: excluded.reason ?? excluded.exclusion ?? "excluded by the inventory", stages: Object.fromEntries(ORDER.map((id) => [id, "not run"])) });
}
const counts = {};
for (const row of rows) counts[row.classification] = (counts[row.classification] ?? 0) + 1;
writeJson(join(given.out, "module-breadth.json"), { arm: given.name, browser: `${given.browser} ${chromium}`, omeka: manifest.host?.version ?? null, written: new Date().toISOString(), denominator: rows.length, counts, stage_order: ORDER, modules: rows });
console.log(JSON.stringify({ denominator: rows.length, counts }));
