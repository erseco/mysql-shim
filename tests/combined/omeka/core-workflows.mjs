// Core Omeka S workflows on one fresh browser site, with the SQL that Omeka
// sends and a read-back of the tables before and after the site is reopened.
//
//   node core-workflows.mjs --arm <arm> --base http://127.0.0.1:8285 --name b0 --out <directory>
//
// Property search (exact, partial and their negations, with accents and
// letter case), several languages, full-text search (order, pages, ties),
// what each kind of user may see, API create/read/update/delete, file upload
// and reopening. Synthetic data only. Writes core-workflows.json.
//
// `expectation` is what Omeka's own collation (utf8mb4_unicode_ci) and InnoDB's
// default full-text settings are documented to give. It is computed here; run
// with --native (native/setup.sh) the script asks a real server instead, and
// MySQL 8.4.13 answered every one of them (results/native-mysql).
import { isDeepStrictEqual } from "node:util";
import { join } from "node:path";
import { failure, launch, libraryProof, observer, openSite, options, prepareInputs, sha256, writeJson } from "./harness.mjs";

const given = options();
prepareInputs(given.arm);
const browser = await launch(given.arm, given.browser);
const site = await openSite(browser, {
  arm: given.arm,
  base: given.base,
  blueprint: {
    modules: [observer(given.base)],
    sites: [{ title: "Core Site", slug: "core", setAsDefault: true }],
    "x-playground": { landingPage: "/admin" },
  },
});
const started = Date.now();
const library = await libraryProof(site);
const checks = [];
const record = (check) => {
  checks.push(check);
  const verdict = check.ok === true ? "ok" : check.ok === false ? "FAIL" : check.matches_expectation === false ? "differs" : "recorded";
  console.log(`${verdict.padEnd(8)} ${check.id}`);
};

// ---- requests ---------------------------------------------------------------

const admin = await site.probe({ do: "apikey", email: "admin@example.com" });
const credentials = (key) => (key ? `key_identity=${key.identity}&key_credential=${key.credential}` : "");
const withoutKey = (text) => text.replace(/[?&]key_identity=[^&\s]*&key_credential=[^&\s]*/u, "");
async function api(method, path, { key = admin, json, multipart } = {}) {
  const joiner = path.includes("?") ? "&" : "?";
  const response = await site.request(`/api/${path}${key ? joiner + credentials(key) : ""}`, { method, json, multipart });
  let body = null;
  try {
    body = JSON.parse(response.text);
  } catch {
    body = null;
  }
  return { status: response.status, total: response.total === null ? null : Number(response.total), body, text: body ? undefined : response.text.slice(0, 300) };
}
const query = (parameters) => new URLSearchParams(parameters).toString();
const literal = (value, language) => ({ type: "literal", property_id: "auto", "@value": value, ...(language ? { "@language": language } : {}) });

const sites = await api("GET", "sites");
const siteId = sites.body[0]["o:id"];
const items = []; // everything created, in id order: { id, title, creator, text, public, owner }
async function createItem({ title, language, creator, description, isPublic = true, key = admin, owner = "admin" }) {
  const body = { "o:is_public": isPublic, "o:site": [{ "o:id": siteId }], "dcterms:title": [literal(title, language)] };
  if (creator) body["dcterms:creator"] = [literal(creator, language)];
  if (description) body["dcterms:description"] = [literal(description, language)];
  const response = await api("POST", "items", { key, json: body });
  if (response.status !== 200) throw new Error(`could not create "${title}": HTTP ${response.status} ${response.text ?? JSON.stringify(response.body)}`);
  const item = { id: response.body["o:id"], title, creator: creator ?? null, text: [title, creator, description].filter(Boolean).join("\n"), public: isPublic, owner };
  items.push(item);
  return item;
}

// Only the statements that list or count the items, without the API key.
const LISTING = /FROM item i\d+_ INNER JOIN resource|SELECT COUNT\(\*\) AS dctrn_count/u;
const statements = (drained, pattern = LISTING) =>
  drained.trace.filter((row) => pattern.test(row.sql)).map(({ sql, params, types }) => ({ sql, params, types }));
