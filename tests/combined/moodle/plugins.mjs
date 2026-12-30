#!/usr/bin/env node
// Every plugin of plugins.json on a fresh Playground site of its own, in a real browser,
// in the MySQL dialect mode (?db=mysql), stage by stage:
//
//   boot -> install -> enable -> operate -> list -> update -> persist -> uninstall
//
//   node plugins.mjs --base http://127.0.0.1:8185 --arm b0 --playground <checkout> \
//        --bridge-sha <checksum of the bridge the arm was built with> \
//        --plugins plugins.json --artifacts <dir of the archives> --out <dir> \
//        [--only mod_x,block_y] [--redo] [--moodle 5.3] [--headed] [--control] \
//        [--browser chromium|firefox|webkit]
//
// The site is served by someone else (the arm's static server); this script starts only a
// server for the plugin archives, on the machine itself, and a browser that cannot resolve
// any other host. Writes <out>/plugins-<arm>.json after every plugin, so a run that stops
// goes on where it was; --redo runs a plugin again.
//
// --control: the site is a Moodle on a real MySQL (see native-lib.mjs), not the bridge.
//
// A stage is pass, fail, partial (did less than the stage means, and says why), n/a or
// skipped. Nothing is "pass" that was not seen.

import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { blueprint, differences, elapsed, encode, hostSaid, launch, look, moodleFrame, newSite, open, parseArgs, phpLog, probe, reload, serveArtifacts, shellLog, storeNow, visit } from "./lib.mjs";
import { recipeFor } from "./recipes.mjs";

const options = parseArgs(process.argv.slice(2), { moodle: "5.3", arm: "arm", browser: "chromium" });
for (const key of ["base", "playground", "plugins", "artifacts", "out", "bridge-sha"]) {
  if (!options[key]) {
    process.stderr.write(`plugins.mjs: --${key} is required (see the head of the file)\n`);
    process.exit(2);
  }
}
const webRoot = Number(options.moodle) >= 5.1 ? "/www/moodle/public" : "/www/moodle";
// Plugin types that the host's installMoodlePlugin step does not know: unpacked in place.
const UNPACKED = { logstore: "admin/tool/log/store" };

const inventory = JSON.parse(readFileSync(options.plugins, "utf8"));
const all = [...inventory.cohort, ...inventory.additions, ...inventory.manualAdditions, ...inventory.prerequisites];
const byComponent = new Map(all.filter((r) => r.eligible).map((r) => [r.component, r]));
const groups = [
  ["ranked", inventory.cohort.filter((r) => r.eligible)],
  ["type coverage", inventory.additions],
  ["database coverage", inventory.manualAdditions],
];

mkdirSync(options.out, { recursive: true });
const file = join(options.out, `plugins-${options.arm}.json`);
const results = existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : { arm: options.arm, base: options.base, moodle: options.moodle, mode: options.control ? "native PHP on a MySQL server, no bridge" : "?db=mysql", bridgeSha256: options.control ? null : options["bridge-sha"], plugins: {} };
const save = () => writeFileSync(file, `${JSON.stringify(results, null, 1)}\n`);

// The plugin's third-party dependencies, the deepest first. A missing one is reported.
function prerequisites(row, seen = new Set()) {
  const list = [];
  for (const name of Object.keys(row.archive?.dependencies || {})) {
    const needed = byComponent.get(name);
    if (!needed || seen.has(name)) continue;
    seen.add(name);
    list.push(...prerequisites(needed, seen), needed);
  }
  return list;
}

const asStep = (row, artifacts) => {
  const [type, ...rest] = row.component.split("_");
  const name = rest.join("_");
  return { component: row.component, type, name, url: artifacts.url(row.download.file), dir: UNPACKED[type] };
};

class PhpError extends Error {
  constructor(answer) {
    const e = answer.error || {};
    super(e.message || answer.fatal?.message || (answer.raw ? `the probe answered: ${String(answer.raw).slice(0, 600)}` : `PHP ended the request by itself (exit) without an error; it had printed: ${String(answer.output || answer.printedBefore || "").replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").slice(0, 1200)}`));
    this.php = answer.error || answer.fatal || { raw: answer.raw };
  }
}

