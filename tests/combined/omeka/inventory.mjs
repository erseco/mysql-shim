// Dated inventory of the Omeka S modules of the official catalog, ranked by
// the download figure that the catalog itself publishes.
//
//   node inventory.mjs --out modules.json --artifacts <private directory> \
//        [--omeka 4.3.0] [--top 100] [--targeted Mapping,DataTypeGeometry,Cartography,EasyAdmin] \
//        [--snapshot <directory with s_module.json and modules.html>]
//
// The artifacts directory keeps the downloaded archives and the raw catalog
// snapshot. It is private: only modules.json is meant to be shared.
// Needs Node 22+, unzip and shasum-free hashing (node:crypto). `gh` is optional
// and only used to read the licence of a repository when module.ini has none.
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const CATALOG_URL = "https://omeka.org/add-ons/json/s_module.json";
const PAGE_URL = "https://omeka.org/s/modules/";

const args = Object.fromEntries(
  process.argv.slice(2).reduce((pairs, arg, i, all) => {
    if (arg.startsWith("--")) pairs.push([arg.slice(2), all[i + 1]]);
    return pairs;
  }, []),
);
const out = args.out ?? "modules.json";
const artifacts = args.artifacts;
if (!artifacts) throw new Error("--artifacts <directory> is required");
const target = args.omeka ?? "4.3.0";
const top = Number(args.top ?? 100);
const targeted = (args.targeted ?? "Mapping,DataTypeGeometry,Cartography,EasyAdmin").split(",");

// ---- version constraints, as Composer reads them --------------------------

const parts = (version) =>
  version.replace(/^v/u, "").split("-")[0].split(".").map((n) => Number(n) || 0);
const compare = (a, b) => {
  for (let i = 0; i < 3; i += 1) {
    if ((a[i] ?? 0) !== (b[i] ?? 0)) return (a[i] ?? 0) - (b[i] ?? 0);
  }
  return 0;
};

function satisfiesOne(version, constraint) {
  const match = constraint.match(/^(\^|~|>=|<=|>|<|=)?\s*v?(\d+(?:\.\d+){0,2})/u);
  if (!match) return false;
  const [, operator = "=", written] = match;
  const wanted = parts(written);
  const given = wanted.length;
  const delta = compare(version, wanted);
  if (operator === ">=") return delta >= 0;
  if (operator === "<=") return delta <= 0;
  if (operator === ">") return delta > 0;
  if (operator === "<") return delta < 0;
  if (operator === "=") return delta === 0;
  let upper;
  if (operator === "^") {
    const first = wanted.findIndex((n) => n !== 0);
    const at = first === -1 ? given - 1 : first;
    upper = wanted.map((n, i) => (i < at ? n : i === at ? n + 1 : 0));
  } else {
    // ~1.2 allows the last given number to grow; ~1.2.3 only the patch.
    const at = Math.max(0, given - 2);
    upper = wanted.map((n, i) => (i < at ? n : i === at ? n + 1 : 0));
  }
  return delta >= 0 && compare(version, upper) < 0;
}

export function satisfies(version, constraint) {
  if (!constraint) return null;
  const wanted = parts(version);
  return constraint.split(/\s*\|\|?\s*/u).some((alternative) =>
    alternative
      .trim()
      .split(/\s*,\s*|\s+(?=[\^~<>=\d])/u)
      .filter(Boolean)
      .every((one) => satisfiesOne(wanted, one)),
  );
}

for (const [constraint, expected] of [
  ["^4.0.0", true], ["^3.1.0 || ^4.0.0", true], ["^3.1.0|^4.0.0", true], ["^4.3.0", true],
  ["^4.3.1", false], ["^3.0.0", false], ["~4.0.0", false], ["~4.2", true], [">=2.0.0", true],
  [">=1.0.0 <2.1", false], ["^3.0.0 || 4.0.0", false], ["^4.0", true], ["<2.0.0", false],
]) {
  if (satisfies("4.3.0", constraint) !== expected) {
    throw new Error(`constraint self-check failed for ${constraint}`);
  }
}

// ---- catalog --------------------------------------------------------------

const sha256 = (bytes) => createHash("sha256").update(bytes).digest("hex");
mkdirSync(join(artifacts, "catalog"), { recursive: true });

async function snapshot(name, url) {
  const path = join(args.snapshot ?? join(artifacts, "catalog"), name);
  if (!args.snapshot) {
    const response = await fetch(url);
    if (!response.ok) throw new Error(`${url}: HTTP ${response.status}`);
    writeFileSync(path, Buffer.from(await response.arrayBuffer()));
  }
  const bytes = readFileSync(path);
  return { bytes, sha256: sha256(bytes), size: bytes.length };
}

const retrieved = args.snapshot
  ? JSON.parse(readFileSync(join(args.snapshot, "retrieved.json"), "utf8")).retrieved
  : new Date().toISOString();
