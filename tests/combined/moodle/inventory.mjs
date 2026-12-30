#!/usr/bin/env node
// Plugin inventory for the Moodle compatibility run.
//
//   node inventory.mjs stars  <pluglist.json> <stars.json>
//   node inventory.mjs select <pluglist.json> <stars.json> <plugins.json> [--top 25] [--moodle 5.3]
//                             [--types mod,block,...] [--manual a,b] [--requires c] [--upgrade d:version]
//   node inventory.mjs fetch  <plugins.json> <artifact-dir>
//
// pluglist.json is https://download.moodle.org/api/1.3/pluglist.php, saved as it came.
//
// The ranking is a PROXY. The directory's statistics page (active sites per plugin)
// refuses automated clients, so the plugins are ordered by the stars of the GitHub
// repository that the directory names as their source. Stars count interest on GitHub,
// not installed sites: a plugin kept elsewhere has no value, and plugins that share a
// repository share its value. "select" writes this next to the data.
//
// "stars" needs the gh CLI, logged in. "fetch" needs curl and unzip. No other dependency.

import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const USER_AGENT = "plugin-inventory/1.0 (compatibility test; curl)";
const STATS_URL = "https://moodle.org/plugins/stats.php";
const PLUGLIST_URL = "https://download.moodle.org/api/1.3/pluglist.php";

const [command, ...rest] = process.argv.slice(2);
const flags = {};
const args = [];
for (let i = 0; i < rest.length; i++) {
  if (rest[i].startsWith("--")) flags[rest[i].slice(2)] = rest[++i];
  else args.push(rest[i]);
}
const readJson = (path) => JSON.parse(readFileSync(path, "utf8"));
const writeJson = (path, value) => writeFileSync(path, `${JSON.stringify(value, null, 1)}\n`);
const now = () => new Date().toISOString().replace(/\.\d+Z$/, "Z");

