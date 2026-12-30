// Three flows of a whole site that the other scripts do not have:
//
//   set         twelve modules active together, with data of several of them on the
//               same items: a CSV import, a form, searches, an edit, a delete;
//               then the browser is closed and the site is opened again
//   mapping     Mapping 1.10.0 with markers, upgraded to the release of the
//               inventory: its migration writes one geometry for each marker
//   customvocab CustomVocab 1.7.1 with vocabularies, upgraded in the same way
//   limits      texts as long as their columns and longer, through the API
//
//   node site-flows.mjs --arm <arm> --base http://127.0.0.1:8286 --name final --manifest modules.json \
//        --artifacts <directory of ZIPs> --older <directory with the two older ZIPs> --profiles <directory> \
//        --out <directory> [--browser chromium] [--only set,mapping,customvocab,limits]
//
// With --native the sites are on a database server, as in the other scripts;
// there is no profile then, and opening again is loading the page.
import { existsSync, mkdirSync, readFileSync, rmSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { isDeepStrictEqual } from "node:util";
import { failure, inputUrl, launch, libraryProof, loadManifest, messages, moduleAction, observer, openSite, options, playwright, prepareInputs, refusedByProxy, writeJson } from "./harness.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const given = options({ only: "set,mapping,customvocab,limits" });
const { byName, withDependencies } = loadManifest(given.manifest);
const geocoder = JSON.parse(readFileSync(join(here, "captured/nominatim.json"), "utf8"));
const answer = (target) => ({ body: JSON.stringify(geocoder.addresses[target.searchParams.get("q")] ?? []), type: "application/json" });
const captured = { "https://nominatim.openstreetmap.org/search": answer, "http://nominatim.openstreetmap.org/search": answer };
const capturedDir = join(given.artifacts, "captured");
for (const [url, copy] of Object.entries(JSON.parse(readFileSync(join(capturedDir, "index.json"), "utf8")).files)) {
  captured[url] ??= { path: join(capturedDir, copy.file), type: copy.type };
}
const literal = (value, lang) => ({ type: "literal", property_id: "auto", "@value": value, ...(lang ? { "@language": lang } : {}) });
const scrub = (text) => String(text).replace(/key_(identity|credential)=[^&\s"']*/gu, "key_$1=…");
const results = {};
let version = null;

// A browser with a profile on disk, so that it can be closed and started again.
function profileBrowser(directory) {
  const type = playwright(given.arm)[given.browser];
  process.env.PW_EXPERIMENTAL_SERVICE_WORKER_NETWORK_EVENTS ??= "1";
  return { browserType: () => type, newContext: (more) => type.launchPersistentContext(directory, more) };
}

// What the steps of a site share: the API with a key, and one step between two
// drains of the observer.
async function tools(site, name, checks) {
  const key = await site.probe({ do: "apikey", email: "admin@example.com" });
  const credentials = `key_identity=${key.identity}&key_credential=${key.credential}`;
  const api = async (method, path, json) => {
    const response = await site.request(`/api/${path}${path.includes("?") ? "&" : "?"}${credentials}`, { method, json });
    let body = null;
    try {
      body = JSON.parse(response.text);
    } catch {
      body = null;
    }
    return { status: response.status, total: response.total === null ? null : Number(response.total), body, error: Array.isArray(body) || body?.["o:id"] ? null : (body?.errors ?? scrub(response.text.replace(/\s+/gu, " ")).slice(0, 300)) };
  };
  const step = async (id, description, run, pattern = null) => {
    await site.drain(true);
    let outcome;
    try {
      outcome = await run();
    } catch (error) {
      outcome = { observed: { thrown: scrub(error.message).slice(0, 500) }, ok: false };
    }
    const drained = await site.drain();
    const check = {
      id,
      description,
      ...outcome,
      statements: drained.statements,
      ...(pattern ? { sql: drained.trace.filter((row) => pattern.test(row.sql)).map(({ sql, params }) => ({ sql, params })) } : {}),
      failed_sql: drained.failed.map(({ sql, params, error }) => ({ sql, params, error })),
      exceptions: drained.exceptions.map(({ where, chain }) => ({ where, chain: chain.map((one) => ({ class: one.class, code: one.code, sqlstate: one.sqlstate, message: scrub(one.message).slice(0, 900) })) })),
      php_errors: drained.php.map(({ level, message, at }) => ({ level, message, at })),
    };
    checks.push(check);
    console.log(`${check.ok === true ? "ok      " : check.ok === false ? "FAIL    " : "recorded"} ${name} ${id}${check.failed_sql.length ? ` — ${check.failed_sql.length} failed statement(s): ${check.failed_sql[0].error?.code} ${check.failed_sql[0].error?.message?.slice(0, 120)}` : ""}`);
    return check;
  };
  return { api, step };
}
const finish = (name, site, checks, library, extra = {}) => {
  results[name] = {
    ...extra,
    library: { ...library, extensions: undefined },
    network: { blocked: site.network.blocked(), served_locally: site.network.captured(), refused_by_proxy: { ...refusedByProxy } },
    console_errors: site.consoleErrors.slice(0, 10),
    summary: {
      checks: checks.length,
      ok: checks.filter((check) => check.ok === true).length,
      failed: checks.filter((check) => check.ok === false).map((check) => check.id),
      with_failed_sql: checks.filter((check) => check.failed_sql?.length).map((check) => check.id),
    },
    checks,
  };
};
const rowsOf = (answers) => answers.map((one) => one.rows ?? one.affected ?? { error: one.error });

// ---- several modules together -------------------------------------------------

if (given.only.includes("set")) {
  const wantedModules = ["Common", "Log", "CSVImport", "Access", "CustomVocab", "Mapping", "NumericDataTypes", "DataTypeGeometry", "BulkExport", "EasyAdmin", "AdvancedSearch", "AdvancedResourceTemplate"];
  const names = [];
  for (const name of wantedModules) withDependencies(name, names);
  prepareInputs(given.arm, { artifacts: given.artifacts, files: names.map((name) => byName.get(name).artifact_file) });
  const profile = given.native ? null : join(resolve(given.profiles), `set-${given.name}-${given.browser}`);
  if (profile) {
    rmSync(profile, { recursive: true, force: true });
    mkdirSync(profile, { recursive: true });
  }
  const shared = given.native ? await launch(given.arm, given.browser) : null;
  const setup = {
    arm: given.arm,
    base: given.base,
    captured,
    blueprint: {
      modules: [observer(given.base), ...names.map((name) => ({ name, source: inputUrl(given.base, byName.get(name).artifact_file) }))],
      sites: [{ title: "Set Site", slug: "set", setAsDefault: true }],
      "x-playground": { landingPage: "/admin" },
    },
  };
  let site = await openSite(shared ?? profileBrowser(profile), setup);
  version = site.context.browser()?.version() ?? version;
  const checks = [];
  let { api, step } = await tools(site, "set", checks);
  const library = await libraryProof(site);
  const item = {};
  const property = {};
  const siteId = (await api("GET", "sites")).body[0]["o:id"];
  for (const term of ["dcterms:title", "dcterms:subject", "dcterms:extent", "dcterms:date", "dcterms:spatial", "dcterms:description"]) property[term] = (await api("GET", `properties?term=${term}`)).body[0]["o:id"];

  await step("modules", "The modules that the blueprint installed, all active", async () => {
    const rows = await site.rows("SELECT id, is_active, version FROM module ORDER BY id");
    return { observed: rows, ok: names.every((name) => rows.some(([id, active]) => id === name && Number(active) === 1)) };
  });
  await step("jobs", "The jobs that the modules ran when they were installed, with their logs", async () => {
    const rows = await site.rows("SELECT class, status, log FROM job ORDER BY id");
    return { observed: rows.map(([type, status, log]) => [type, status, status === "completed" ? null : scrub(log ?? "").slice(0, 1500)]), ok: null };
  });
  let vocab = null;
  await step("create/api", "A vocabulary, then six items with a term of it, a number, a date, a geography and a marker each", async () => {
    vocab = (await api("POST", "custom_vocabs", { "o:label": "Colours", "o:terms": ["red", "green", "añil"] })).body?.["o:id"];
    const statuses = [];
    for (const [key, title, colour, number, date, longitude, latitude] of [
      ["one", "Lighthouse of the north", "red", "42", "2020-05-17", -16.2518, 28.4636],
      ["two", "Lighthouse of the south", "green", "-7", "1999-12-31", -16.3159, 28.4874],
      ["three", "Canción del faro", "añil", "1000000", "0800-01-01", -3.7038, 40.4168],
      ["four", "Archive box", "red", "0", "2020-05", -21.9426, 64.1466],
      ["five", "Harbour ledger", "green", "42", "1850", -16.3, 28.45],
      ["six", "To be deleted", "red", "9", "1901-02-03", -16.2, 28.4],
    ]) {
      const made = await api("POST", "items", {
        "o:site": [{ "o:id": siteId }],
        "dcterms:title": [literal(title)],
        "dcterms:subject": [{ type: `customvocab:${vocab}`, property_id: "auto", "@value": colour }],
        "dcterms:extent": [{ type: "numeric:integer", property_id: "auto", "@value": number }],
        "dcterms:date": [{ type: "numeric:timestamp", property_id: "auto", "@value": date }],
        "dcterms:spatial": [{ type: "geography", property_id: "auto", "@value": `POINT(${longitude} ${latitude})` }],
      });
      item[key] = made.body?.["o:id"];
      const marker = item[key] ? await api("POST", "mapping_features", { "o:item": { "o:id": item[key] }, "o:label": `Marker of ${key}`, "o-module-mapping:geography-type": "Point", "o-module-mapping:geography-coordinates": [longitude, latitude] }) : { status: null };
      statuses.push([key, made.status, marker.status, made.error]);
    }
    return { observed: statuses, ok: statuses.every(([, made, marker]) => made === 200 && marker === 200) };
  });
  await step("import/csv", "CSVImport: a file of five rows sent with its two forms, with accents, quotes and an empty cell", async () => {
    const csv = 'Title,Description,Number\n"Rare map, ""first"" copy","Notes, with a comma",7\nCuaderno de Ñandú,"Línea uno\nlínea dos",42\nΕλληνικά,Greek title,\n日本語,Japanese title,-3\nPlain row,lighthouse in a description,42\n';
    const first = await site.form("/admin/csvimport");
    if (!first.form) return { observed: { page: first.page.status, problem: failure(first.page) }, ok: false };
    const fields = [...first.form.fields.filter(([name]) => name !== "source"), ["source", { text: csv, filename: "rows.csv", type: "text/csv" }]];
    const sent = await site.submit(first.form.action, {
      first: fields,
      select: 'form[action*="map"], #content form, form',
      set: {
        "column-property[0][dcterms:title]": property["dcterms:title"],
        "column-property[1][dcterms:description]": property["dcterms:description"],
        "column-property[2][dcterms:extent]": property["dcterms:extent"],
        "column-data-type[2]": "numeric:integer",
      },
    });
    const rows = rowsOf(await site.sql([
      "SELECT status, class FROM job ORDER BY id DESC LIMIT 1",
      "SELECT resource_type, has_err, stats FROM csvimport_import",
      "SELECT COUNT(*) FROM csvimport_entity",
      "SELECT r.title, v.property_id, v.type, v.value FROM resource r JOIN value v ON v.resource_id = r.id JOIN csvimport_entity e ON e.entity_id = r.id ORDER BY v.id",
    ]));
    return { observed: { form_found: Boolean(sent.form), status: sent.sent?.status ?? sent.page?.status, landed: sent.sent?.path ?? null, messages: sent.sent ? messages(sent.sent.text) : messages(sent.page?.text ?? ""), rows }, ok: rows[2]?.[0]?.[0] === 5 && rows[3]?.length === 14 };
  });
  const titles = (response) => (Array.isArray(response.body) ? response.body.map((one) => one["o:title"]) : null);
  const search = async (query) => {
    const response = await api("GET", `items?${query}`);
    return { status: response.status, total: response.total, titles: titles(response), error: response.error };
  };
  const searches = {
    "fulltext lighthouse": "fulltext_search=lighthouse",
    "fulltext faro": "fulltext_search=faro",
    "number > 40": "numeric[int][gt][val]=40&sort_by=id&sort_order=asc",
    "number < 1": "numeric[int][lt][val]=1&sort_by=id&sort_order=asc",
    "date before 1950": "numeric[ts][lt][val]=1950&sort_by=id&sort_order=asc",
    "sorted by number": () => `sort_by=numeric:integer:${property["dcterms:extent"]}&sort_order=desc&per_page=100`,
    "sorted by date": () => `sort_by=numeric:timestamp:${property["dcterms:date"]}&sort_order=asc&per_page=100`,
    "markers 20 km around": `${new URLSearchParams({ mapping_address: "Santa Cruz de Tenerife", mapping_radius: "20", mapping_radius_unit: "km" })}&sort_by=id&sort_order=asc`,
    "colour is exactly green": () => `property[0][property]=${property["dcterms:subject"]}&property[0][type]=eq&property[0][text]=green&sort_by=id&sort_order=asc`,
    "number and text": "numeric[int][gt][val]=40&fulltext_search=lighthouse&sort_by=id&sort_order=asc",
    "all by title": "sort_by=title&sort_order=asc&per_page=100",
  };
  const runSearches = async () => {
    const found = {};
    for (const [name, query] of Object.entries(searches)) found[name] = await search(typeof query === "function" ? query() : query);
    return found;
  };
  await step("searches", "Searches of Omeka and of four modules over the same items", async () => {
    const observed = await runSearches();
    return { observed, ok: Object.values(observed).every((one) => one.status === 200) && observed["markers 20 km around"].titles.length === 4 };
  });
  await step("search/advanced", "AdvancedSearch: its own search page in the administration and on the site, for three searches, and the items that each shows", async () => {
    const known = (await site.rows("SELECT title FROM resource WHERE resource_type = 'Omeka\\\\Entity\\\\Item' ORDER BY id")).map(([title]) => title);
    const observed = {};
    for (const [slug] of await site.rows("SELECT slug FROM search_config ORDER BY id")) {
      for (const path of [`/admin/${slug}`, `/s/set/${slug}`]) {
        for (const q of ["lighthouse", "faro", "nothing of this"]) {
          const response = await site.request(`${path}?${new URLSearchParams({ q })}`);
          const text = response.text.replace(/<(script|style|form|select)[\s\S]*?<\/\1>/giu, " ").replaceAll("&quot;", '"').replace(/<[^>]+>/gu, " ");
          const at = known.map((title) => [text.indexOf(title), title]).filter(([place]) => place >= 0).sort(([a], [b]) => a - b);
          observed[`${path} ${q}`] = { status: response.status, problem: failure(response), items: at.map(([, title]) => title) };
        }
      }
    }
    return { observed, ok: Object.keys(observed).length > 0 && Object.values(observed).every((one) => one.problem === null) };
  });
  await step("edit/form", "The admin form of an item with every module's fields on it: a new title and number", async () => {
    const values = {
      "dcterms:title": [{ type: "literal", property_id: property["dcterms:title"], "@value": "Lighthouse of the north, renamed", is_public: "1" }],
      "dcterms:extent": [{ type: "numeric:integer", property_id: property["dcterms:extent"], "@value": "43", is_public: "1" }],
    };
    const sent = await site.submit(`/admin/item/${item.one}/edit`, { set: { values_json: JSON.stringify(values) } });
    const rows = rowsOf(await site.sql([
      { sql: "SELECT title FROM resource WHERE id = ?", params: [item.one] },
      { sql: "SELECT value FROM numeric_data_types_integer WHERE resource_id = ?", params: [item.one] },
    ]));
    return { observed: { form_found: Boolean(sent.form), status: sent.sent?.status ?? null, problem: sent.sent ? failure(sent.sent) : failure(sent.page), rows }, ok: Boolean(sent.sent) && !failure(sent.sent) && rows[0][0][0] === "Lighthouse of the north, renamed" && Number(rows[1][0][0]) === 43 };
  });
  await step("delete/api", "An item goes, and its rows in the tables of four modules with it", async () => {
    const gone = await api("DELETE", `items/${item.six}`);
    const rows = rowsOf(await site.sql(["value", "numeric_data_types_integer", "numeric_data_types_timestamp", "data_type_geography", "mapping_feature"].map((table) => ({ sql: `SELECT COUNT(*) FROM \`${table}\` WHERE ${table === "mapping_feature" ? "item_id" : "resource_id"} = ?`, params: [item.six] }))));
    return { observed: { status: gone.status, left: rows }, ok: gone.status === 200 && rows.every((one) => Number(one[0][0]) === 0) };
  });
  await step("pages", "The administration's and the site's pages, with every module's listeners", async () => {
    const observed = {};
    for (const path of ["/admin", "/admin/item", `/admin/item/${item.two}`, `/admin/item/${item.two}/edit`, "/admin/item/add", "/admin/item/search", "/admin/module", "/admin/custom-vocab", "/admin/log", "/admin/csvimport/past-imports", "/admin/search-manager", "/admin/access", "/admin/setting", "/admin/site/s/set", "/s/set", "/s/set/item", `/s/set/item/${item.two}`, "/s/set/item/search", "/s/set/mapping/index/browse", "/admin/item.csv", "/s/set/item.json-ld"]) {
      const response = await site.request(path);
      observed[path.replace(/\/\d+/u, "/<id>")] = { status: response.status, problem: failure(response) };
    }
    return { observed, ok: Object.values(observed).every((one) => one.problem === null || one.status === 404) };
  });
  // Everything that the site holds, table by table.
  const tables = async () => {
    const list = (await site.rows("SHOW TABLES")).map(([name]) => name).sort();
    const counts = rowsOf(await site.sql(list.map((name) => `SELECT COUNT(*) FROM \`${name}\``))).map((one) => one[0]?.[0] ?? one);
    const rows = rowsOf(await site.sql([
      "SELECT id, resource_type, title, is_public FROM resource ORDER BY id",
      "SELECT resource_id, property_id, type, value, uri, lang FROM value ORDER BY id",
      "SELECT id, resource, title, text FROM fulltext_search ORDER BY resource, id",
      "SELECT resource_id, property_id, value FROM numeric_data_types_integer ORDER BY id",
      "SELECT resource_id, property_id, value FROM numeric_data_types_timestamp ORDER BY id",
      "SELECT resource_id, property_id, ST_AsText(value), ST_SRID(value) FROM data_type_geography ORDER BY id",
      "SELECT id, item_id, label, ST_AsText(geography) FROM mapping_feature ORDER BY id",
      "SELECT id, label, terms FROM custom_vocab ORDER BY id",
    ]));
    return { counts: Object.fromEntries(list.map((name, index) => [name, counts[index]])), rows };
  };
  let before;
  await step("tables", "Every table of the site counted, and the rows of eight of them", async () => {
    before = await tables();
    return { observed: before, ok: null };
  });
  const searchesBefore = await runSearches();
  if (given.native) {
    await site.reload();
  } else {
    const scope = await site.page.evaluate(() => new URL(document.querySelector("#site-frame").src).searchParams.get("scope"));
    await site.store();
    await site.close(); // the browser goes with its only context
    site = await openSite(profileBrowser(profile), { ...setup, query: `scope=${scope}&` });
  }
  const log = await site.shellLog();
  ({ api, step } = await tools(site, "set", checks));
  await step("reopened/tables", "The browser is closed and started again with its profile, and the site is opened by its scope: the same tables and rows", async () => {
    const after = await tables();
    // The key of this script is new, a session may be, and a module may log the start.
    const grew = Object.fromEntries(Object.entries(after.counts).filter(([name, count]) => count !== before.counts[name]).map(([name, count]) => [name, [before.counts[name], count]]));
    return { observed: { installed_again: /Created site|Running Omeka installer/u.test(log), grew, rows: after.rows.map((one) => one.length) }, ok: isDeepStrictEqual(before.rows, after.rows) && Object.keys(grew).every((name) => ["api_key", "session", "log", "access_log"].includes(name)) && !/Created site/u.test(log) };
  });
  await step("reopened/searches", "The same searches give the same items in the same order", async () => {
    const after = await runSearches();
    const changed = Object.keys(after).filter((name) => !isDeepStrictEqual(after[name], searchesBefore[name]));
    return { observed: { searches: Object.keys(after).length, changed: changed.map((name) => ({ name, before: searchesBefore[name], after: after[name] })) }, ok: changed.length === 0 };
  });
  await step("reopened/write", "The site takes a new item after it was opened again", async () => {
    const made = await api("POST", "items", { "dcterms:title": [literal("After the return")], "dcterms:extent": [{ type: "numeric:integer", property_id: "auto", "@value": "5" }] });
    const [[id, title] = []] = await site.rows("SELECT id, title FROM resource ORDER BY id DESC LIMIT 1");
    return { observed: { status: made.status, title, error: made.error }, ok: made.status === 200 && id === made.body["o:id"] && title === "After the return" };
  });
  finish("set", site, checks, library, { modules: Object.fromEntries(names.map((name) => [name, byName.get(name).artifact_version])) });
  await site.close();
  if (shared) await shared.close();
  if (profile) rmSync(profile, { recursive: true, force: true });
}

// ---- upgrades -------------------------------------------------------------------

// A site with the older release active. The files of the newer one travel inside
// the observer module; probe.php puts them in place, as an administrator who
// replaces the directory of a module does, and the upgrade is the admin form.
async function older(browser, name, oldFile, slug) {
  const newer = byName.get(name);
  prepareInputs(given.arm, { artifacts: given.older, files: [oldFile], inside: { [name]: join(given.artifacts, newer.artifact_file) } });
  const site = await openSite(browser, {
    arm: given.arm,
    base: given.base,
    captured,
    blueprint: {
      modules: [observer(given.base), { name, source: inputUrl(given.base, oldFile) }],
      sites: [{ title: "Upgrade Site", slug, setAsDefault: true }],
      "x-playground": { landingPage: "/admin" },
    },
  });
  const checks = [];
  return { site, checks, newer, ...(await tools(site, name, checks)), library: await libraryProof(site) };
}
const upgrade = ({ site, step, newer }, name, pattern) =>
  step(
    "upgrade",
    `The files of ${name} ${newer.artifact_version} in place of the older ones, then "Upgrade" on the admin module page`,
    async () => {
      const [[was] = []] = await site.rows("SELECT version FROM module WHERE id = ?", [name]);
      const swapped = await site.probe({ do: "swap", id: name });
      const result = await moduleAction(site, "upgrade", name);
      const [[now] = []] = await site.rows("SELECT version FROM module WHERE id = ?", [name]);
      return { observed: { was, now, files: swapped.files ?? swapped, form_found: result.form_found, status: result.status, problem: result.problem, messages: result.messages, state: result.state }, ok: now === newer.artifact_version && result.state === "active" && !result.problem };
    },
    pattern,
  );

if (/mapping|customvocab|limits/u.test(given.only)) {
  const browser = await launch(given.arm, given.browser);
  version = browser.version();

  if (given.only.includes("mapping")) {
    const opened = await older(browser, "Mapping", "Mapping-1.10.0.zip", "map");
    const { site, api, step, checks } = opened;
    const SPATIAL = /mapping|\bST_|geograph|site_page_block/iu;
    const items = [];
    const siteId = (await api("GET", "sites")).body[0]["o:id"];
    // Longitude, latitude and label. The last ones are outside the ranges, which the migration wraps, or are written by PHP with an exponent.
    const markers = [
      [-16.2518, 28.4636, "Santa Cruz point"],
      [-16.3159, 28.4874, "La Laguna «punto» d'accès \"ñ\" 🌋"],
      [-3.7038, 40.4168, null],
      [-21.9426, 64.1466, ""],
      [151.2153, -33.8568, "x".repeat(255)],
      [0, 0, "Zero"],
      [-16.250784312345678, 28.467178123456789, "Many digits"],
      [180, 90, "Upper limits"],
      [-180, -90, "Lower limits"],
      [200.5, 28.4, "Longitude beyond 180"],
      [-541, 95.25, "Both beyond, negative"],
      [0.00001, -0.0000001, "Small numbers"],
    ];
    await step("create", "Twelve markers of Mapping 1.10.0 on three items, the bounds of a map, and a page block with a WMS layer", async () => {
      for (const title of ["Island", "Mainland", "Edges"]) items.push((await api("POST", "items", { "o:site": [{ "o:id": siteId }], "dcterms:title": [literal(title)] })).body["o:id"]);
      const statuses = [];
      for (const [index, [lng, lat, label]] of markers.entries()) {
        const made = await api("POST", "mapping_markers", { "o:item": { "o:id": items[index % 3] }, "o-module-mapping:lat": lat, "o-module-mapping:lng": lng, "o-module-mapping:label": label });
        statuses.push(made.status === 200 ? 200 : [made.status, made.error]);
      }
      const page = await api("POST", "site_pages", { "o:site": { "o:id": siteId }, "o:slug": "maps", "o:title": "Maps", "o:block": [{ "o:layout": "mappingMap", "o:data": { wms: [{ label: "Relief", base_url: "https://example.org/wms", layers: "relief", styles: "", open: "1" }] }, "o:attachment": [{ "o:item": { "o:id": items[0] } }] }] });
      const more = await site.sql([
        { sql: "INSERT INTO mapping (item_id, bounds) VALUES (?, ?)", params: [items[0], "-16.5,27.9,-15.3,28.6"] },
        { sql: "INSERT INTO site_setting (id, site_id, value) VALUES ('mapping_advanced_search_add_marker_presence', ?, 'true')", params: [siteId] },
      ]);
      return { observed: { items: items.length, statuses, page: page.status, more: more.map((one) => one.affected ?? one) }, ok: statuses.every((one) => one === 200) && page.status === 200 };
    });
    const old = "SELECT id, item_id, media_id, lat, lng, label FROM mapping_marker ORDER BY id";
    let labels = []; // as the older module stored them: it writes NULL for an empty one
    await step("markers/before", "The rows of mapping_marker, and the site's page", async () => {
      const page = await site.request("/s/map/page/maps");
      const rows = await site.rows(old);
      labels = rows.map((row) => row[5]);
      return { observed: { rows, page: [page.status, failure(page)] }, ok: failure(page) === null };
    });
    await upgrade(opened, "Mapping", SPATIAL);
    const now = async () =>
      rowsOf(await site.sql([
        "SELECT id, item_id, media_id, label, ST_GeometryType(geography), ST_AsText(geography), ST_SRID(geography), HEX(ST_AsBinary(geography)) FROM mapping_feature ORDER BY id",
        "SELECT id, item_id, bounds FROM mapping ORDER BY id",
        "SHOW TABLES LIKE 'mapping%'",
        "SELECT layout, data FROM site_page_block ORDER BY id",
        "SELECT id, value FROM site_setting WHERE id LIKE 'mapping%'",
        "SHOW COLUMNS FROM mapping_feature",
      ]));
    let after;
    await step("features/after", "The rows of mapping_feature, one for each marker, and what else the upgrade changed", async () => {
      after = await now();
      const wrap = (number, limit) => (number === limit ? number : ((((number + limit) % (2 * limit)) + 2 * limit) % (2 * limit)) - limit);
      const point = (text) => /^POINT\((\S+) (\S+)\)$/u.exec(text ?? "")?.slice(1).map(Number) ?? [NaN, NaN];
      const wrong = markers.map(([lng, lat], index) => ({ index, label: labels[index]?.slice(0, 40) ?? null, wanted: [wrap(lng, 180), wrap(lat, 90)], got: point(after[0]?.[index]?.[5]), sameLabel: after[0]?.[index]?.[3] === labels[index] })).filter(({ wanted, got, sameLabel }) => !sameLabel || !wanted.every((number, axis) => Math.abs(number - got[axis]) < 1e-9));
      return { observed: { features: after[0], mapping: after[1], tables: after[2], blocks: after[3], settings: after[4], columns: after[5], wrong }, ok: after[0]?.length === markers.length && wrong.length === 0 && isDeepStrictEqual(after[2], [["mapping"], ["mapping_feature"]]) };
    });
    await step("use/after", "The upgraded module: radius search, a new feature, an edit, the pages", async () => {
      const around = await api("GET", `mapping_features?${new URLSearchParams({ address: "Santa Cruz de Tenerife", radius: "20", radius_unit: "km", sort_by: "id", sort_order: "asc" })}`);
      const made = await api("POST", "mapping_features", { "o:item": { "o:id": items[0] }, "o:label": "New", "o-module-mapping:geography-type": "Point", "o-module-mapping:geography-coordinates": [-16.25, 28.46] });
      const edited = await api("PATCH", "mapping_features/1", { "o:label": "Edited", "o-module-mapping:geography-type": "Point", "o-module-mapping:geography-coordinates": [-16.2, 28.4] });
      const rows = await site.rows("SELECT id, label, ST_AsText(geography) FROM mapping_feature WHERE id IN (1, ?) ORDER BY id", [made.body?.["o:id"] ?? 0]);
      const pages = [];
      for (const path of ["/s/map/page/maps", `/admin/item/${items[0]}`, `/s/map/item/${items[0]}`, "/s/map/mapping/index/browse"]) {
        const response = await site.request(path);
        pages.push([path.replace(/\d+$/u, "<id>"), response.status, failure(response)]);
      }
      return { observed: { around: { status: around.status, labels: around.body?.map?.((one) => one["o:label"]) ?? around.error }, made: made.status, edited: edited.status, rows, pages }, ok: around.status === 200 && around.body.length === 3 && made.status === 200 && edited.status === 200 && pages.every(([, , problem]) => problem === null) };
    });
    after = await now();
    await site.reload();
    await step("reload", "The same rows after a reload, and the module still upgraded", async () => {
      const again = await now();
      const [[state, installed] = []] = await site.rows("SELECT is_active, version FROM module WHERE id = 'Mapping'");
      const page = await site.request("/admin/module");
      return { observed: { rows: again[0]?.length, active: state, version: installed, needs_upgrade: /module\/upgrade\?id=Mapping|id=Mapping[^"]*"[^>]*upgrade/u.test(page.text.replaceAll("&#x2F;", "/").replaceAll("&#x3F;", "?").replaceAll("&#x3D;", "=")) }, ok: isDeepStrictEqual(after, again) && Number(state) === 1 };
    });
    finish("mapping", site, checks, opened.library, { from: "1.10.0", to: opened.newer.artifact_version });
    await site.close();
  }

  if (given.only.includes("customvocab")) {
    const opened = await older(browser, "CustomVocab", "CustomVocab-1.7.1.zip", "vocab");
    const { site, api, step, checks } = opened;
    const VOCAB = /custom_vocab/iu;
    const made = {};
    await step("create", "Four vocabularies of CustomVocab 1.7.1 (terms, addresses, an item set, and one as a release before 1.7 wrote it) and an item with a term of three", async () => {
      const set = await api("POST", "item_sets", { "dcterms:title": [literal("Places")] });
      for (const [key, body] of [
        ["terms", { "o:label": "Colours", "o:terms": ["red", "añil", 'with "quotes"', "日本語"] }],
        ["uris", { "o:label": "Addresses", "o:uris": { "https://example.org/one": "One", "https://example.org/two": "" } }],
        ["set", { "o:label": "Places", "o:item_set": { "o:id": set.body["o:id"] } }],
        ["old", { "o:label": "Old terms", "o:terms": ["x"] }],
      ]) {
        const vocab = await api("POST", "custom_vocabs", body);
        made[key] = vocab.body?.["o:id"] ?? null;
      }
      const written = await site.sql([{ sql: "UPDATE custom_vocab SET terms = ? WHERE id = ?", params: ["granite\nmármol\n\nbasalt ", made.old] }]);
      const item = await api("POST", "items", { "dcterms:title": [literal("Typed")], "dcterms:subject": [{ type: `customvocab:${made.terms}`, property_id: "auto", "@value": "añil" }], "dcterms:relation": [{ type: `customvocab:${made.uris}`, property_id: "auto", "@id": "https://example.org/one", "o:label": "One" }] });
      return { observed: { made, written: written[0].affected ?? written[0], item: item.status, error: item.error }, ok: Object.values(made).every(Boolean) && item.status === 200 };
    });
    const now = async () => rowsOf(await site.sql(["SELECT id, item_set_id, label, lang, terms, uris FROM custom_vocab ORDER BY id", "SELECT type, value, uri FROM value WHERE type LIKE 'customvocab:%' ORDER BY id", "SHOW COLUMNS FROM custom_vocab"]));
    await step("vocabularies/before", "The rows of custom_vocab", async () => ({ observed: await now(), ok: null }));
    await upgrade(opened, "CustomVocab", VOCAB);
    let after;
    await step("vocabularies/after", "The rows of custom_vocab: the old text is a list now", async () => {
      after = await now();
      return { observed: after, ok: isDeepStrictEqual(JSON.parse(after[0].find(([id]) => id === made.old)[4]), ["granite", "mármol", "basalt"]) || isDeepStrictEqual(Object.values(JSON.parse(after[0].find(([id]) => id === made.old)[4])), ["granite", "mármol", "basalt"]) };
    });
    await step("use/after", "The upgraded module: its pages, an edit, and an item with a term of the converted vocabulary", async () => {
      const page = await site.request("/admin/custom-vocab");
      const edited = await api("PATCH", `custom_vocabs/${made.old}`, { "o:label": "Old terms, edited", "o:terms": ["granite", "mármol", "basalt", "slate"] });
      const item = await api("POST", "items", { "dcterms:title": [literal("Typed again")], "dcterms:subject": [{ type: `customvocab:${made.old}`, property_id: "auto", "@value": "mármol" }] });
      return { observed: { page: [page.status, failure(page)], edited: edited.status, item: item.status, rows: await now() }, ok: failure(page) === null && edited.status === 200 && item.status === 200 };
    });
    after = await now();
    await site.reload();
    await step("reload", "The same rows after a reload", async () => ({ observed: { rows: (await now())[0].length }, ok: isDeepStrictEqual(after, await now()) }));
    finish("customvocab", site, checks, opened.library, { from: "1.7.1", to: opened.newer.artifact_version });
    await site.close();
  }
  if (given.only.includes("limits")) {
    prepareInputs(given.arm);
    const site = await openSite(browser, { arm: given.arm, base: given.base, captured, blueprint: { modules: [observer(given.base)], sites: [{ title: "Limits Site", slug: "limits", setAsDefault: true }], "x-playground": { landingPage: "/admin" } } });
    const checks = [];
    const { api, step } = await tools(site, "limits", checks);
    const library = await libraryProof(site);
    const siteId = (await api("GET", "sites")).body[0]["o:id"];
    const reason = (response) => /Data too long for column '\w+'|SQLSTATE\[\w+\]|\b1406\b/u.exec(JSON.stringify(response.error ?? ""))?.[0] ?? null;
    const page = (slug, title) => api("POST", "site_pages", { "o:site": { "o:id": siteId }, "o:slug": slug, "o:title": title, "o:block": [] });
    // MySQL refuses the longer ones with 1406; spaces at the end are cut without an error.
    for (const [id, what, run, read] of [
      ["page-title-190", "the title of a page with 190 letters of two bytes (VARCHAR(190))", () => page("fits", "ñ".repeat(190)), "SELECT CHAR_LENGTH(title) FROM site_page WHERE slug = 'fits'"],
      ["page-title-191", "one letter more", () => page("long", "ñ".repeat(191)), "SELECT CHAR_LENGTH(title) FROM site_page WHERE slug = 'long'"],
      ["page-title-emoji-190", "190 characters of four bytes", () => page("emoji", "🌋".repeat(190)), "SELECT CHAR_LENGTH(title) FROM site_page WHERE slug = 'emoji'"],
      ["template-label-191", "the label of a resource template with 191 letters (VARCHAR(190))", () => api("POST", "resource_templates", { "o:label": "t".repeat(191) }), "SELECT CHAR_LENGTH(label) FROM resource_template ORDER BY id DESC LIMIT 1"],
      ["template-label-spaces", "the label of a template with 190 letters and 5 spaces", () => api("POST", "resource_templates", { "o:label": `${"s".repeat(190)}     ` }), "SELECT CHAR_LENGTH(label) FROM resource_template ORDER BY id DESC LIMIT 1"],
      ["user-name-191", "the name of a user with 191 letters (VARCHAR(190))", () => api("POST", "users", { "o:email": "long@example.com", "o:name": "u".repeat(191), "o:role": "author", "o:is_active": true }), "SELECT CHAR_LENGTH(name) FROM user WHERE email = 'long@example.com'"],
      ["language-255", "the language of a value with 255 letters (VARCHAR(255))", () => api("POST", "items", { "dcterms:title": [literal("Language that fits", "l".repeat(255))] }), "SELECT CHAR_LENGTH(lang) FROM value ORDER BY id DESC LIMIT 1"],
      ["language-256", "one letter more: neither the item nor its other value stays", () => api("POST", "items", { "dcterms:title": [literal("Language too long", "l".repeat(256))], "dcterms:description": [literal("beside it")] }), "SELECT (SELECT COUNT(*) FROM item), (SELECT COUNT(*) FROM resource), (SELECT COUNT(*) FROM value), (SELECT COUNT(*) FROM fulltext_search WHERE resource = 'items')"],
      ["text-200000", "a value with 200,000 characters (LONGTEXT)", () => api("POST", "items", { "dcterms:title": [literal("Long text")], "dcterms:description": [literal("palabra ".repeat(25000))] }), "SELECT MAX(CHAR_LENGTH(value)) FROM value"],
      ["after-a-refusal", "an item after all of that", () => api("POST", "items", { "dcterms:title": [literal("After a refusal")] }), "SELECT title FROM resource ORDER BY id DESC LIMIT 1"],
    ]) {
      await step(id, `POST with ${what}`, async () => {
        const response = await run();
        return { observed: { status: response.status, refused_with: reason(response), stored: await site.rows(read) }, ok: null };
      });
    }
    await site.reload();
    await step("reload", "The titles and labels after a reload", async () => ({ observed: rowsOf(await site.sql(["SELECT id, title FROM resource ORDER BY id", "SELECT slug, CHAR_LENGTH(title) FROM site_page ORDER BY id", "SELECT CHAR_LENGTH(label) FROM resource_template ORDER BY id"])), ok: null }));
    finish("limits", site, checks, library);
    await site.close();
  }
  await browser.close();
}

// A run of some sections keeps what an earlier run recorded for the others.
const file = join(given.out, "site-flows.json");
const earlier = existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : {};
writeJson(file, { arm: given.name, browser: `${given.browser} ${version ?? ""}`.trim(), results: { ...(earlier.arm === given.name ? earlier.results : {}), ...results } });
console.log(JSON.stringify(Object.fromEntries(Object.entries(results).map(([name, one]) => [name, one.summary]))));
