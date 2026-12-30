// Build a dated inventory of FacturaScripts plugins from the official catalog.
//
//   node inventory.mjs <catalog dir> <artifact dir> <output json> [core] [top] [targeted,names]
//
// The catalog directory keeps the raw answers of facturascripts.com (private: it has
// descriptions written by third parties). An existing snapshot is reused, so that the
// inventory can be rebuilt from the same answers; delete the directory to take a new one.
// The artifact directory receives one ZIP for each eligible plugin. Nothing in a ZIP runs
// here: `unzip` lists it and prints its facturascripts.ini.
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { setTimeout as pause } from "node:timers/promises";

const [, , catalogDir, artifactDir, output, coreArg = "2026.85", topArg = "25", targetedArg = ""] = process.argv;
if (!output) throw new Error("usage: inventory.mjs <catalog dir> <artifact dir> <output json> [core] [top] [targeted]");
const CORE = Number(coreArg);
const TOP = Number(topArg);
const TARGETED = targetedArg.split(",").filter(Boolean);
// The PHP versions that the Playground offers, and the one it starts with.
const PHP_DEFAULT = "8.3";
const PHP_MAX = "8.5";
const SITE = "https://facturascripts.com";
const SOURCES = {
  list: `${SITE}/PluginInfoList`, // Core/Internal/Forja.php PLUGIN_LIST_URL
  builds: `${SITE}/DownloadBuild`, // Core/Internal/Forja.php BUILDS_URL
  ranking: `${SITE}/plugins?sort=downloads-des&offset=<n>`, // the catalog page, 24 cards each
  page: `${SITE}/plugins/<slug>`,
  artifact: `${SITE}/DownloadBuild/<project>/<version>`,
};
mkdirSync(catalogDir, { recursive: true });
mkdirSync(artifactDir, { recursive: true });

async function cached(name, url, binary = false) {
  const path = join(catalogDir, name);
  if (!existsSync(path)) {
    await pause(300);
    const response = await fetch(url, { redirect: "follow" });
    if (!response.ok) return { status: response.status };
    writeFileSync(path, Buffer.from(await response.arrayBuffer()));
    writeFileSync(`${path}.at`, new Date().toISOString());
  }
  return { status: 200, path, body: binary ? null : readFileSync(path, "utf8") };
}
const stamp = (name) => existsSync(join(catalogDir, `${name}.at`))
  ? readFileSync(join(catalogDir, `${name}.at`), "utf8") : statSync(join(catalogDir, name)).mtime.toISOString();
const sha = (algorithm, path) => createHash(algorithm).update(readFileSync(path)).digest("hex");
const compare = (a, b) => a.localeCompare(b, "en", { numeric: true });

const list = JSON.parse((await cached("PluginInfoList.json", SOURCES.list)).body);
const projects = JSON.parse((await cached("DownloadBuild.json", SOURCES.builds)).body);
const listed = new Map(list.map((plugin) => [plugin.name, plugin]));
const project = new Map(projects.map((entry) => [entry.name, entry]));

// The order of the catalog page "Ord. por descargas Desc.". It shows no figures.
const ranking = [];
for (let offset = 0; ; offset += 24) {
  const { body } = await cached(`plugins-downloads-des-${offset}.html`, SOURCES.ranking.replace("<n>", offset));
  if (!/<option value="downloads-des" selected>/u.test(body)) throw new Error("The catalog ignored the order by downloads");
  const cards = body.split('<div class="card shadow-sm h-100 d-flex flex-column">').slice(1)
    .map((card) => /<a href="\/plugins\/([^"]+)">\s*<img[^>]*alt="([^"]*)"/u.exec(card)).filter(Boolean);
  if (cards.length === 0) break;
  for (const [, slug, name] of cards) ranking.push({ rank: ranking.length + 1, name, slug });
}

function build(name) {
  // The newest stable build that declares this core.
  const fits = (entry) => (entry.mincore ?? 0) <= CORE && (entry.maxcore ?? Infinity) >= CORE;
  const stable = (project.get(name)?.builds ?? []).filter((entry) => entry.stable);
  return { stable: stable.length, chosen: stable.filter(fits).sort((a, b) => b.version - a.version)[0] };
}