const problems = (drained) => ({
  failed_sql: drained.failed.map(({ sql, params, types }) => ({ sql, params, types })),
  exceptions: drained.exceptions.map(({ where, chain }) => ({ where, chain })),
  php_errors: drained.php.map(({ level, message, at }) => ({ level, message, at })),
});

// ---- what MySQL is documented to give ---------------------------------------

// utf8mb4_unicode_ci: letter case and accents do not count, and ß is ss.
const fold = (text) => text.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase();
const equal = (a, b) => fold(a).replaceAll("ß", "ss") === fold(b).replaceAll("ß", "ss");
const STOPWORDS = "a about an are as at be by com de en for from how i in is it la of on or that the this to was what when where who will with und www".split(" ");
const words = (text) => fold(text).split(/[^\p{L}\p{N}_]+/u).filter((word) => [...word].length >= 3 && !STOPWORDS.includes(word));
const titlesOf = (list) => list.map((item) => item.title);

// ---- data ---------------------------------------------------------------------

const people = [
  ["José Martí", "José", "es"],
  ["Jose Marti", "Jose"],
  ["JOSÉ upper", "JOSÉ", "es"],
  ["jose lower", "jose"],
  ["Josefina Plá", "Josefina", "es"],
  ["María José", "María José", "es"],
  ["Straße", "Straße", "de"],
  ["Strasse", "Strasse", "de"],
  ["Ñandú", "Ñandú", "es"],
  ["Nandu", "Nandu"],
  ["Ελληνική γλώσσα", "Ελληνικά", "el"],
  ["العربية 🌋", "عربي", "ar"],
  ["日本語のタイトル", "日本語", "ja"],
];
for (const [title, creator, language] of people) await createItem({ title, creator, language });

const documents = [
  ["Lighthouse survey", "Notes on the keeper and the tide tables."],
  ["Lighthouse lighthouse lighthouse", "The lighthouse keeper kept a lighthouse ledger."],
  ["Harbor ledger", "A lighthouse stands by the harbor; the lighthouse lamp."],
  ["Zanzibar lighthouse survey", "Rare zanzibar record."],
  ["Tide keeper", "The keeper tide phrase is reversed here: tide keeper."],
  ...["alpha", "beta", "gamma", "delta", "epsilon", "zeta", "eta", "theta", "iota", "kappa", "lambda", "omicron"].map((letter) => [
    `Archive box ${letter}`,
    "Common archive shelf.",
  ]),
  ["Canción del mar", "Una canción sobre el mar y el faro."],
  ["cancion popular", "Letra de cancion sin tilde."],
];
for (const [title, description] of documents) await createItem({ title, description });

const authorUser = await api("POST", "users", { json: { "o:email": "author@example.com", "o:name": "Author Example", "o:role": "author", "o:is_active": true } });
const author = authorUser.status === 200 ? await site.probe({ do: "apikey", email: "author@example.com" }) : null;
await createItem({ title: "Vault public record", creator: "Vaultkeeper", description: "vault" });
await createItem({ title: "Vault private record", creator: "Vaultkeeper", description: "vault", isPublic: false });
if (author) {
  await createItem({ title: "Vault author private", creator: "Vaultkeeper", description: "vault", isPublic: false, key: author, owner: "author" });
  await createItem({ title: "Vault author public", creator: "Vaultkeeper", description: "vault", key: author, owner: "author" });
}
record({
  id: "data/created",
  group: "data",
  description: "Items created through POST /api/items, one user with the author role through POST /api/users",
  observed: { items: items.length, author_user_status: authorUser.status },
  ok: items.length === people.length + documents.length + 4 && authorUser.status === 200,
});

const visibleTo = (who) => (item) => who === "admin" || item.public || (who === "author" && item.owner === "author");
const keys = { admin, author, anonymous: null };

// ---- searches, run before and after the reload -------------------------------

const CREATOR = "dcterms:creator";
const byProperty = (type, text, property = CREATOR) =>
  query({ "property[0][property]": property, "property[0][type]": type, ...(text === undefined ? {} : { "property[0][text]": text }), sort_by: "id", sort_order: "asc", per_page: "100" });