function classify(result, recipe) {
  const failed = result.stages.find((s) => s.status === "fail");
  const text = failed ? JSON.stringify(failed) : "";
  if (failed) {
    if (/^timeout/.test(failed.error || "")) return ["timeout", `${failed.stage}: ${failed.error}`];
    if (failed.php?.sql || /dml_|ddl_|Error (reading from|writing to) database|dmlwriteexception|dmlreadexception|ddlexecuteerror/.test(text)) return ["SQL incompatibility", `${failed.stage}: a statement failed`];
    if (/Call to undefined function|extension .* (is )?(required|not loaded|missing)|undefined constant (CURL|LDAP|SODIUM)/i.test(text)) return ["unsupported PHP-WASM extension", `${failed.stage}: ${failed.error}`];
    if (/Target closed|browser has been closed|page crashed|out of memory|Aborted\(/i.test(text)) return ["browser/runtime failure", `${failed.stage}: ${failed.error}`];
    if (recipe.external && ["operate", "list", "update"].includes(failed.stage)) return ["external-service dependency", `${failed.stage} failed, and the plugin needs: ${recipe.external}`];
    return ["baseline failure", `${failed.stage}: ${String(failed.error).slice(0, 300)}`];
  }
  if (recipe.external) return ["external-service dependency", `installed and enabled; its real work needs: ${recipe.external}`];
  const thin = result.stages.filter((s) => ["skipped", "partial"].includes(s.status));
  if (thin.length) return ["unverified", `not exercised: ${thin.map((s) => `${s.stage} (${s.reason || s.status})`).join("; ")}`];
  const notApplicable = result.stages.filter((s) => s.status === "n/a").map((s) => `${s.stage} (${s.reason})`);
  return ["verified pass", `every stage that applies was seen to pass${notApplicable.length ? `; not applicable: ${notApplicable.join("; ")}` : ""}`];
}

async function runPlugin(browser, artifacts, row, group) {
  const recipe = recipeFor(row);
  const [type, ...rest] = row.component.split("_");
  const name = rest.join("_");
  const needs = prerequisites(row);
  const missing = Object.keys(row.archive.dependencies || {}).filter((d) => !byComponent.has(d) && !existsInCore(d));
  const result = {
    component: row.component, name: row.name, type, group, rawRank: row.rawRank,
    version: row.artifactVersion, release: row.artifactRelease, sha256: row.download.sha256,
    prerequisites: needs.map((n) => `${n.component} ${n.artifactVersion}`),
    external: recipe.external || null,
    stages: [], sqlErrors: [], started: new Date().toISOString(),
  };
  const { context, page, log } = await newSite(browser, options.base, options.playground);
  const memo = {};
  let course = null;

  const php = async (code, args = {}) => {
    const answer = await probe(page, { do: "code", args: { ...args, code } });
    if (!answer.ok) throw new PhpError(answer);
    return answer.result;
  };
  const sql = async (list) => {
    const answer = await probe(page, { sql: list });
    if (!answer.ok) throw new PhpError(answer);
    const bad = answer.answers.find((a) => a?.error);
    if (bad) throw new PhpError({ error: bad.error });
    return answer.answers;
  };
  const toolkit = { row, name, type, page, memo, php, sql, get course() { return course; }, visit: (path, timeout) => visit(page, path, timeout), frame: () => moodleFrame(page), look: () => look(page) };
  const state = async (target = row) => {
    const answer = await probe(page, { do: "state", args: { component: target.component, tables: target.archive.tables } });
    if (!answer.ok) throw new PhpError(answer);
    return answer.state;
  };

  // Runs one stage and writes down what happened. Returns whether to go on.
  const stage = async (title, run) => {
    const from = Date.now();
    const entry = { stage: title, status: "pass" };
    try {
      Object.assign(entry, (await run()) || {});
    } catch (error) {
      entry.status = "fail";
      entry.error = String(error.message).slice(0, 3000);
      if (error.php) {
        entry.php = error.php;
        if (error.php.sql || /dml|ddl/.test(error.php.class || "")) result.sqlErrors.push({ stage: title, ...error.php });
      }
    }
    entry.seconds = elapsed(from);
    if (["fail", "partial"].includes(entry.status)) {
      // A timeout does not say what the page showed instead, nor which pages it had asked for.
      entry.pageThen = await Promise.race([look(page).then(async (seen) => ({ path: seen.path.replace(/sesskey=[A-Za-z0-9]+/g, "sesskey=…"), title: seen.title, text: seen.text.replace(/\s+/g, " ").slice(0, 600), ready: await moodleFrame(page).evaluate(() => [document.readyState, document.querySelectorAll("#id_name").length, globalThis.M?.util?.pending_js?.join(",")]) })), new Promise((done) => setTimeout(done, 40_000, "not read"))]).catch((problem) => `not read: ${String(problem.message).slice(0, 200)}`);
      entry.navigations = log.navigations.slice(-25);
      // What the host says of its PHP runtime: a crash and a restart are only there.
      entry.host = hostSaid(await shellLog(page)).slice(-25);
    }
    result.stages.push(entry);
    process.stderr.write(`  ${title}: ${entry.status}${entry.error ? ` — ${entry.error.split("\n")[0].slice(0, 160)}` : ""} (${entry.seconds}s)\n`);
    return entry.status !== "fail";
  };

  try {
    const steps = [...needs, row].map((r) => asStep(r, artifacts));
    // Files of Moodle's source that the bundle leaves out and a recipe needs (test helpers).
    const extra = (recipe.files || []).map((path) => {
      const served = `moodle-${path.replace(/\//g, "-")}`;
      artifacts.files.set(served, join(options.playground, ".cache/moodle", moodleBranch(), webRoot.endsWith("public") ? "public" : "", path));
      return [{ step: "mkdir", path: `${webRoot}/${path}`.replace(/\/[^/]+$/, "") }, { step: "writeFile", path: `${webRoot}/${path}`, data: { url: artifacts.url(served) } }];
    }).flat();
    const query = `moodle=${options.moodle}&db=mysql&blueprint=${encode(blueprint({ webRoot, probeUrl: artifacts.url("b8probe.php"), plugins: steps, steps: [...extra, ...(recipe.steps || []), ...(type === "theme" ? [{ step: "setTheme", name }] : [])] }))}`;

    let go = await stage("boot", async () => {
      await open(page, query, 900_000);
      const shell = await shellLog(page);
      const answer = await probe(page, { do: "identity" });
      if (!answer.ok) throw new PhpError(answer);
      const id = answer.identity;
      course = Number((await sql(["SELECT id FROM {course} WHERE shortname = 'SMOKE'"]))[0][0][0]);
      if (id.driver !== (options.control ? "mysqli_native_moodle_database" : "mysqli_sqlite_moodle_database")) throw new Error(`the site runs on ${id.driver}`);
      if (!options.control && id.library.installedSha256 !== options["bridge-sha"]) throw new Error(`the site runs the bridge ${id.library.installedSha256}, not ${options["bridge-sha"]}`);
      result.identity = { driver: id.driver, server: id.server, installedSha256: id.library?.installedSha256, engineFile: id.library?.engineFile, statementsAtBoot: id.library?.statements, sqlite: id.library?.sqlite, php: id.php, moodle: id.moodle.release };
      // "Provisioning check failed" is the host finding the database empty on a first boot.
      const complaints = shell.split(/\n(?=\[\d{4}-)/).filter((line) => /fail|crash|error|did not complete|could not/i.test(line) && !/Provisioning check failed|blueprint-perf/.test(line)).map((line) => line.replace(/^\[[^\]]+\]\s*/, "").slice(0, 500)).slice(0, 12);
      return { shellComplaints: complaints };
    });

    go = go && (await stage("install", async () => {
      // A type the host's step does not know was only unpacked: register and upgrade it now.
      for (const step of steps.filter((s) => s.dir)) {
        const answer = await probe(page, { do: "register", args: { component: step.component, dir: `${webRoot}/${step.dir}/${step.name}` } }, 900_000);
        if (!answer.ok) throw new PhpError(answer);
      }
      const detail = { via: steps.at(-1).dir ? "unzip step + upgrade through the probe (the host's installMoodlePlugin has no such plugin type)" : "installMoodlePlugin" };
      for (const target of [...needs, row]) {
        let now = await state(target);
        if (!now.version) {
          // The host's step keeps only the message. Ask Moodle again, for the whole error.
          const again = await probe(page, { do: "upgrade" }, 900_000);
          if (!again.ok) throw new PhpError(again);
          now = await state(target);
          detail.neededSecondUpgrade = true;
        }
        if (String(now.version).split(".")[0] !== String(target.archive.version).split(".")[0]) throw new Error(`${target.component}: the database has version ${now.version}, the archive ${target.archive.version}`);
        const absent = Object.entries(now.tables).filter(([, rows]) => rows === null).map(([table]) => table);
        if (absent.length) throw new Error(`${target.component}: tables of install.xml that do not exist: ${absent.join(", ")}`);
        if (target === row) Object.assign(detail, { version: now.version, tables: now.tables, needsUpgrade: now.needsUpgrade });
      }
      if (detail.needsUpgrade) throw new Error("Moodle still says that it needs upgrading");
      // The host's step leaves the plugin's settings without their defaults (in any database
      // mode); Moodle's own upgrade page sets them, and so does this, saying how many.
      for (const target of [...needs, row]) {
        const answer = await probe(page, { do: "defaults", args: { component: target.component } }, 600_000);
        if (!answer.ok) throw new PhpError(answer);
        if (target === row) detail.defaultSettingsTheHostLeftUnset = answer.settingsAfter - answer.settingsBefore;
      }
      return detail;
    }));

    go = go && (await stage("enable", async () => {
      const answer = await probe(page, { do: "enable", args: { component: row.component } });
      if (!answer.ok) throw new PhpError(answer);
      if (answer.enabled === false) throw new Error("the plugin stays disabled");
      return { enabled: answer.enabled === null ? "always on: its type cannot be disabled" : true };
    }));

    for (const title of ["operate", "list", "update"]) {
      go = go && (await stage(title, () => recipe[title](toolkit)));
    }

    go = go && (await stage("persist", async () => {
      const checks = recipe.check ? recipe.check(toolkit) : [];
      const before = { state: await state(), answers: checks.length ? await sql(checks) : [] };
      await storeNow(page);
      result.phpLog = await phpLog(page);
      await reload(page, 900_000);
      for (const step of steps.filter((s) => s.dir)) await probe(page, { do: "register", args: { component: step.component, dir: `${webRoot}/${step.dir}/${step.name}` } }, 900_000);
      // What the shell said of the second boot: the host puts the plugin's files back in it.
      const second = (await shellLog(page)).split(/\n(?=\[\d{4}-)/).filter((line) => /installMoodlePlugin|plugin/i.test(line) && /fail|error|could not|skipp/i.test(line) && !/blueprint-perf/.test(line)).map((line) => line.replace(/^\[[^\]]+\]\s*/, "").slice(0, 500)).slice(-6);
      const onDisk = await state();
      if (!onDisk.onDisk) throw new Error(`after the reload the host did not put the plugin's files back (its install step failed), so Moodle sees the plugin as missing. The shell said: ${JSON.stringify(second)}`);
      const after = { state: onDisk, answers: checks.length ? await sql(checks) : [] };
      // The host empties Moodle's stored hash of versions when it puts the plugin's files
      // back, so "needs upgrading" changes on a reload by the host's design: kept apart.
      const pending = { needsUpgradeAfterReload: after.state.needsUpgrade, versionsHashEmptyAfterReload: after.state.versionsHashEmpty };
      for (const side of [before, after]) {
        delete side.state.needsUpgrade;
        delete side.state.versionsHashEmpty;
      }
      const changed = differences(before, after);
      if (changed.length) throw new Error(`the database reads differently after the reload:\n${changed.slice(0, 30).join("\n")}`);
      if (String(after.state.diskVersion) !== String(after.state.version)) throw new Error(`after the reload the code is version ${after.state.diskVersion} and the database says ${after.state.version}`);
      if (recipe.after) await recipe.after(toolkit);
      const id = (await probe(page, { do: "identity" })).identity;
      return { rowsPerTable: after.state.tables, checked: checks.length, statementsAfterReload: id.library?.statements, ...pending };
    }));

    go && (await stage("uninstall", async () => {
      if (recipe.before) await recipe.before(toolkit);
      const answer = await probe(page, { do: "uninstall", args: { component: row.component } }, 900_000);
      if (!answer.ok) throw new PhpError(answer);
      if (!answer.canUninstall) return { status: "n/a", reason: "Moodle does not let this plugin be uninstalled" };
      const now = await state();
      const left = Object.entries(now.tables).filter(([, rows]) => rows !== null).map(([table]) => table);
      if (now.version || left.length) throw new Error(`after the uninstall: version ${now.version}, tables left: ${left.join(", ") || "none"}`);
      return {};
    }));
  } finally {
    result.phpLog = [...new Set([...(result.phpLog || []), ...(await phpLog(page))])];
    result.blockedRequests = [...log.blocked].slice(0, 40);
    result.answeredLocally = [...log.answeredLocally];
    result.consoleErrors = [...new Set(log.console)].slice(0, 20);
    result.pageErrors = [...new Set(log.pageErrors)].slice(0, 20);
    result.shellLogTail = (await shellLog(page).catch(() => "")).slice(-1500);
    await context.close().catch(() => {});
  }
  result.missingDependencies = missing;
  [result.classification, result.classificationBasis] = missing.length ? ["unavailable dependency", `not in the directory: ${missing.join(", ")}`] : classify(result, recipe);
  result.seconds = result.stages.reduce((sum, s) => sum + s.seconds, 0);
  return result;
}

const moodleBranch = () => `MOODLE_${options.moodle.replace(".", "0")}_STABLE`;
// A dependency that is a component of Moodle itself is in the source tree of the bundle.
function existsInCore(component) {
  const [type, ...rest] = component.split("_");
  const dirs = { mod: "mod", block: "blocks", qtype: "question/type", qbehaviour: "question/behaviour", qbank: "question/bank", filter: "filter", theme: "theme", tool: "admin/tool", auth: "auth", enrol: "enrol", local: "local", report: "report" };
  const root = join(options.playground, ".cache/moodle", moodleBranch(), webRoot.endsWith("public") ? "public" : "");
  return dirs[type] ? existsSync(join(root, dirs[type], rest.join("_"), "version.php")) : true;
}

const only = options.only ? String(options.only).split(",") : null;
const artifacts = await serveArtifacts(options.artifacts);
const { browser, version, rules } = await launch(options.playground, { headless: !options.headed, browser: options.browser });
results.browser = `${options.browser} ${version}`;
results.network = options.browser === "chromium" ? `--host-resolver-rules=${rules}` : "every host but loopback goes to a proxy that is not there";
try {
  for (const [group, rows] of groups) {
    for (const row of rows) {
      if (only && !only.includes(row.component)) continue;
      if (results.plugins[row.component] && !options.redo && !only) continue;
      process.stderr.write(`${row.component} ${row.artifactRelease}\n`);
      if (row.download?.status?.startsWith("download unavailable")) {
        results.plugins[row.component] = { component: row.component, group, stages: [], classification: "skipped", classificationBasis: row.download.status };
      } else {
        try {
          results.plugins[row.component] = await runPlugin(browser, artifacts, row, group);
        } catch (error) {
          results.plugins[row.component] = { component: row.component, group, stages: [], classification: "browser/runtime failure", classificationBasis: String(error.message).slice(0, 600) };
        }
      }
      process.stderr.write(`  => ${results.plugins[row.component].classification}\n`);
      save();
    }
  }
} finally {
  await browser.close();
  artifacts.close();
}
const counts = {};
for (const plugin of Object.values(results.plugins)) counts[plugin.classification] = (counts[plugin.classification] || 0) + 1;
results.counts = counts;
results.finished = new Date().toISOString();
save();
process.stdout.write(`${JSON.stringify(counts)}\n`);
// A connection that the browser left open must not keep the process alive.
process.exit(0);