const catalogFile = await snapshot("s_module.json", CATALOG_URL);
const pageFile = await snapshot("modules.html", PAGE_URL);
if (!args.snapshot) {
  writeFileSync(join(artifacts, "catalog", "retrieved.json"), JSON.stringify({ retrieved }));
}
const catalog = JSON.parse(catalogFile.bytes.toString("utf8"));

// The page's own figure (its "Most downloaded" order), to check the sum against.
const pageDownloads = new Map();
for (const entry of pageFile.bytes.toString("utf8").split('<div class="module addon-entry"').slice(1)) {
  const downloads = entry.match(/data-downloads="(\d+)"/u);
  const name = entry.match(/<h4><a href="([^"]+)">/u);
  if (downloads && name) pageDownloads.set(decodeURIComponent(name[1]), Number(downloads[1]));
}

const total = (entry) =>
  Object.values(entry.versions).reduce((sum, version) => sum + (version.downloads ?? 0), 0);
const ranking = Object.values(catalog)
  .map((entry) => ({ entry, downloads: total(entry) }))
  .sort((a, b) => b.downloads - a.downloads || a.entry.dirname.localeCompare(b.entry.dirname))
  .map((row, i) => ({ rank: i + 1, ...row }));
const byName = new Map(ranking.map((row) => [row.entry.dirname, row]));
const pageMismatches = ranking
  .filter((row) => pageDownloads.has(row.entry.dirname) && pageDownloads.get(row.entry.dirname) !== row.downloads)
  .map((row) => row.entry.dirname);

// ---- one module -----------------------------------------------------------

const newestFirst = (entry) =>
  Object.values(entry.versions).sort(
    (a, b) => compare(parts(b.version), parts(a.version)) || String(b.created).localeCompare(String(a.created)),
  );

function chooseRelease(entry) {
  const latest = entry.versions[entry.latest_version];
  if (latest && satisfies(target, latest.omeka_version_constraint) !== false) {
    return { release: latest, fallback: false };
  }
  const older = newestFirst(entry).find((v) => satisfies(target, v.omeka_version_constraint) === true);
  return older ? { release: older, fallback: true } : { release: latest ?? null, fallback: false };
}

function unzip(flags, archive, member = []) {
  return execFileSync("unzip", [...flags, archive, ...member], {
    encoding: "utf8",
    maxBuffer: 256 * 1024 * 1024,
    stdio: ["ignore", "pipe", "pipe"],
  });
}

function readIni(text) {
  const values = {};
  for (const line of text.split(/\r?\n/u)) {
    const match = line.match(/^\s*([A-Za-z_.]+)\s*=\s*(.*?)\s*$/u);
    if (match) values[match[1]] = match[2].replace(/^"(.*)"$/u, "$1").replace(/^'(.*)'$/u, "$1");
  }
  return values;
}

let ghAvailable = true;
function repositoryLicence(owner, repo) {
  if (!ghAvailable) return null;
  try {
    return execFileSync("gh", ["api", `repos/${owner}/${repo}`, "--jq", ".license.spdx_id // empty"], {
      encoding: "utf8",
      stdio: ["ignore", "pipe", "ignore"],
    }).trim() || null;
  } catch (error) {
    if (error.code === "ENOENT") ghAvailable = false;
    return null;
  }
}