const like = (kind, needle) => (item) => {
  const value = fold(item.creator ?? "");
  const wanted = fold(needle);
  if (!item.creator) return false;
  return kind === "in" ? value.includes(wanted) : kind === "sw" ? value.startsWith(wanted) : value.endsWith(wanted);
};
const searches = [];
const search = (id, description, request, { who = "admin", expect, ordered = true, note } = {}) =>
  searches.push({ id, description, request, who, expect, ordered, note });

for (const value of ["José", "Jose", "JOSÉ", "jose", "josé", "Straße", "strasse", "Ñandú", "nandu", "María José", "Ελληνικά", "日本語"]) {
  search(`property/eq/${value}`, `creator "is exactly" ${value}`, byProperty("eq", value), {
    expect: () => titlesOf(items.filter((item) => item.creator && equal(item.creator, value))),
  });
}
for (const value of ["José", "Jose", "Straße"]) {
  search(`property/neq/${value}`, `creator "is not exactly" ${value}`, byProperty("neq", value), {
    expect: () => titlesOf(items.filter((item) => !(item.creator && equal(item.creator, value)))),
  });
}
for (const [type, value, label] of [
  ["in", "jos", "contains"], ["in", "JOSÉ", "contains"], ["in", "sé", "contains"], ["in", "ñand", "contains"],
  ["sw", "Jos", "starts with"], ["sw", "josé", "starts with"], ["ew", "sé", "ends with"], ["ew", "SE", "ends with"],
]) {
  search(`property/${type}/${value}`, `creator "${label}" ${value}`, byProperty(type, value), { expect: () => titlesOf(items.filter(like(type, value))) });
}
for (const [type, value, label] of [["nin", "jos", "does not contain"], ["nsw", "Jos", "does not start with"], ["new", "sé", "does not end with"]]) {
  search(`property/${type}/${value}`, `creator "${label}" ${value}`, byProperty(type, value), {
    expect: () => titlesOf(items.filter((item) => !like(type.slice(1), value)(item))),
  });
}
search("property/ex", 'creator "has any value"', byProperty("ex"), { expect: () => titlesOf(items.filter((item) => item.creator)) });
search("property/nex", 'creator "has no values"', byProperty("nex"), { expect: () => titlesOf(items.filter((item) => !item.creator)) });
search("property/eq/any-property/José", '"is exactly" José in any property', byProperty("eq", "José", ""), {
  expect: () => titlesOf(items.filter((item) => item.text.split("\n").some((value) => equal(value, "José")))),
});
search("property/eq-or/José|Straße", '"is exactly" José OR "is exactly" Straße (two rows joined by OR)',
  query({
    "property[0][property]": CREATOR, "property[0][type]": "eq", "property[0][text]": "José",
    "property[1][joiner]": "or", "property[1][property]": CREATOR, "property[1][type]": "eq", "property[1][text]": "Straße",
    sort_by: "id", sort_order: "asc", per_page: "100",
  }),
  { expect: () => titlesOf(items.filter((item) => item.creator && (equal(item.creator, "José") || equal(item.creator, "Straße")))) },
);
search("sort/title-asc", "all items sorted by title, ascending", query({ sort_by: "title", sort_order: "asc", per_page: "100" }), {
  note: "Order of utf8mb4_unicode_ci; no expectation is computed here.",
});