const records = new Map();
async function examine(name, group, rank = null) {
  if (records.has(name)) {
    const known = records.get(name);
    if (!known.groups.includes(group)) known.groups.push(group);
    return known;
  }
  const entry = listed.get(name);
  const forge = project.get(name);
  const record = {
    rank, name, id: forge?.project ?? entry?.idplugin ?? null, groups: [group],
    metric_value: null, listed: Boolean(entry),
    catalog_version: entry?.version ?? null, min_core: entry?.mincore ?? forge?.mincore ?? null,
    max_core: entry?.maxcore ?? forge?.maxcore ?? null, min_php: forge?.min_php ?? null,
    price: entry?.price ?? forge?.price ?? null, months: entry?.months ?? forge?.months ?? null,
    health: entry?.health ?? null, obsolete: forge?.obsolete ?? null, replacement: forge?.replacement || null,
    license: null, source_url: entry?.url ?? null, artifact_url: null, artifact_version: null, artifact_file: null,
    sha256: null, md5: null, md5_catalog: null, size: null, download: "not attempted",
    ini: null, require: [], require_php: [], tables: [], models: 0, controllers: 0,
    eligible: false, exclusion: null, needs_php: null,
  };
  records.set(name, record);
  const exclude = (reason) => { record.exclusion = reason; return record; };

  if (!forge) return exclude("not in the builds list");
  record.free = Number(record.price) === 0;
  if (!record.free) return exclude(`paid (${record.price} EUR, ${record.months} months)`);
  if (record.obsolete) return exclude(`obsolete${record.replacement ? `, replaced by ${record.replacement}` : ""}`);
  const { stable, chosen } = build(name);
  if (!chosen) return exclude(stable ? `no stable build for core ${CORE} (catalog range ${record.min_core}-${record.max_core})` : "no stable build");
  record.artifact_version = chosen.version;
  record.md5_catalog = chosen.md5sum;
  record.min_php = chosen.min_php ?? record.min_php;
  if (compare(String(record.min_php ?? "0"), PHP_MAX) > 0) return exclude(`needs PHP ${record.min_php}`);
  if (compare(String(record.min_php ?? "0"), PHP_DEFAULT) > 0) record.needs_php = String(record.min_php);

  if (entry) {
    const page = await cached(`page-${name}.html`, entry.url);
    record.license = /Licencia:\s*<a[^>]*>\s*([^<]+?)\s*<\/a>/u.exec(page.body ?? "")?.[1] ?? null;
    if (page.status !== 200) record.source_status = page.status;
  }
  record.artifact_url = SOURCES.artifact.replace("<project>", forge.project).replace("<version>", chosen.version);
  record.artifact_file = `${name}-${chosen.version}.zip`;
  const path = join(artifactDir, record.artifact_file);
  if (!existsSync(path)) {
    await pause(300);
    const response = await fetch(record.artifact_url, { redirect: "follow" });
    if (!response.ok) {
      record.download = `unavailable (HTTP ${response.status})`;
      return exclude("download unavailable");
    }
    writeFileSync(path, Buffer.from(await response.arrayBuffer()));
    writeFileSync(`${path}.at`, new Date().toISOString());
  }
  record.downloaded_at = existsSync(`${path}.at`) ? readFileSync(`${path}.at`, "utf8") : null;
  record.size = statSync(path).size;
  record.sha256 = sha("sha256", path);
  record.md5 = sha("md5", path);
  if (readFileSync(path).subarray(0, 4).toString("latin1") !== "PK\u0003\u0004") {
    record.download = "not a ZIP";
    return exclude("download unavailable");
  }
  record.download = record.md5 === record.md5_catalog ? "ok" : "ok, md5 differs from the catalog";

  const names = execFileSync("unzip", ["-Z1", path], { encoding: "utf8", maxBuffer: 64 << 20 }).split("\n");
  const root = names[0]?.split("/")[0];
  const inside = (folder, extension) => names.filter((file) => file.startsWith(`${root}/${folder}/`) && file.endsWith(extension));
  record.tables = inside("Table", ".xml").map((file) => file.split("/").pop().replace(/\.xml$/u, ""));
  record.models = inside("Model", ".php").filter((file) => file.split("/").length === 3).length;
  record.controllers = inside("Controller", ".php").length;
  record.vendor = names.some((file) => file.startsWith(`${root}/vendor/`));
  const ini = Object.fromEntries(execFileSync("unzip", ["-p", path, `${root}/facturascripts.ini`], { encoding: "utf8" })
    .split(/\r?\n/u).map((line) => /^\s*([a-z_]+)\s*=\s*['"]?(.*?)['"]?\s*$/u.exec(line)).filter(Boolean)
    .map(([, key, value]) => [key, value]));
  record.ini = { name: ini.name, version: ini.version, min_version: ini.min_version, min_php: ini.min_php };
  const words = (value) => (value ?? "").split(",").map((word) => word.trim()).filter(Boolean);
  record.require = words(ini.require);
  record.require_php = words(ini.require_php);
  if (ini.name !== name) return exclude(`the ZIP is the plugin ${ini.name}`);
  if (Number(ini.min_version) > CORE) return exclude(`facturascripts.ini needs core ${ini.min_version}`);
  for (const dependency of record.require) {
    const other = await examine(dependency, `dependency of ${name}`);
    if (!other.eligible) return exclude(`requires ${dependency}: ${other.exclusion}`);
  }
  record.eligible = true;
  return record;
}

// Walk the ranking until there are TOP eligible plugins: the exclusions stay in the list.
let eligible = 0;
let walked = 0;
for (const { rank, name } of ranking) {
  if (eligible >= TOP) break;
  const record = await examine(name, rank <= TOP ? "original top" : "replacement");
  record.rank = rank;
  if (!record.groups.includes(rank <= TOP ? "original top" : "replacement")) record.groups.unshift(rank <= TOP ? "original top" : "replacement");
  if (record.eligible) record.cohort_position = ++eligible;
  walked = rank;
}
for (const name of TARGETED) {
  const record = await examine(name, "targeted");
  record.rank ??= ranking.find((entry) => entry.name === name)?.rank ?? null;
}
for (const record of records.values()) record.rank ??= ranking.find((entry) => entry.name === record.name)?.rank ?? null;

const all = [...records.values()];
const cohort = all.filter((record) => record.cohort_position);
writeFileSync(output, `${JSON.stringify({
  retrieved_at_utc: { list: stamp("PluginInfoList.json"), builds: stamp("DownloadBuild.json"), ranking: stamp("plugins-downloads-des-0.html") },
  sources: SOURCES,
  snapshot_sha256: { "PluginInfoList.json": sha("sha256", join(catalogDir, "PluginInfoList.json")), "DownloadBuild.json": sha("sha256", join(catalogDir, "DownloadBuild.json")) },
  host: { core: CORE, php_default: PHP_DEFAULT, php_offered_up_to: PHP_MAX },
  metric: {
    name: "position in the official catalog ordered by downloads (sort=downloads-des)",
    values: "not published: the catalog and both JSON endpoints give no download or install figure, only this order",
    window: "not stated by the source; treated as unknown (probably cumulative)",
    limits: "an ordinal proxy; ties, the counting rule and the period cannot be checked from outside",
  },
  cohort: {
    label: `first ${TOP} eligible free plugins in the catalog's order by downloads, for core ${CORE}`,
    ranked: ranking.length, walked_to_rank: walked, examined: all.length, eligible: all.filter((record) => record.eligible).length,
    downloaded: all.filter((record) => record.sha256).length,
    original_top: ranking.slice(0, TOP).map((entry) => entry.name),
    excluded_in_walk: all.filter((record) => record.rank && record.rank <= walked && !record.eligible && !record.groups.every((group) => group.startsWith("dependency") || group === "targeted"))
      .map((record) => ({ rank: record.rank, name: record.name, reason: record.exclusion })),
    replacements: cohort.filter((record) => record.rank > TOP).map((record) => record.name),
    selected: cohort.map((record) => record.name),
    targeted: TARGETED,
  },
  ranking: ranking.map(({ rank, name }) => {
    const entry = listed.get(name);
    return { rank, name, id: entry.idplugin, price: entry.price, min_core: entry.mincore, max_core: entry.maxcore, version: entry.version };
  }),
  plugins: all.sort((a, b) => (a.rank ?? 1e9) - (b.rank ?? 1e9) || a.name.localeCompare(b.name)),
}, null, 1)}\n`);
console.log(`ranked ${ranking.length}, walked to ${walked}, examined ${all.length}, eligible ${all.filter((record) => record.eligible).length}, cohort ${cohort.length}`);