// "https://github.com/owner/repo.git/tree/x" -> "owner/repo"
function githubRepo(source) {
  const m = /^https?:\/\/(?:www\.)?github\.com\/([\w.-]+)\/([\w.-]+?)(?:\.git)?(?:[/#?].*)?$/i.exec(source || "");
  return m ? `${m[1]}/${m[2]}`.toLowerCase() : null;
}

function stars(pluglistPath, outPath) {
  const repos = [...new Set(readJson(pluglistPath).plugins.map((p) => githubRepo(p.source)).filter(Boolean))];
  const out = existsSync(outPath) ? readJson(outPath) : { source: "GitHub GraphQL API, repository.stargazerCount", repos: {} };
  const todo = repos.filter((r) => !(r in out.repos));
  for (let i = 0; i < todo.length; i += 50) {
    const batch = todo.slice(i, i + 50);
    const query = `query{${batch
      .map((r, n) => {
        const [owner, name] = r.split("/");
        return `r${n}:repository(owner:${JSON.stringify(owner)},name:${JSON.stringify(name)}){nameWithOwner stargazerCount isFork isArchived licenseInfo{spdxId}}`;
      })
      .join(" ")}}`;
    let text;
    try {
      text = execFileSync("gh", ["api", "graphql", "-f", `query=${query}`], { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] });
    } catch (error) {
      // A repository that no longer exists makes gh fail, with the others in its output.
      text = error.stdout;
    }
    const data = JSON.parse(text).data || {};
    batch.forEach((r, n) => {
      const repo = data[`r${n}`];
      out.repos[r] = repo
        ? { repo: repo.nameWithOwner, stars: repo.stargazerCount, fork: repo.isFork, archived: repo.isArchived, license: repo.licenseInfo?.spdxId || null }
        : { missing: true };
    });
    out.retrieved = now();
    writeJson(outPath, out);
    process.stderr.write(`stars: ${Math.min(i + 50, todo.length)}/${todo.length}\n`);
  }
}

// Whether the repository is the plugin itself: a plugin keeps version.php at its root.
// Asked once per repository, and kept in the stars file.
function isPluginRepository(starData, starsPath, key) {
  const info = starData.repos[key];
  if (info.pluginRoot === undefined) {
    try {
      execFileSync("gh", ["api", `repos/${info.repo}/contents/version.php`, "--jq", ".name"], { stdio: ["ignore", "pipe", "ignore"] });
      info.pluginRoot = true;
    } catch {
      info.pluginRoot = false;
    }
    writeJson(starsPath, starData);
  }
  return info.pluginRoot;
}

// The newest version that declares the wanted Moodle release, stable ones first.
function versionFor(plugin, moodle) {
  return plugin.versions
    .filter((v) => v.supportedmoodles.some((m) => m.release === moodle))
    .sort((a, b) => (b.maturity >= 200) - (a.maturity >= 200) || Number(b.version) - Number(a.version))[0];
}

function select(pluglistPath, starsPath, outPath) {
  const top = Number(flags.top || 25);
  const moodle = flags.moodle || "5.3";
  const pluglist = readJson(pluglistPath);
  const starData = readJson(starsPath);
  const ranked = pluglist.plugins
    .map((p) => ({ plugin: p, key: githubRepo(p.source) }))
    .map((x) => ({ ...x, info: x.key ? starData.repos[x.key] : null }))
    .filter((x) => x.info && !x.info.missing)
    .sort((a, b) => b.info.stars - a.info.stars || a.plugin.component.localeCompare(b.plugin.component));

  const seenRepo = new Map();
  const rows = [];
  let eligible = 0;
  for (const [index, { plugin, info, key }] of ranked.entries()) {
    const version = versionFor(plugin, moodle);
    const row = {
      rawRank: index + 1,
      component: plugin.component,
      name: plugin.name,
      type: plugin.component.split("_")[0],
      metricValue: info.stars,
      sourceRepo: `https://github.com/${info.repo}`,
      licenseDetected: info.license,
      paid: plugin.isPaid,
      eligible: true,
      exclusionReason: null,
    };
    if (plugin.isPaid) row.exclusionReason = "paid plugin: not acquired";
    else if (!version) {
      const newest = [...new Set(plugin.versions.flatMap((v) => v.supportedmoodles.map((m) => m.release)))].sort((a, b) => parseFloat(b) - parseFloat(a))[0];
      row.exclusionReason = `no release declares Moodle ${moodle} (newest declared: ${newest || "none"})`;
    } else if (seenRepo.has(info.repo)) row.exclusionReason = `shares the repository, and so the proxy value, of #${seenRepo.get(info.repo)}`;
    else if (info.fork) row.exclusionReason = "the source is a fork: its stars are not the plugin's";
    else if (!isPluginRepository(starData, starsPath, key)) row.exclusionReason = "the source is not the plugin's repository (no version.php at its root): its stars are another project's";
    if (row.exclusionReason) row.eligible = false;
    else {
      seenRepo.set(info.repo, row.rawRank);
      eligible++;
      Object.assign(row, {
        supportedMoodle: version.supportedmoodles.map((m) => m.release),
        artifactUrl: version.downloadurl,
        artifactVersion: String(version.version),
        artifactRelease: version.release,
        artifactMaturity: version.maturity,
        artifactMd5: version.downloadmd5,
        vcsTag: version.vcstag || null,
      });
    }
    rows.push(row);
    if (eligible >= top) break;
  }

  // Two separate groups, outside the ranked cohort and labelled as such.
  const added = (index, plugin, info, version, addedFor) => ({
    rawRank: index + 1,
    component: plugin.component,
    name: plugin.name,
    type: plugin.component.split("_")[0],
    metricValue: info.stars,
    sourceRepo: `https://github.com/${info.repo}`,
    licenseDetected: info.license,
    paid: false,
    eligible: true,
    exclusionReason: null,
    addedFor,
    supportedMoodle: version.supportedmoodles.map((m) => m.release),
    artifactUrl: version.downloadurl,
    artifactVersion: String(version.version),
    artifactRelease: version.release,
    artifactMaturity: version.maturity,
    artifactMd5: version.downloadmd5,
    vcsTag: version.vcstag || null,
  });
  // The first eligible plugin of each wanted type that the cohort lacks.
  const wanted = (flags.types || "mod,block,qtype,enrol,report,local,theme").split(",");
  const have = new Set(rows.filter((r) => r.eligible).map((r) => r.type));
  const additions = [];
  for (const type of wanted.filter((t) => !have.has(t))) {
    for (const [index, { plugin, info, key }] of ranked.entries()) {
      const version = versionFor(plugin, moodle);
      if (plugin.component.split("_")[0] !== type || plugin.isPaid || !version || info.fork || seenRepo.has(info.repo)) continue;
      if (!isPluginRepository(starData, starsPath, key)) continue;
      seenRepo.set(info.repo, index + 1);
      additions.push(added(index, plugin, info, version, `type coverage: the ranked cohort has no "${type}" plugin`));
      break;
    }
  }
  // Plugins named by hand (--manual a,b,c): not chosen by rank. A plugin that another
  // one needs is named with --requires and is installed as its prerequisite only.
  const byHand = (list, label, anyRelease = false) =>
    (list ? list.split(",") : []).map((component) => {
      const index = ranked.findIndex((x) => x.plugin.component === component);
      const plugin = ranked[index]?.plugin;
      const declared = plugin && versionFor(plugin, moodle);
      // A prerequisite is taken at its newest release even when it does not declare this Moodle.
      const version = declared || (anyRelease && plugin ? [...plugin.versions].sort((a, b) => Number(b.version) - Number(a.version))[0] : null);
      if (!version || plugin.isPaid) throw new Error(`${component}: not rankable, paid, or without a release for Moodle ${moodle}`);
      return { ...added(index, plugin, ranked[index].info, version, label), declaresMoodleRelease: Boolean(declared) };
    });
  const manualAdditions = byHand(flags.manual, "chosen by hand for database coverage (tables, reports, question data), NOT by rank");
  // An older release of a plugin of this file (--upgrade component:version), for the
  // test that installs it, stores data and then upgrades to the release above.
  const upgradeSources = (flags.upgrade ? flags.upgrade.split(",") : []).map((pair) => {
    const [component, wantedVersion] = pair.split(":");
    const index = ranked.findIndex((x) => x.plugin.component === component);
    const version = ranked[index]?.plugin.versions.find((v) => String(v.version) === wantedVersion);
    if (!version) throw new Error(`${pair}: no such release`);
    return added(index, ranked[index].plugin, ranked[index].info, version, "older release, the starting point of the upgrade test");
  });
  const prerequisites = byHand(flags.requires, "prerequisite of another plugin of this file; installed with it, not tested on its own", true);

  writeJson(outPath, {
    retrievedUtc: { pluglist: new Date(pluglist.timestamp * 1000).toISOString().replace(/\.\d+Z$/, "Z"), stars: starData.retrieved, written: now() },
    sources: { pluglist: PLUGLIST_URL, statistics: STATS_URL, proxy: "https://api.github.com/graphql (repository.stargazerCount)" },
    metric: {
      wanted: "active sites per plugin, from the statistics page of the plugins directory",
      wantedStatus: "NOT RETRIEVED: the page answers 403 (Cloudflare) to an automated client; no figure from it is used here",
      used: "PROXY: stars of the GitHub repository that the directory names as the plugin's source",
      window: "cumulative since the repository was created; read once, at retrievedUtc.stars",
      limits: [
        "stars count interest among developers on GitHub, not installed sites",
        "a plugin whose source is not on GitHub has no value and cannot enter the ranking",
        "plugins that share a repository share its value: only the first one counts, the others are excluded",
        "forks are excluded: their stars are not the plugin's",
        "a source link that is not the plugin's own repository (no version.php at its root) is excluded: its stars are another project's",
      ],
    },
    moodleRelease: moodle,
    counts: {
      inDirectory: pluglist.plugins.length,
      withGithubSource: pluglist.plugins.filter((p) => githubRepo(p.source)).length,
      ranked: ranked.length,
      listed: rows.length,
      eligible,
      excluded: rows.length - eligible,
      additions: additions.length,
      manualAdditions: manualAdditions.length,
      prerequisites: prerequisites.length,
    },
    cohort: rows,
    additions,
    manualAdditions,
    prerequisites,
    upgradeSources,
  });
}

function sha256(path) {
  return createHash("sha256").update(readFileSync(path)).digest("hex");
}

// What version.php and db/install.xml of the archive say.
function inspect(zip) {
  const names = execFileSync("unzip", ["-Z1", zip], { encoding: "utf8", maxBuffer: 1 << 28 }).split("\n").filter(Boolean);
  const root = names[0].split("/")[0];
  const read = (name) => execFileSync("unzip", ["-p", zip, name], { encoding: "utf8", maxBuffer: 1 << 28 });
  const info = { rootDirectory: root, files: names.filter((n) => !n.endsWith("/")).length };
  if (names.includes(`${root}/version.php`)) {
    const php = read(`${root}/version.php`).replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "");
    const value = (key) => new RegExp(`\\$plugin->${key}\\s*=\\s*['"]?([^'";]+)['"]?\\s*;`).exec(php)?.[1].trim() || null;
    info.component = value("component");
    info.version = value("version");
    info.requires = value("requires");
    info.release = value("release");
    const supported = /\$plugin->supported\s*=\s*\[([^\]]*)\]/.exec(php);
    info.supported = supported ? supported[1].split(",").map((s) => s.trim()).filter(Boolean) : null;
    const deps = /\$plugin->dependencies\s*=\s*(?:array\s*\(|\[)([\s\S]*?)(?:\)|\])\s*;/.exec(php);
    info.dependencies = deps ? Object.fromEntries([...deps[1].matchAll(/['"]([\w]+)['"]\s*=>\s*([\w]+)/g)].map((m) => [m[1], m[2]])) : {};
  }
  const xml = `${root}/db/install.xml`;
  info.installXml = names.includes(xml);
  info.tables = info.installXml ? [...read(xml).matchAll(/<TABLE\s+NAME="([^"]+)"/g)].map((m) => m[1]) : [];
  info.upgradePhp = names.includes(`${root}/db/upgrade.php`);
  info.subplugins = names.includes(`${root}/db/subplugins.json`);
  return info;
}

function fetch(pluginsPath, dir) {
  mkdirSync(dir, { recursive: true });
  const data = readJson(pluginsPath);
  for (const row of [...data.cohort, ...data.additions, ...data.manualAdditions, ...data.prerequisites, ...(data.upgradeSources || [])].filter((r) => r.eligible && r.artifactUrl)) {
    const file = `${row.component}-${row.artifactVersion}.zip`;
    const path = join(dir, file);
    if (!existsSync(path)) {
      try {
        execFileSync("curl", ["-sS", "-L", "-f", "-m", "300", "-A", USER_AGENT, "-o", path, row.artifactUrl], { stdio: ["ignore", "ignore", "pipe"] });
      } catch (error) {
        row.download = { status: "download unavailable", error: String(error.stderr || error.message).trim() };
        continue;
      }
    }
    const md5 = createHash("md5").update(readFileSync(path)).digest("hex");
    let zipOk = true;
    try {
      execFileSync("unzip", ["-tq", path], { stdio: "ignore" });
    } catch {
      zipOk = false;
    }
    row.download = {
      status: zipOk && md5 === row.artifactMd5 ? "ok" : zipOk ? "ok, md5 differs from the directory's" : "download unavailable: not a valid ZIP",
      file,
      bytes: statSync(path).size,
      sha256: sha256(path),
      md5,
      md5Matches: md5 === row.artifactMd5,
      zipValid: zipOk,
    };
    if (zipOk) row.archive = inspect(path);
    process.stderr.write(`fetch: ${row.component} ${row.download.status}\n`);
  }
  data.retrievedUtc.artifacts = now();
  writeJson(pluginsPath, data);
}

if (command === "stars") stars(args[0], args[1]);
else if (command === "select") select(args[0], args[1], args[2]);
else if (command === "fetch") fetch(args[0], args[1]);
else {
  process.stderr.write("usage: inventory.mjs stars|select|fetch ... (see the head of the file)\n");
  process.exit(2);
}