const matchAny = (text) => (item) => words(text).some((word) => words(item.text).includes(word));
const fulltext = (text, extra = {}) => query({ fulltext_search: text, per_page: "100", ...extra });
for (const text of ["lighthouse", "LIGHTHOUSE", "zanzibar", "zanzibar lighthouse", "cancion", "canción", "mar", "una", "keeper", "xylophonist"]) {
  search(`fulltext/${text}`, `full-text "${text}", default order (relevance)`, fulltext(text), { expect: () => titlesOf(items.filter(matchAny(text))), ordered: false });
}
for (const text of ["the", "de", "el", "by"]) {
  search(`fulltext/ignored-word/${text}`, `full-text "${text}": a stopword or a word shorter than three letters`, fulltext(text), { expect: () => [], ordered: false });
}
for (const text of ['"keeper tide"', "+lighthouse -survey", "+zanzibar +lighthouse", "light*", "+(lighthouse harbor) -zanzibar", "lighthouse -(survey ledger)", "+harbor +(lamp ledger)", ">lighthouse <survey", "~lighthouse zanzibar"]) {
  search(`fulltext/operators/${text}`, `full-text ${text}: Omeka sends it without a search modifier`, fulltext(text), {
    ordered: false,
    note: "Natural-language mode: of the operators only double quotes count for MySQL. No expectation is computed here.",
  });
}
search("fulltext/lighthouse/sort-title", 'full-text "lighthouse" sorted by title', fulltext("lighthouse", { sort_by: "title", sort_order: "asc" }), {
  expect: () => titlesOf(items.filter(matchAny("lighthouse"))).sort((a, b) => fold(a).localeCompare(fold(b))),
});
search("fulltext/lighthouse/sort-id-desc", 'full-text "lighthouse" sorted by id, descending', fulltext("lighthouse", { sort_by: "id", sort_order: "desc" }), {
  expect: () => titlesOf(items.filter(matchAny("lighthouse"))).reverse(),
});
for (const page of [1, 2, 3]) {
  search(`fulltext/archive/page-${page}`, `full-text "archive" (twelve items with the same words), five per page, page ${page}`, query({ fulltext_search: "archive", per_page: "5", page: String(page) }), {
    note: "Ties: the order is not defined by MySQL. The three pages together must give the twelve items once each.",
  });
}
search("fulltext+property", 'full-text "lighthouse" and title "contains" survey', query({ fulltext_search: "lighthouse", "property[0][property]": "dcterms:title", "property[0][type]": "in", "property[0][text]": "survey", sort_by: "id", sort_order: "asc" }), {
  expect: () => titlesOf(items.filter((item) => matchAny("lighthouse")(item) && fold(item.title).includes("survey"))),
});
for (const who of ["anonymous", "author", "admin"]) {
  const mine = () => items.filter(visibleTo(who));
  search(`visibility/${who}/all`, `${who}: every item`, query({ sort_by: "id", sort_order: "asc", per_page: "100" }), { who, expect: () => titlesOf(mine()), strict: true });
  search(`visibility/${who}/fulltext`, `${who}: full-text "vault"`, query({ fulltext_search: "vault", sort_by: "id", sort_order: "asc" }), { who, expect: () => titlesOf(mine().filter(matchAny("vault"))) });
  search(`visibility/${who}/property`, `${who}: creator "is exactly" Vaultkeeper`, byProperty("eq", "Vaultkeeper"), { who, expect: () => titlesOf(mine().filter((item) => item.creator === "Vaultkeeper")) });
}

async function runSearches(withSql) {
  const results = {};
  for (const one of searches) {
    if (one.who === "author" && !author) continue;
    if (withSql) await site.drain(true);
    const response = await api("GET", `items?${one.request}`, { key: keys[one.who] });
    const drained = withSql ? await site.drain() : null;
    const observed = {
      status: response.status,
      total: response.total,
      titles: Array.isArray(response.body) ? response.body.map((item) => item["o:title"]) : null,
      error: Array.isArray(response.body) ? null : (response.body?.errors ?? response.text ?? null),
    };
    results[one.id] = observed;
    if (!withSql) continue;
    const expectation = one.expect ? one.expect() : null;
    const same = (a, b) => isDeepStrictEqual(one.ordered ? a : [...a].sort(), one.ordered ? b : [...b].sort());
    record({
      id: one.id,
      group: one.id.split("/")[0],
      description: one.description,
      who: one.who,
      request: `GET /api/items?${decodeURIComponent(one.request)}`,
      observed,
      expectation,
      expectation_is_ordered: expectation ? one.ordered : null,
      matches_expectation: expectation && observed.titles ? same(observed.titles, expectation) : expectation ? false : null,
      note: one.note ?? null,
      sql: statements(drained),
      ...problems(drained),
    });
  }
  return results;
}
const before = await runSearches(true);

// Who may see what is a rule of Omeka, whatever the database: these must hold.
for (const check of checks.filter((c) => c.group === "visibility")) check.ok = check.matches_expectation;
const pages = [1, 2, 3].map((page) => before[`fulltext/archive/page-${page}`]?.titles ?? []);
record({
  id: "fulltext/archive/pages-together",
  group: "fulltext",
  description: "The three pages of twelve tied items give each item once",
  observed: { sizes: pages.map((page) => page.length), distinct: new Set(pages.flat()).size },
  ok: isDeepStrictEqual(pages.map((page) => page.length), [5, 5, 2]) && new Set(pages.flat()).size === 12,
});