const inspected = new Map();
async function inspect(name) {
  if (inspected.has(name)) return inspected.get(name);
  const row = byName.get(name);
  /** @type {Record<string, any>} */
  const record = {
    name,
    rank: row?.rank ?? null,
    downloads: row?.downloads ?? null,
    in_catalog: Boolean(row),
  };
  inspected.set(name, record);
  if (!row) {
    record.eligible = false;
    record.exclusion = "not in the official catalog";
    return record;
  }
  const { entry } = row;
  const { release, fallback } = chooseRelease(entry);
  Object.assign(record, {
    catalog_id: entry.id,
    owner: entry.owner,
    repository: `https://github.com/${entry.owner}/${entry.repo}`,
    registered: entry.registered,
    releases_in_catalog: Object.keys(entry.versions).length,
    latest_version: entry.latest_version,
    latest_version_constraint: entry.versions[entry.latest_version]?.omeka_version_constraint ?? null,
  });
  if (!release) {
    record.eligible = false;
    record.exclusion = "no release in the catalog";
    return record;
  }
  Object.assign(record, {
    artifact_version: release.version,
    artifact_url: release.download_url,
    artifact_published: release.created,
    artifact_downloads: release.downloads,
    catalog_constraint: release.omeka_version_constraint ?? null,
    older_release_chosen: fallback,
  });
  if (satisfies(target, release.omeka_version_constraint) === false) {
    record.eligible = false;
    record.exclusion = `incompatible host version: no release in the catalog accepts Omeka S ${target} (latest asks for ${release.omeka_version_constraint})`;
    return record;
  }

  const file = join(artifacts, `${name}-${release.version}.zip`);
  if (!existsSync(file)) {
    try {
      const response = await fetch(release.download_url, { redirect: "follow" });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      writeFileSync(file, Buffer.from(await response.arrayBuffer()));
    } catch (error) {
      record.eligible = false;
      record.download = `unavailable: ${error.message}`;
      record.exclusion = `download unavailable (${error.message})`;
      return record;
    }
  }
  const bytes = readFileSync(file);
  Object.assign(record, {
    download: "ok",
    artifact_file: `${name}-${release.version}.zip`,
    artifact_sha256: sha256(bytes),
    artifact_size: statSync(file).size,
  });
  let members;
  try {
    if (bytes.readUInt32LE(0) !== 0x04034b50) throw new Error("no ZIP signature");
    unzip(["-tqq"], file);
    members = unzip(["-Z1"], file).split("\n").filter(Boolean);
  } catch (error) {
    record.eligible = false;
    record.exclusion = `not a valid ZIP archive (${String(error.message).split("\n")[0]})`;
    return record;
  }
  const ini = members.find((m) => /^[^/]+\/config\/module\.ini$/u.test(m));
  if (!ini) {
    record.eligible = false;
    record.exclusion = "archive has no <module>/config/module.ini";
    return record;
  }
  const root = ini.split("/")[0];
  const info = readIni(unzip(["-p"], file, [ini]));
  const moduleFile = members.includes(`${root}/Module.php`) ? unzip(["-p"], file, [`${root}/Module.php`]) : "";
  const declared = (info.dependencies ?? "")
    .split(/[\s,]+/u)
    .map((d) => d.trim())
    .filter(Boolean);
  // Dependencies that module.ini does not declare: the list that the module
  // checks when it is installed, the trait of Common, and the class of Generic
  // when the archive does not bring its own copy.
  const implicit = [];
  const add = (dependency) => {
    if (dependency !== name && !declared.includes(dependency) && !implicit.includes(dependency)) implicit.push(dependency);
  };
  const list = moduleFile.match(/protected\s+\$dependencies\s*=\s*\[([\s\S]*?)\]/u);
  for (const quoted of list?.[1].matchAll(/['"]([A-Za-z0-9_]+)['"]/gu) ?? []) add(quoted[1]);
  if (/\\Common\\TraitModule|use Common\\TraitModule/u.test(moduleFile)) add("Common");
  if (
    /use Generic\\AbstractModule|extends \\?Generic\\AbstractModule/u.test(moduleFile) &&
    !members.includes(`${root}/src/Generic/AbstractModule.php`)
  ) {
    add("Generic");
  }
  const minimum = {};
  for (const wanted of moduleFile.matchAll(/['"]([A-Z][A-Za-z0-9]+)['"],\s*['"](\d+(?:\.\d+)+)['"]/gu)) {
    if (implicit.includes(wanted[1])) minimum[wanted[1]] = wanted[2];
  }
  const installSql = members.filter((m) => /\/data\/install\/[^/]+\.sql$/u.test(m)).map((m) => m.slice(root.length + 1));
  const sqlText = installSql.map((m) => unzip(["-p"], file, [`${root}/${m}`])).join("\n");
  const tables = [...`${sqlText}\n${moduleFile}`.matchAll(/CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?/giu)].map((m) => m[1]);
  Object.assign(record, {
    archive_root: root,
    module_ini: {
      name: info.name ?? null,
      version: info.version ?? null,
      omeka_version_constraint: info.omeka_version_constraint ?? null,
      license: info.license ?? null,
      author: info.author ?? null,
      module_link: info.module_link ?? null,
    },
    license: info.license || null,
    license_source: info.license ? "module.ini" : null,
    dependencies: declared,
    implicit_dependencies: implicit,
    implicit_dependency_minimum_versions: minimum,
    database: {
      install_sql_files: installSql,
      creates_tables: [...new Set(tables)].sort(),
      module_php_runs_sql: /CREATE TABLE|ALTER TABLE|->exec\(|executeStatement\(|execSqlFromFile\(/u.test(moduleFile),
      entities: members.filter((m) => /\/src\/Entity\/[^/]+\.php$/u.test(m)).length,
      upgrade_script: members.some((m) => /\/data\/scripts\/upgrade\.php$/u.test(m)) || /function upgrade\(/u.test(moduleFile),
    },
    files: members.length,
    has_composer_vendor: members.some((m) => m.startsWith(`${root}/vendor/`)),
  });
  if (!record.license) {
    record.license = repositoryLicence(entry.owner, entry.repo);
    record.license_source = record.license ? "GitHub repository metadata" : null;
  }
  if (root !== name) {
    record.eligible = false;
    record.exclusion = `archive root "${root}" is not the module directory "${name}"`;
    return record;
  }
  if (satisfies(target, info.omeka_version_constraint) === false) {
    record.eligible = false;
    record.exclusion = `incompatible host version: module.ini asks for ${info.omeka_version_constraint}`;
    return record;
  }
  for (const dependency of [...declared, ...implicit]) {
    const other = await inspect(dependency);
    if (!other.eligible) {
      record.eligible = false;
      record.exclusion = `unavailable dependency ${dependency}: ${other.exclusion}`;
      return record;
    }
    if (minimum[dependency] && compare(parts(other.artifact_version), parts(minimum[dependency])) < 0) {
      record.eligible = false;
      record.exclusion = `unavailable dependency ${dependency}: needs ${minimum[dependency]}, the catalog has ${other.artifact_version}`;
      return record;
    }
  }
  record.eligible = true;
  record.exclusion = null;
  return record;
}

// ---- cohort ---------------------------------------------------------------

const original = ranking.slice(0, top).map((row) => row.entry.dirname);
const cohort = [];
const exclusions = [];
const replacements = [];
for (const row of ranking) {
  if (cohort.length >= top) break;
  const name = row.entry.dirname;
  const record = await inspect(name);
  process.stderr.write(`${row.rank} ${name} ${record.eligible ? "eligible" : `excluded: ${record.exclusion}`}\n`);
  if (record.eligible) {
    cohort.push(name);
    if (row.rank > top) replacements.push(name);
  } else {
    exclusions.push({ rank: row.rank, name, reason: record.exclusion, in_original_top: row.rank <= top });
  }
}
for (const name of targeted) await inspect(name);

const role = (name) => [
  ...(cohort.includes(name) ? ["ranked"] : []),
  ...(targeted.includes(name) ? ["targeted"] : []),
  ...(!cohort.includes(name) && !targeted.includes(name) && inspected.get(name)?.eligible ? ["dependency only"] : []),
];
const modules = [...inspected.values()]
  .map((record) => ({ ...record, roles: role(record.name) }))
  .sort((a, b) => (a.rank ?? 1e9) - (b.rank ?? 1e9));

writeFileSync(
  out,
  `${JSON.stringify(
    {
      retrieved_utc: retrieved,
      host: { application: "Omeka S", version: target },
      sources: [
        { url: CATALOG_URL, sha256: catalogFile.sha256, bytes: catalogFile.size, use: "module list, releases, constraints, download figures" },
        { url: PAGE_URL, sha256: pageFile.sha256, bytes: pageFile.size, use: "cross-check of the figure behind the page's Most downloaded order" },
      ],
      metric: {
        name: "catalog downloads",
        definition:
          "Sum of the `downloads` field of every release of the module registered in the catalog. Each value is the download count of that release's GitHub asset as omeka.org last copied it.",
        window: "Cumulative since each release asset was published; no time window. Snapshot at retrieved_utc.",
        limits:
          "Counts downloads of release assets from GitHub, by anyone and anything, including automated ones. It is not a number of installations or of sites. Modules with many releases or a long history accumulate more. Releases that are not registered in the catalog are not counted.",
        page_entries_checked: pageDownloads.size,
        page_entries_that_differ: pageMismatches,
      },
      method: {
        ranking: "All catalog modules by the metric, descending; ties by directory name.",
        release: `Latest release of the catalog if it accepts Omeka S ${target}; otherwise the newest release that does.`,
        eligibility: `Published ZIP downloads and is valid, contains <module>/config/module.ini, both the catalog and module.ini accept Omeka S ${target}, and every declared or implicit module dependency is itself eligible.`,
        replacements: `Excluded modules stay in the denominator. The next eligible modules after rank ${top} fill their places.`,
      },
      counts: {
        catalog_modules: ranking.length,
        original_top: original.length,
        original_top_eligible: original.filter((name) => inspected.get(name)?.eligible).length,
        excluded_while_filling: exclusions.length,
        replacements: replacements.length,
        cohort: cohort.length,
        shortfall: top - cohort.length,
        targeted: targeted.length,
        targeted_outside_cohort: targeted.filter((name) => !cohort.includes(name)).length,
        artifacts_downloaded: modules.filter((m) => m.download === "ok").length,
      },
      original_top: original,
      exclusions,
      replacements,
      cohort,
      targeted,
      ranking: ranking.map((row) => ({
        rank: row.rank,
        name: row.entry.dirname,
        downloads: row.downloads,
        latest_version: row.entry.latest_version,
        latest_version_constraint: row.entry.versions[row.entry.latest_version]?.omeka_version_constraint ?? null,
      })),
      modules,
    },
    null,
    2,
  )}\n`,
);
process.stderr.write(`cohort ${cohort.length}/${top}, exclusions ${exclusions.length}, replacements ${replacements.length}\n`);
