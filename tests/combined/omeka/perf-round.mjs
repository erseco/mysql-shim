#!/usr/bin/env node
// One performance round of Omeka S in the Playground, for one built arm.
//
//   node perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json>
//
// Starts the arm's own server (scripts/dev-server.mjs) on 127.0.0.1:<port>,
// opens the site in a new browser context with an empty profile, runs the flow
// list once, stops the server and writes the JSON. PERF.md, beside this file,
// describes the flows, the output and the files an arm must hold.
//
// With --native <omeka directory> --base <address> in place of --port, the
// same flow list runs on a control site that a database server holds
// (native/stack.sh): no server is started, nothing is timed (every ms is
// null), and the checks of each flow are the result.
//
// Exit 0: the round was measured (a flow may have failed in the application).
// Exit 1: the harness broke; the reason is in harness.error of the JSON.
import { spawn } from "node:child_process";
import { existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { createServer } from "node:http";
import { loadavg } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { INPUTS, failure, inputUrl, loadManifest, observer, openSite, playwright, prepareInputs, sha256, sleep, useNative, within } from "./harness.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const startedAt = performance.now();
const SEED = 20261229;
const ITEMS = 40;
const ROUND_LIMIT_MS = 600_000;
const FLOWS = ["cold-start", "item-with-values", "exact-property-search", "full-text-search", "mapping-radius-search", "reload"];

const given = {};
for (let i = 2; i < process.argv.length; i += 2) given[String(process.argv[i]).replace(/^--/u, "")] = process.argv[i + 1];

const result = {
  app: "omeka",
  browser: given.browser ?? null,
  browserVersion: null,
  bridge: { checksum: null, files: null },
  flows: [],
  statements: null,
  memory: { jsHeapPeakBytes: null, wasmMemoryBytes: null, note: "not read" },
  storage: { databaseBytes: null, note: "not read" },
  harness: { ok: false, error: null, seconds: 0 },
  detail: { seed: SEED, items: ITEMS, loadAverage1m: null, bundle: null, flows: {} },
};

// ---- the fixed data of a round ----------------------------------------------

// The same numbers in every round and arm (mulberry32).
function generator(seed) {
  let state = seed >>> 0;
  return () => {
    state = (state + 0x6d2b79f5) >>> 0;
    let t = state;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

const CREATORS = ["amaro", "benitez", "cabrera", "delgado", "estevez", "fuentes", "galvan", "herrera"];
const SUBJECTS = ["cartography", "navigation", "botany", "geology", "commerce", "astronomy", "music", "medicine", "printing", "weaving"];
// Words that the full-text flow asks for; they occur in descriptions only.
const MARKS = ["lighthouse", "harbor", "archive", "ledger", "volcano", "orchard"];
const FILLER = [
  "account", "bundle", "copied", "drawn", "entry", "folded", "gathered", "handwritten", "inked", "journal", "kept", "letter",
  "margin", "noted", "ordered", "parcel", "quarter", "record", "sealed", "tally", "undated", "volume", "written", "yearly",
  "binding", "column", "damp", "edges", "faded", "gilded", "heavy", "island", "joined", "known", "loose", "mended",
];
const CENTRES = {
  "Santa Cruz de Tenerife": [28.467178, -16.2507843],
  Reykjavik: [64.145981, -21.9422367],
};

function fixture() {
  const next = generator(SEED);
  const pick = (list) => list[Math.floor(next() * list.length)];
  const items = [];
  for (let index = 0; index < ITEMS; index += 1) {
    const number = String(index + 1).padStart(3, "0");
    const words = Array.from({ length: 12 }, () => pick(FILLER));
    const marks = MARKS.filter(() => next() < 0.3);
    for (const mark of marks) words.splice(Math.floor(next() * words.length), 0, mark);
    const first = pick(SUBJECTS);
    let second = pick(SUBJECTS);
    while (second === first) second = pick(SUBJECTS);
    items.push({
      identifier: `perf-${number}`,
      title: `Record ${number} ${pick(FILLER)} ${pick(FILLER)}`,
      description: `${words.join(" ")}.`,
      creator: pick(CREATORS),
      subjects: [first, second],
      date: String(1850 + Math.floor(next() * 100)),
      marks,
    });
  }
  // Markers: 12 items a few kilometres from the first centre, 4 near the
  // second, 12 far from both (around Madrid).
  const near = (centre, spread) => [centre[0] + (next() - 0.5) * spread, centre[1] + (next() - 0.5) * spread];
  const markers = items.slice(0, 28).map((item, index) => {
    const place = index < 12 ? "Santa Cruz de Tenerife" : index < 16 ? "Reykjavik" : "far";
    const [latitude, longitude] = place === "far" ? near([40.4168, -3.7038], 0.1) : near(CENTRES[place], place === "Reykjavik" ? 0.04 : 0.08);
    return { item: item.identifier, place, latitude: Number(latitude.toFixed(6)), longitude: Number(longitude.toFixed(6)) };
  });
  return { items, markers };
}

// ---- in the page ------------------------------------------------------------

// In the frame that the Service Worker controls: the requests one after the
// other, and the time from the first one sent to the last answer read.
async function frameBatch({ requests, timeout, stopOnError }) {
  const site = new URL(document.querySelector("#remote-frame").getAttribute("src"), window.location.href);
  const root = site.pathname.match(/^(.*\/playground\/[^/]+\/[^/]+)\//u)[1];
  const texts = [];
  const answers = [];
  const started = performance.now();
  for (const one of requests) {
    const init = { method: one.method ?? "GET", headers: one.headers ?? {}, cache: "no-store", signal: AbortSignal.timeout(timeout) };
    if (one.body !== undefined) init.body = one.body;
    const response = await fetch(root + one.path, init);
    texts.push(await response.text());
    answers.push({ status: response.status, total: response.headers.get("omeka-s-total-results") });
    if (stopOnError && response.status >= 400) break;
  }
  const ms = performance.now() - started;
  // After the clock stopped: what the checks need from each answer.
  answers.forEach((answer, index) => {
    const text = texts[index];
    answer.bytes = text.length;
    answer.start = text.slice(0, 700);
    try {
      const body = JSON.parse(text);
      answer.ids = Array.isArray(body) ? body.map((one) => one["o:id"]) : (body?.["o:id"] ?? null);
      answer.error = body?.errors?.error ?? null;
    } catch {
      answer.ids = null;
    }
  });
  return { ms, answers };
}

// Chromium only: remember every WebAssembly.Memory that the PHP worker reads
// from an instance, so that its size can be read later. Put before the
// worker's own code. Only the getter of Instance.exports is wrapped, which is
// read when a module is instantiated: wrapping WebAssembly.instantiate itself
// stops PHP from loading its intl extension.
const MEMORY_HOOK = `{
  const seen = (globalThis.__roundMemories = []);
  const exportsOf = Object.getOwnPropertyDescriptor(WebAssembly.Instance.prototype, "exports");
  Object.defineProperty(WebAssembly.Instance.prototype, "exports", {
    ...exportsOf,
    get() {
      const all = exportsOf.get.call(this);
      try {
        const memory = all.memory;
        if (memory instanceof WebAssembly.Memory && !seen.includes(memory)) seen.push(memory);
      } catch {}
      return all;
    },
  });
}
`;

// WebKit only: Playwright does not see there what a worker requests, so the
// PHP worker itself does what the harness's guard does in the other browsers.
// Put before the worker's own code: the ICU data comes from the arm's copy,
// the geocoder's answers from the captured ones, and any other address that is
// not the arm's is refused and counted.
const workerGuard = (addresses) => `{
  const answers = ${JSON.stringify(addresses)};
  const log = (globalThis.__roundNetwork = { served: {}, refused: {} });
  const count = (group, key) => (group[key] = (group[key] || 0) + 1);
  const original = globalThis.fetch;
  globalThis.fetch = function (input, init) {
    let url;
    try {
      url = new URL(typeof input === "string" || input instanceof URL ? input : input.url, self.location.href);
    } catch {
      return original.call(this, input, init);
    }
    const inner = url.searchParams.get("url");
    let target = url.origin === self.location.origin ? null : url;
    if (inner && (inner.startsWith("http://") || inner.startsWith("https://")) && (target || url.pathname.startsWith("/__addon_proxy__"))) target = new URL(inner);
    if (!target || target.protocol === "data:" || target.protocol === "blob:") return original.call(this, input, init);
    if (target.pathname.includes("/@php-wasm/web@") && target.pathname.endsWith("/shared/icu.dat")) {
      count(log.served, target.origin + target.pathname);
      return original.call(this, self.location.origin + "/node_modules/@php-wasm/web/shared/icu.dat", init);
    }
    if (target.origin + target.pathname === "https://nominatim.openstreetmap.org/search") {
      count(log.served, target.origin + target.pathname + target.search);
      return Promise.resolve(new Response(JSON.stringify(answers[target.searchParams.get("q")] || []), { status: 200, headers: { "content-type": "application/json" } }));
    }
    count(log.refused, ((init && init.method) || (input && input.method) || "GET") + " " + target.origin + target.pathname);
    return Promise.reject(new TypeError("refused by the harness"));
  };
}
`;

// ---- the round --------------------------------------------------------------

class FlowFailed extends Error {}
const cut = (text, length = 400) => (String(text).length > length ? `${String(text).slice(0, length)}…` : String(text));
const words = (html) => String(html ?? "").replace(/<[^>]+>/gu, " ").replace(/\s+/gu, " ").trim();

async function round(arm, base, browser, proxy) {
  const { byName } = loadManifest(join(here, "modules.json"));
  const mapping = byName.get("Mapping");
  const archive = join(arm, INPUTS, mapping.artifact_file);
  if (sha256(readFileSync(archive)) !== mapping.artifact_sha256) throw new Error(`${INPUTS}/${mapping.artifact_file} is not the archive of modules.json`);
  prepareInputs(arm);

  const geocoder = JSON.parse(readFileSync(join(here, "captured/nominatim.json"), "utf8"));
  const captured = {
    "https://nominatim.openstreetmap.org/search": (target) => ({
      body: JSON.stringify(geocoder.addresses[target.searchParams.get("q")] ?? []),
      type: "application/json",
    }),
  };
  const data = fixture();
  const chromium = given.browser === "chromium";
  const before = chromium ? MEMORY_HOOK : given.browser === "webkit" ? workerGuard(geocoder.addresses) : null;
  const slug = "perf";

  // cold-start: from the navigation to a site that did not exist, with the two
  // modules of the round installed, until it is usable (measure() ends it).
  const site = await openSite(browser, {
    arm,
    base,
    captured,
    // Whatever the guard does not answer goes to the proxy that refuses it.
    contextOptions: { proxy: { server: proxy.url, bypass: "127.0.0.1" } },
    prepare: async (context) => {
      if (!before) return;
      await context.route(/\/dist\/php-worker\.bundle\.js(?:\?.*)?$/u, async (route) => {
        const response = await route.fetch();
        await route.fulfill({ response, body: before + (await response.text()) });
      });
    },
    blueprint: {
      modules: [observer(base), { name: "Mapping", source: inputUrl(base, mapping.artifact_file) }],
      sites: [{ title: "Performance round", slug, setAsDefault: true }],
    },
  });
  const inWorker = { served: {}, refused: {}, seen: false };
  try {
    await measure(site, { data, chromium, slug, inWorker });
  } finally {
    Object.assign(result.detail, { network: { blocked: site.network.blocked(), servedLocally: site.network.captured(), ...(given.browser === "webkit" ? { refusedInWorker: inWorker.refused, servedInWorker: inWorker.served } : {}) }, consoleErrors: site.consoleErrors.slice(0, 8).map((one) => cut(one, 300)) });
    await site.close().catch(() => {});
  }
}

async function measure(site, { data, chromium, slug, inWorker }) {
  const flows = result.flows;
  const perFlow = result.detail.flows;
  let statements = 0;
  let phpPeak = null;
  const heap = [];
  const wasm = [];
  let totals = null;
  // After each flow: what the observer counted, and the memory figures.
  const account = async (name) => {
    const drained = await site.drain();
    statements += drained.statements;
    if (drained.php_peak_bytes !== null) phpPeak = Math.max(phpPeak ?? 0, drained.php_peak_bytes);
    perFlow[name] = {
      ...perFlow[name],
      requests: drained.requests,
      statements: drained.statements,
      failedStatements: drained.failed.length,
      firstFailedStatement: drained.failed[0] ? { sql: cut(drained.failed[0].sql, 300), error: drained.failed[0].error?.message ?? null } : null,
      ...(totals ? { totals } : {}),
    };
    totals = null;
    if (given.browser === "webkit") {
      // What the guard inside the PHP worker answered and refused since the last time.
      for (const worker of site.page.workers()) {
        const log = await worker
          .evaluate(() => {
            const log = globalThis.__roundNetwork;
            if (!log) return null;
            const copy = { served: log.served, refused: log.refused };
            log.served = {};
            log.refused = {};
            return copy;
          })
          .catch(() => null);
        if (!log) continue;
        inWorker.seen = true;
        for (const group of ["served", "refused"]) for (const [key, times] of Object.entries(log[group])) inWorker[group][key] = (inWorker[group][key] ?? 0) + times;
      }
    }
    if (!chromium) return;
    heap.push(await site.page.evaluate(() => performance.memory?.usedJSHeapSize ?? null));
    for (const worker of site.page.workers()) {
      const sizes = await worker.evaluate(() => (globalThis.__roundMemories ?? []).map((memory) => memory.buffer.byteLength)).catch(() => []);
      wasm.push(sizes.reduce((sum, bytes) => sum + bytes, 0));
      if (sizes.length) perFlow[name].wasmMemories = sizes;
    }
  };
  // A control site has no frame of the Playground: the same requests, one
  // after the other, through its page, and no time.
  const nativeBatch = async (requests, { stopOnError = false } = {}) => {
    const answers = [];
    for (const one of requests) {
      const response = await site.request(one.path, { method: one.method ?? "GET", headers: one.headers ?? {}, body: one.body });
      const answer = { status: response.status, total: response.total, bytes: response.text.length, start: response.text.slice(0, 700), ids: null, error: null };
      try {
        const body = JSON.parse(response.text);
        answer.ids = Array.isArray(body) ? body.map((item) => item["o:id"]) : (body?.["o:id"] ?? null);
        answer.error = body?.errors?.error ?? null;
      } catch {
        // Not JSON: a page.
      }
      answers.push(answer);
      if (stopOnError && response.status >= 400) break;
    }
    return { ms: null, answers };
  };
  const batch = given.native ? nativeBatch : (requests, options = {}) => within(310_000, site.page.frame({ url: /remote\.html/u }).evaluate(frameBatch, { requests, timeout: 120_000, stopOnError: false, ...options }), "a batch of requests");
  // A flow: its time when what it awaits arrived, or why it failed.
  const flow = async (name, run) => {
    try {
      const ms = await run();
      flows.push({ name, ok: true, ms: given.native ? null : Math.round(ms * 10) / 10 });
    } catch (error) {
      if (!(error instanceof FlowFailed)) throw error;
      flows.push({ name, ok: false, error: cut(error.message) });
    }
    await account(name);
  };
  const expectStatuses = (answers, requests) => {
    answers.forEach((answer, index) => {
      if (answer.status !== 200) throw new FlowFailed(`${requests[index].method ?? "GET"} ${requests[index].path.replace(/[?&]key_identity=[^&]*&key_credential=[^&]*/u, "")}: HTTP ${answer.status}: ${cut(answer.error ?? words(answer.start), 240)}`);
      if (failure({ status: answer.status, text: answer.start })) throw new FlowFailed(`${requests[index].path}: ${failure({ status: answer.status, text: answer.start })}`);
    });
    if (answers.length !== requests.length) throw new FlowFailed(`${answers.length} of ${requests.length} requests were answered`);
  };
  const expectTotals = (answers, requests) => {
    // Kept in detail.flows: the total read for every request that has an expected one.
    totals = requests.flatMap((request, index) => (request.total === undefined ? [] : [{ expected: request.total, read: answers[index] ? Number(answers[index].total) : null }]));
    requests.forEach((request, index) => {
      if (request.total !== undefined && Number(answers[index].total) !== request.total) {
        throw new FlowFailed(`${request.path.replace(/[?&]key_identity=[^&]*&key_credential=[^&]*/u, "")}: ${answers[index].total} results, ${request.total} expected`);
      }
    });
  };

  // cold-start ends when the new site answers its first request.
  const first = await batch([{ path: "/api/items?per_page=1" }]);
  const coldMs = performance.now() - site.bootStarted;
  if (first.answers[0].status !== 200 || Number(first.answers[0].total) !== 0) {
    flows.push({ name: "cold-start", ok: false, error: cut(`the new site answered HTTP ${first.answers[0].status} with ${first.answers[0].total} items: ${words(first.answers[0].start)}`) });
    for (const name of FLOWS.slice(1)) flows.push({ name, ok: false, error: "not run: the site did not start" });
    return;
  }
  flows.push({ name: "cold-start", ok: true, ms: given.native ? null : Math.round(coldMs * 10) / 10 });
  const info = await site.probe({ do: "info" });
  result.bridge = { checksum: info.library?.source?.sha256 ?? null, files: info.library?.php_files ?? null };
  // The same sum over the files that the site loads, made inside the site.
  if (given.native) {
    result.detail.native = `control site on the database server ${info.server_version}: no bridge, nothing timed`;
  } else {
    if (info.library?.sha256 !== result.bridge.checksum) throw new Error(`the site runs PHP files with the sum ${info.library?.sha256}, and the host recorded ${result.bridge.checksum}`);
    Object.assign(result.detail.bundle, { bridgePhpFiles: info.library.php_files, bridgePhpBytes: info.library.php_bytes });
  }
  Object.assign(result.detail, { omeka: info.omeka, php: info.php, sqlite: info.sqlite, driver: info.driver, modules: Object.fromEntries(info.modules.map((one) => [one.id, `${one.version}${Number(one.is_active) ? "" : " (not active)"}`])) });
  if (!info.modules.some((one) => one.id === "Mapping" && Number(one.is_active))) throw new Error("the Mapping module is not active after the cold start");
  // The site of the functional runs has it; without it the harness changed the site.
  if (!info.extensions.includes("intl")) throw new Error("PHP runs without its intl extension");
  const key = await site.probe({ do: "apikey", email: "admin@example.com" });
  const credentials = `key_identity=${key.identity}&key_credential=${key.credential}`;
  const api = (path, total) => ({ path: `/api/${path}${path.includes("?") ? "&" : "?"}${credentials}`, ...(total === undefined ? {} : { total }) });
  const literal = (value, language) => ({ type: "literal", property_id: "auto", "@value": value, ...(language ? { "@language": language } : {}) });
  await account("cold-start");
  if (given.browser === "webkit" && !inWorker.seen) throw new Error("the guard inside the PHP worker is not in place, so its requests could not be kept on this computer");

  // item-with-values: every item of the fixture through the REST API, until
  // each one came back with its id.
  const ids = new Map();
  await flow("item-with-values", async () => {
    const requests = data.items.map((item) => ({
      ...api("items"),
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({
        "dcterms:title": [literal(item.title)],
        "dcterms:description": [literal(item.description, "en")],
        "dcterms:creator": [literal(item.creator)],
        "dcterms:subject": item.subjects.map((subject) => literal(subject)),
        "dcterms:date": [literal(item.date)],
        "dcterms:identifier": [literal(item.identifier)],
        "o:is_public": true,
      }),
    }));
    const done = await batch(requests);
    expectStatuses(done.answers, requests);
    done.answers.forEach((answer, index) => ids.set(data.items[index].identifier, answer.ids));
    const [[items], [values]] = await Promise.all([site.rows("SELECT COUNT(*) FROM item"), site.rows("SELECT COUNT(*) FROM `value`")]);
    if (Number(items[0]) !== ITEMS || Number(values[0]) !== ITEMS * 7) throw new FlowFailed(`the tables hold ${items[0]} items and ${values[0]} values; ${ITEMS} and ${ITEMS * 7} expected`);
    return done.ms;
  });

  // exact-property-search: "is exactly" and "is not exactly" on values without
  // accents or capitals, until every answer was read with the right total.
  const property = (rows) => rows.map(([term, type, text], index) => `property[${index}][joiner]=and&property[${index}][property]=${term}&property[${index}][type]=${type}&property[${index}][text]=${encodeURIComponent(text)}`).join("&");
  await flow("exact-property-search", async () => {
    const count = (test) => data.items.filter(test).length;
    const requests = [
      ...CREATORS.map((creator) => api(`items?per_page=25&${property([["dcterms:creator", "eq", creator]])}`, count((item) => item.creator === creator))),
      ...["perf-001", "perf-020", "perf-040"].map((identifier) => api(`items?${property([["dcterms:identifier", "eq", identifier]])}`, 1)),
      ...CREATORS.slice(0, 2).map((creator) => api(`items?per_page=25&${property([["dcterms:creator", "neq", creator]])}`, count((item) => item.creator !== creator))),
      ...[[CREATORS[2], SUBJECTS[0]], [CREATORS[3], SUBJECTS[1]]].map(([creator, subject]) => api(`items?${property([["dcterms:creator", "eq", creator], ["dcterms:subject", "eq", subject]])}`, count((item) => item.creator === creator && item.subjects.includes(subject)))),
      { path: `/admin/item?${property([["dcterms:creator", "eq", CREATORS[4]]])}` },
    ];
    const done = await batch(requests);
    expectStatuses(done.answers, requests);
    expectTotals(done.answers, requests);
    return done.ms;
  });

  // full-text-search: one word, two words, sorted, a second page, the public
  // site and the admin list, until every answer was read with the right total.
  await flow("full-text-search", async () => {
    const holding = (...marks) => data.items.filter((item) => marks.some((mark) => item.marks.includes(mark))).length;
    const requests = [
      ...MARKS.map((mark) => api(`items?per_page=25&fulltext_search=${mark}`, holding(mark))),
      api(`items?per_page=25&fulltext_search=${MARKS[0]}+${MARKS[1]}`, holding(MARKS[0], MARKS[1])),
      api(`items?per_page=25&fulltext_search=${MARKS[2]}&sort_by=title&sort_order=asc`, holding(MARKS[2])),
      api(`items?per_page=5&page=2&fulltext_search=${MARKS[0]}+${MARKS[1]}+${MARKS[2]}`, holding(MARKS[0], MARKS[1], MARKS[2])),
      { path: `/s/${slug}/item?fulltext_search=${MARKS[3]}` },
      { path: `/s/${slug}/index/search?fulltext_search=${MARKS[4]}` },
      { path: `/admin/item?fulltext_search=${MARKS[5]}` },
    ];
    const done = await batch(requests);
    expectStatuses(done.answers, requests);
    expectTotals(done.answers, requests);
    return done.ms;
  });

  // Not timed: the markers that the radius search needs.
  const placed = await batch(
    data.markers.map((marker, index) => ({
      ...api("mapping_features"),
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ "o:item": { "o:id": ids.get(marker.item) }, "o:label": `Marker ${index + 1}`, "o-module-mapping:geography-type": "Point", "o-module-mapping:geography-coordinates": [marker.longitude, marker.latitude] }),
    })),
  );
  const markersMade = placed.answers.filter((answer) => answer.status === 200).length;
  await account("markers (not timed)");

  // mapping-radius-search: features and items within a distance of an address
  // (the geocoder's captured answer), until every answer was read with the
  // right total. It stops at the first request that the site refuses.
  await flow("mapping-radius-search", async () => {
    if (markersMade !== data.markers.length) throw new FlowFailed(`only ${markersMade} of ${data.markers.length} markers could be created`);
    const at = (place) => data.markers.filter((marker) => marker.place === place).length;
    const [tenerife, reykjavik] = ["Santa Cruz de Tenerife", "Reykjavik"];
    const requests = [
      api(`mapping_features?per_page=100&address=${encodeURIComponent(tenerife)}&radius=20&radius_unit=km`, at(tenerife)),
      api(`mapping_features?per_page=100&address=${encodeURIComponent(tenerife)}&radius=15&radius_unit=miles`, at(tenerife)),
      api(`mapping_features?per_page=100&address=${reykjavik}&radius=50&radius_unit=km`, at(reykjavik)),
      api(`items?per_page=100&mapping_address=${encodeURIComponent(tenerife)}&mapping_radius=20&mapping_radius_unit=km`, at(tenerife)),
      api(`items?per_page=100&mapping_address=${reykjavik}&mapping_radius=50&mapping_radius_unit=km`, at(reykjavik)),
    ];
    const done = await batch(requests, { stopOnError: true });
    expectStatuses(done.answers, requests);
    expectTotals(done.answers, requests);
    return done.ms;
  });

  // reload: the page again, with the site read from what the browser saved,
  // until it answers a request with every item.
  await site.store();
  await flow("reload", async () => {
    const started = performance.now();
    await site.reopen();
    const requests = [api("items?per_page=1", ITEMS)];
    const done = await batch(requests);
    const ms = performance.now() - started;
    expectStatuses(done.answers, requests);
    expectTotals(done.answers, requests);
    const [[markers]] = await Promise.all([site.rows("SELECT COUNT(*) FROM mapping_feature")]);
    if (Number(markers[0]) !== markersMade) throw new FlowFailed(`${markers[0]} markers after the reload, ${markersMade} before`);
    return ms;
  });

  // After the flow list: the database as saved, the memory, the network.
  await site.store();
  const stored = await site.probe({ do: "storage" });
  const beside = Object.entries(stored.beside ?? {});
  result.storage = {
    databaseBytes: stored.bytes ?? null,
    note: `size of the SQLite file that Omeka's connection uses, read by PHP after the last flow${beside.length ? `; beside it: ${beside.map(([suffix, bytes]) => `${suffix} ${bytes} bytes`).join(", ")}` : "; no file beside it"}`,
  };
  await account("after the flows (not timed)");
  result.statements = statements;
  const most = (list) => (list.some((value) => Number.isFinite(value) && value > 0) ? Math.max(...list.filter((value) => Number.isFinite(value))) : null);
  result.memory = chromium
    ? {
        jsHeapPeakBytes: most(heap),
        wasmMemoryBytes: most(wasm),
        note: "read after each flow, so a peak between two readings is not seen. jsHeapPeakBytes: largest performance.memory.usedJSHeapSize of the page's main thread (shell and site frames); the PHP worker has no performance.memory. wasmMemoryBytes: largest sum of the buffer lengths of the WebAssembly.Memory objects that the PHP worker read from its instances (each one is in detail.flows), null when none was seen.",
      }
    : { jsHeapPeakBytes: null, wasmMemoryBytes: null, note: "not available in this browser" };
  // In every browser: the largest memory_get_peak_usage(true) of a PHP request.
  result.detail.phpPeakBytes = phpPeak;
}

// ---- the server, the browser and the file -----------------------------------

// The browser's proxy for every address that is not 127.0.0.1: it refuses what
// reaches it and keeps the address, so nothing leaves this computer even where
// the guard cannot see a request.
function refusingProxy() {
  const stopped = {};
  const note = (address) => (stopped[address] = (stopped[address] ?? 0) + 1);
  const server = createServer((request, response) => {
    note(`${request.method} ${request.url.split("?")[0]}`);
    response.writeHead(403).end();
  });
  server.on("connect", (request, socket) => {
    note(`CONNECT ${request.url}`);
    socket.end("HTTP/1.1 403 Forbidden\r\n\r\n");
  });
  const close = () =>
    new Promise((done) => {
      server.closeAllConnections();
      server.close(done);
    });
  return new Promise((ready) => server.listen(0, "127.0.0.1", () => ready({ url: `http://127.0.0.1:${server.address().port}`, stopped, close })));
}

async function answers(url) {
  try {
    return (await fetch(url, { signal: AbortSignal.timeout(2000) })).ok;
  } catch {
    return false;
  }
}

let server = null;
let serverGone = false;
let browser = null;
let proxy = null;
let code = 1;
try {
  for (const name of ["arm", given.native ? "base" : "port", "browser", "out"]) if (!given[name]) throw new Error(`--${name} is required`);
  if (!["chromium", "firefox", "webkit"].includes(given.browser)) throw new Error("--browser is chromium, firefox or webkit");
  const arm = resolve(given.arm);
  const base = given.native ? given.base : `http://127.0.0.1:${Number(given.port)}`;
  if (given.native) useNative(given.native);
  else if (await answers(`${base}/playground.config.json`)) throw new Error(`something already answers on port ${given.port}`);
  result.detail.loadAverage1m = Math.round(loadavg()[0] * 100) / 100;
  if (!given.native) {
    // The files of the arm that a round needs, and their size.
    const needed = readFileSync(join(here, "perf-files.txt"), "utf8").split("\n").filter((line) => line && !line.startsWith("#"));
    const lacking = needed.filter((file) => !existsSync(join(arm, file)));
    if (lacking.length) throw new Error(`the arm lacks ${lacking.join(", ")}`);
    const size = (file) => statSync(join(arm, file)).size;
    result.detail.bundle = { files: needed.length, bytes: needed.reduce((sum, file) => sum + size(file), 0), omekaBundleBytes: size(needed.find((file) => file.endsWith(".tar.zst"))) };

    server = spawn(process.execPath, ["scripts/dev-server.mjs"], { cwd: arm, env: { ...process.env, PORT: String(Number(given.port)) }, stdio: "ignore" });
    server.on("exit", () => (serverGone = true));
    for (let tries = 0; !(await answers(`${base}/assets/manifests/latest.json`)); tries += 1) {
      if (serverGone || tries > 60) throw new Error("the arm's server did not start");
      await sleep(250);
    }
  }

  process.env.PW_EXPERIMENTAL_SERVICE_WORKER_NETWORK_EVENTS ??= "1";
  browser = await playwright(arm)[given.browser].launch(given.browser === "chromium" ? { args: ["--enable-precise-memory-info"] } : {});
  result.browserVersion = browser.version();
  proxy = await refusingProxy();
  await within(ROUND_LIMIT_MS, round(arm, base, browser, proxy), "the round");
  result.harness.ok = true;
  code = 0;
} catch (error) {
  result.harness.error = cut(`${error.timeout ? "harness timeout: " : ""}${error.message}`, 600);
} finally {
  if (browser) await browser.close().catch(() => {});
  if (proxy) {
    result.detail.network = { ...result.detail.network, refusedByProxy: proxy.stopped };
    await proxy.close();
  }
  // Only the server that this script started.
  if (server && !serverGone) {
    const gone = new Promise((done) => server.once("exit", done));
    server.kill();
    await gone;
  }
  result.harness.seconds = Math.round((performance.now() - startedAt) / 100) / 10;
  if (given.out) {
    mkdirSync(dirname(resolve(given.out)), { recursive: true });
    writeFileSync(resolve(given.out), `${JSON.stringify(result, null, 2)}\n`);
  }
  console.log(JSON.stringify({ harness: result.harness, flows: result.flows.map((one) => `${one.name}: ${one.ok ? `${one.ok && one.ms} ms` : `failed (${cut(one.error, 100)})`}`) }));
}
process.exit(code);