// The same searches through the pages that people use.
const namesIn = (html) =>
  [...html.matchAll(/class="resource-name">([\s\S]*?)<\/span>|class="resource-link"[^>]*>\s*(?:<img[^>]*>)?\s*<span[^>]*>([\s\S]*?)<\/span>/gu)].map((m) =>
    (m[1] ?? m[2]).replace(/&#x([0-9a-f]+);/giu, (_, hex) => String.fromCodePoint(parseInt(hex, 16))).replace(/&amp;/gu, "&").replace(/&quot;/gu, '"').trim(),
  );
for (const [id, path] of [
  ["ui/admin/fulltext-lighthouse", "/admin/item?fulltext_search=lighthouse"],
  ["ui/admin/eq-José", `/admin/item?${byProperty("eq", "José")}`],
  ["ui/admin/neq-José", `/admin/item?${byProperty("neq", "José")}`],
  ["ui/site/fulltext-lighthouse", "/s/core/item?fulltext_search=lighthouse"],
  ["ui/site/search-lighthouse", "/s/core/index/search?fulltext_search=lighthouse"],
]) {
  await site.drain(true);
  const response = await site.request(path);
  const drained = await site.drain();
  record({
    id,
    group: "ui",
    description: `The page ${decodeURIComponent(path)} as the signed-in administrator`,
    observed: { status: response.status, problem: failure(response), titles: namesIn(response.text) },
    ok: failure(response) === null,
    sql: statements(drained, /MATCH\s*\(|FROM item i\d+_ INNER JOIN resource|dctrn_count/u),
    ...problems(drained),
  });
}

// A private item asked for by its address.
const privateItem = items.find((item) => !item.public && item.owner === "admin");
for (const who of ["anonymous", "author", "admin"]) {
  if (who === "author" && !author) continue;
  const response = await api("GET", `items/${privateItem.id}`, { key: keys[who] });
  record({
    id: `visibility/${who}/private-item-by-id`,
    group: "visibility",
    description: `${who}: GET /api/items/<id of the administrator's private item>`,
    observed: { status: response.status },
    ok: who === "admin" ? response.status === 200 : [403, 404].includes(response.status),
  });
}

// ---- API create, read, update, delete with a read-back -----------------------

const readBack = async (id) => {
  const [resource, values, text, item] = await site.sql([
    { sql: "SELECT title, is_public, resource_type FROM resource WHERE id = ?", params: [id] },
    { sql: "SELECT property_id, type, lang, value FROM value WHERE resource_id = ? ORDER BY id", params: [id] },
    { sql: "SELECT title, text FROM fulltext_search WHERE id = ? AND resource = 'items'", params: [id] },
    { sql: "SELECT COUNT(*) FROM item WHERE id = ?", params: [id] },
  ]);
  return { resource: resource.rows, values: values.rows, fulltext: text.rows, item_rows: item.rows?.[0]?.[0] };
};
{
  const created = await api("POST", "items", { json: { "dcterms:title": [literal("CRUD original", "en")], "dcterms:description": [literal("Árbol de prueba")] } });
  const id = created.body?.["o:id"];
  const afterCreate = await readBack(id);
  record({
    id: "crud/create",
    group: "crud",
    description: "POST /api/items, then the rows of resource, value and fulltext_search",
    observed: { status: created.status, ...afterCreate },
    ok: created.status === 200 && isDeepStrictEqual(afterCreate.resource, [["CRUD original", 1, "Omeka\\Entity\\Item"]]) && afterCreate.values.length === 2 &&
      isDeepStrictEqual(afterCreate.fulltext, [["CRUD original", "CRUD original\nÁrbol de prueba"]]),
  });
  const read = await api("GET", `items/${id}`);
  record({
    id: "crud/read",
    group: "crud",
    description: "GET /api/items/<id>",
    observed: { status: read.status, title: read.body?.["o:title"], description: read.body?.["dcterms:description"]?.[0]?.["@value"], language: read.body?.["dcterms:title"]?.[0]?.["@language"] },
    ok: read.status === 200 && read.body["o:title"] === "CRUD original" && read.body["dcterms:description"][0]["@value"] === "Árbol de prueba" && read.body["dcterms:title"][0]["@language"] === "en",
  });
  const patched = await api("PATCH", `items/${id}`, { json: { "dcterms:title": [literal("CRUD updated", "en")], "dcterms:description": [literal("Árbol de prueba")], "dcterms:subject": [literal("añadido")] } });
  const afterPatch = await readBack(id);
  record({
    id: "crud/update-patch",
    group: "crud",
    description: "PATCH /api/items/<id> with a new title and one more value",
    observed: { status: patched.status, ...afterPatch },
    ok: patched.status === 200 && afterPatch.resource?.[0]?.[0] === "CRUD updated" && afterPatch.values.length === 3 && afterPatch.fulltext?.[0]?.[0] === "CRUD updated" && /añadido/u.test(afterPatch.fulltext?.[0]?.[1] ?? ""),
  });
  const put = await api("PUT", `items/${id}`, { json: { "dcterms:title": [literal("CRUD replaced")] } });
  const afterPut = await readBack(id);
  record({
    id: "crud/update-put",
    group: "crud",
    description: "PUT /api/items/<id> with only a title: the other values go",
    observed: { status: put.status, ...afterPut },
    ok: put.status === 200 && isDeepStrictEqual(afterPut.resource?.[0]?.[0], "CRUD replaced") && afterPut.values.length === 1 && isDeepStrictEqual(afterPut.fulltext, [["CRUD replaced", "CRUD replaced"]]),
  });
  const found = await api("GET", `items?${query({ fulltext_search: "replaced" })}`);
  const removed = await api("DELETE", `items/${id}`);
  const afterDelete = await readBack(id);
  const gone = await api("GET", `items/${id}`);
  record({
    id: "crud/delete",
    group: "crud",
    description: "DELETE /api/items/<id>: no row is left in resource, item, value or fulltext_search",
    observed: { found_before: found.body?.map?.((item) => item["o:title"]), status: removed.status, ...afterDelete, get_after: gone.status },
    ok: removed.status === 200 && afterDelete.resource.length === 0 && afterDelete.values.length === 0 && afterDelete.fulltext.length === 0 && afterDelete.item_rows === 0 && gone.status === 404 &&
      isDeepStrictEqual(found.body?.map?.((item) => item["o:title"]), ["CRUD replaced"]),
  });
}

// ---- file upload -------------------------------------------------------------

{
  // An 8×8 red PNG and a text file, made here.
  const png = Buffer.from(
    "iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEklEQVR4nGP4z8CAFWEXHbQSACj/P8Fu7N9hAAAAAElFTkSuQmCC",
    "base64",
  );
  const note = "Fichero de prueba: canción, Ελληνικά.\n";
  const target = items[0];
  const uploaded = [];
  for (const [filename, type, bytes] of [["pixel.png", "image/png", png], ["nota.txt", "text/plain", Buffer.from(note)]]) {
    const response = await api("POST", "media", {
      multipart: [
        ["data", JSON.stringify({ "o:ingester": "upload", file_index: 0, "o:item": { "o:id": target.id }, "dcterms:title": [literal(`Upload ${filename}`)] })],
        ["file[0]", { base64: bytes.toString("base64"), filename, type }],
      ],
    });
    const id = response.body?.["o:id"];
    const row = id ? (await site.rows("SELECT storage_id, extension, sha256, size, media_type, has_original, has_thumbnails, item_id, source FROM media WHERE id = ?", [id]))[0] : null;
    const file = row ? await site.request(`/files/original/${row[0]}.${row[1]}`, { digest: true }) : null;
    const thumbnail = row?.[6] ? await site.request(`/files/large/${row[0]}.jpg`, { digest: true }) : null;
    uploaded.push({ filename, status: response.status, error: response.body?.errors ?? response.text ?? null, row, served: file && { status: file.status, bytes: file.bytes, sha256: file.sha256 }, thumbnail: thumbnail && { status: thumbnail.status, bytes: thumbnail.bytes }, expected_sha256: sha256(bytes), expected_size: bytes.length });
  }
  record({
    id: "media/upload",
    group: "media",
    description: "POST /api/media with a PNG and a text file: the media rows, and the stored files read back by their address",
    observed: uploaded,
    ok: uploaded.every((u) => u.status === 200 && u.row && u.row[2] === u.expected_sha256 && u.row[3] === u.expected_size && u.row[7] === target.id && u.served?.status === 200 && u.served.sha256 === u.expected_sha256),
  });
}

// ---- reopening -----------------------------------------------------------------

const snapshot = async () =>
  (await site.sql([
    "SELECT id, resource_type, title, is_public, owner_id FROM resource ORDER BY id",
    "SELECT id, resource_id, property_id, type, lang, value FROM value ORDER BY id",
    "SELECT id, resource, owner_id, is_public, title, text FROM fulltext_search ORDER BY resource, id",
    "SELECT id, item_id, storage_id, extension, sha256, size, media_type, has_thumbnails FROM media ORDER BY id",
    "SELECT id, email, role, is_active FROM user ORDER BY id",
    "SELECT item_id, site_id FROM item_site ORDER BY item_id, site_id",
    "SELECT id, is_active, version FROM module ORDER BY id",
  ])).map((answer) => answer.rows ?? answer);
const tablesBefore = await snapshot();
const reloadStarted = Date.now();
await site.reload();
const reloadMs = Date.now() - reloadStarted;
const log = await site.shellLog();
const tablesAfter = await snapshot();
const after = await runSearches(false);
const changed = Object.keys(before).filter((id) => !isDeepStrictEqual(before[id], after[id]));
record({
  id: "reopen/tables",
  group: "reopen",
  description: "resource, value, fulltext_search, media, user, item_site and module read before the reload and after it",
  observed: { rows: tablesAfter.map((rows) => rows.length), reload_ms: reloadMs, installed_again: /Created site|Running Omeka installer/u.test(log.split("Persistence journal flushed").at(-1) ?? "") },
  ok: isDeepStrictEqual(tablesBefore, tablesAfter),
});
record({
  id: "reopen/searches",
  group: "reopen",
  description: `The ${Object.keys(before).length} searches give the same items in the same order after the reload`,
  observed: { searches: Object.keys(before).length, changed: changed.map((id) => ({ id, before: before[id], after: after[id] })) },
  ok: changed.length === 0,
});
const files = await site.rows("SELECT storage_id, extension, sha256 FROM media ORDER BY id");
const reread = [];
for (const [storage, extension, digest] of files) {
  const file = await site.request(`/files/original/${storage}.${extension}`, { digest: true });
  reread.push({ status: file.status, same: file.sha256 === digest });
}
record({ id: "reopen/files", group: "reopen", description: "The uploaded files are served with the same bytes after the reload", observed: reread, ok: reread.length === 2 && reread.every((f) => f.status === 200 && f.same) });

const libraryAfter = await libraryProof(site);
const summary = {
  checks: checks.length,
  failed: checks.filter((c) => c.ok === false).map((c) => c.id),
  differ_from_expectation: checks.filter((c) => c.matches_expectation === false && c.ok !== false).map((c) => c.id),
  with_failed_sql: checks.filter((c) => c.failed_sql?.length || c.exceptions?.length).map((c) => c.id),
};
writeJson(join(given.out, "core-workflows.json"), {
  arm: given.name,
  browser: `${given.browser} ${browser.version()}`,
  elapsed_ms: Date.now() - started,
  library: { ...library, extensions: undefined },
  library_after_reload: { driver: libraryAfter.driver, installed_sha256: libraryAfter.installed_sha256, statements_executed: libraryAfter.statements_executed },
  network: { blocked: site.network.blocked(), served_locally: site.network.captured() },
  console_errors: site.consoleErrors,
  expectation_note:
    "`expectation` is computed from the documented behaviour of utf8mb4_unicode_ci and of InnoDB full-text search with default settings. The same script run on a native site (--native) showed that MySQL 8.4.13 answers every one of them: results/native-mysql.",
  summary,
  checks: checks.map((check) => ({ ...check, request: check.request ? withoutKey(check.request) : undefined })),
});
console.log(JSON.stringify(summary, null, 2));
await browser.close();
