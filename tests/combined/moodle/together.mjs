#!/usr/bin/env node
// Several plugins together on one Playground site in the MySQL dialect mode (?db=mysql), and
// the site closed and opened again: the whole browser ends, and another one starts on the
// same profile, as when a person comes back another day.
//
//   node together.mjs --base http://127.0.0.1:8186 --arm final --playground <checkout> \
//        --bridge-sha <checksum> --plugins plugins.json --artifacts <dir> --out <dir> \
//        [--browser chromium|firefox|webkit] [--set report_coursesize,tool_trigger,...] \
//        [--reload-every <number of plugins>] [--open-files]
//
// The recipes are those of plugins.mjs, one plugin after another on the same site. Then one
// of them is uninstalled, and the others must read the same. Writes <out>/together-<arm>.json.

import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { blueprint, differences, elapsed, encode, hostSaid, launch, look, moodleFrame, newSite, open, parseArgs, phpLog, probe, reload, serveArtifacts, shellLog, storeNow, visit, watchOpenFiles } from "./lib.mjs";
import { recipeFor } from "./recipes.mjs";

// report_coursesize first: its recipe knows how many bytes the course has.
const SET = "report_coursesize,tool_trigger,block_xp,mod_customcert,mod_questionnaire,mod_checklist,mod_moodleoverflow,block_completion_progress";
const options = parseArgs(process.argv.slice(2), { moodle: "5.3", arm: "arm", browser: "chromium", set: SET });
for (const key of ["base", "playground", "plugins", "artifacts", "out", "bridge-sha"]) {
  if (!options[key]) {
    process.stderr.write(`together.mjs: --${key} is required (see the head of the file)\n`);
    process.exit(2);
  }
}
const webRoot = Number(options.moodle) >= 5.1 ? "/www/moodle/public" : "/www/moodle";
const inventory = JSON.parse(readFileSync(options.plugins, "utf8"));
const known = new Map([...inventory.cohort, ...inventory.additions, ...inventory.manualAdditions, ...inventory.prerequisites].filter((r) => r.eligible).map((r) => [r.component, r]));
const rows = String(options.set).split(",").map((name) => known.get(name) ?? (() => { throw new Error(`not in the plugin list: ${name}`); })());
mkdirSync(options.out, { recursive: true });
const result = { arm: options.arm, base: options.base, moodle: options.moodle, bridgeSha256: options["bridge-sha"], browser: options.browser, set: rows.map((r) => `${r.component} ${r.artifactVersion}`), stages: [], sqlErrors: [], restarts: [], phpLog: [], started: new Date().toISOString() };
const save = () => writeFileSync(join(options.out, `together-${options.arm}.json`), `${JSON.stringify(result, null, 1)}\n`);
const must = (condition, message) => {
  if (!condition) throw new Error(message);
};
class PhpError extends Error {
  constructor(answer) {
    super(answer.error?.message || answer.fatal?.message || `the probe answered: ${JSON.stringify(answer).slice(0, 800)}`);
    this.php = answer.error || answer.fatal || { raw: answer.raw };
  }
}

const artifacts = await serveArtifacts(options.artifacts);
const profile = mkdtempSync(join(options.out, "profile-"));
const query = (() => {
  const plugins = rows.map((row) => {
    const [type, ...rest] = row.component.split("_");
    return { type, name: rest.join("_"), url: artifacts.url(row.download.file) };
  });
  // The scope is in the address, as in the link that the host gives to come back to a site.
  return `moodle=${options.moodle}&db=mysql&scope=b8-together&blueprint=${encode(blueprint({ webRoot, probeUrl: artifacts.url("b8probe.php"), plugins }))}`;
})();
let site;
let course;
const start = async () => {
  const { browser } = await launch(options.playground, { browser: options.browser, profile });
  site = await newSite(browser, options.base, options.playground);
  if (options["open-files"]) site.openFiles = await watchOpenFiles(site.context, site.page, options.playground);
  site.requests = 0;
  site.page.on("request", (request) => /\/playground\/[^/]+\/[^/]+\//.test(request.url()) && site.requests++);
  await open(site.page, query, 900_000);
};
const ask = async (body, timeout) => {
  const answer = await probe(site.page, body, timeout);
  if (!answer.ok) throw new PhpError(answer);
  return answer;
};
const sql = async (list) => {
  const { answers } = await ask({ sql: list });
  const bad = answers.find((a) => a?.error);
  if (bad) throw new PhpError({ error: bad.error });
  return answers;
};
const kits = new Map(rows.map((row) => {
  const [type, ...rest] = row.component.split("_");
  return [row, { row, type, name: rest.join("_"), memo: {}, get page() { return site.page; }, get course() { return course; }, sql, php: async (code, args = {}) => (await ask({ do: "code", args: { ...args, code } })).result, visit: (path, timeout) => visit(site.page, path, timeout), frame: () => moodleFrame(site.page), look: () => look(site.page) }];
}));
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
  // A restart of PHP can hide in a stage that passes: the host repeats the request on the new one.
  for (const line of hostSaid(await shellLog(site?.page).catch(() => ""))) if (/\[runtime\] restart/.test(line) && !result.restarts.some((one) => one.line === line)) result.restarts.push({ stage: title, afterRequests: site.requests, line });
  entry.requestsUntilHere = site?.requests;
  const files = await site?.openFiles?.().catch(() => null);
  if (files) entry.openFiles = { all: files.length, ofTheRequests: files.filter((path) => /^\/request\/std(out|err)$/.test(path)).length, others: [...new Set(files.filter((path) => !/^\/request\/std(out|err)$/.test(path)))].slice(0, 20) };
  if (["fail", "partial"].includes(entry.status)) {
    // A timeout does not say what the page showed instead, nor which pages it had asked for.
    entry.pageThen = await Promise.race([look(site.page).then(async (seen) => ({ path: seen.path.replace(/sesskey=[A-Za-z0-9]+/g, "sesskey=…"), title: seen.title, text: seen.text.replace(/\s+/g, " ").slice(0, 600), ready: await moodleFrame(site.page).evaluate(() => [document.readyState, document.querySelectorAll("#id_name").length, globalThis.M?.util?.pending_js?.join(",")]) })), new Promise((done) => setTimeout(done, 40_000, "not read"))]).catch((problem) => `not read: ${String(problem.message).slice(0, 200)}`);
    entry.navigations = site.log.navigations.slice(-25);
    // What the host says of its PHP runtime: a crash and a restart are only there.
    entry.host = hostSaid(await shellLog(site.page)).slice(-25);
  }
  result.stages.push(entry);
  save();
  process.stderr.write(`  ${title}: ${entry.status}${entry.error ? ` — ${entry.error.split("\n")[0].slice(0, 200)}` : ""} (${entry.seconds}s)\n`);
  return entry.status !== "fail";
};
// What the database says of these plugins: versions, tables with their rows and columns, and
// the statements of their recipes.
const reading = async (of) => {
  const out = {};
  for (const row of of) {
    const { state } = await ask({ do: "state", args: { component: row.component, tables: row.archive.tables } });
    delete state.needsUpgrade;
    delete state.versionsHashEmpty;
    const recipe = recipeFor(row);
    const checks = recipe.check ? recipe.check(kits.get(row)) : [];
    out[row.component] = { state, answers: checks.length ? await sql(checks) : [] };
  }
  return out;
};
const logs = async () => {
  result.phpLog = [...new Set([...result.phpLog, ...(await phpLog(site.page))])];
};

try {
  let go = await stage("boot", async () => {
    await start();
    const { identity } = await ask({ do: "identity" });
    must(identity.driver === "mysqli_sqlite_moodle_database", `the site runs on ${identity.driver}`);
    must(identity.library.installedSha256 === options["bridge-sha"], `the site runs the bridge ${identity.library.installedSha256}`);
    course = Number((await sql(["SELECT id FROM {course} WHERE shortname = 'SMOKE'"]))[0][0][0]);
    return { installedSha256: identity.library.installedSha256, userAgent: await site.page.evaluate(() => navigator.userAgent) };
  });
  go = go && (await stage("install", async () => {
    const tables = {};
    for (const row of rows) {
      const { state } = await ask({ do: "state", args: { component: row.component, tables: row.archive.tables } });
      must(String(state.version).split(".")[0] === String(row.archive.version).split(".")[0], `${row.component}: the database has version ${state.version}, the archive ${row.archive.version}`);
      const absent = Object.entries(state.tables).filter(([, count]) => count === null).map(([table]) => table);
      must(!absent.length, `${row.component}: tables that do not exist: ${absent.join(", ")}`);
      Object.assign(tables, state.tables);
    }
    await ask({ do: "defaults", args: {} }, 600_000);
    for (const row of rows) must((await ask({ do: "enable", args: { component: row.component } })).enabled !== false, `${row.component} stays disabled`);
    return { tables: Object.keys(tables).length };
  }));
  if (go) {
    for (const [number, row] of rows.entries()) {
      const recipe = recipeFor(row);
      let on = true;
      // The PHP-WASM of the host leaves two files open at each request (/request/stdout and
      // /request/stderr, see open-files.mjs) and has 4096: after some 2000 requests it crashes,
      // on any library. With --reload-every 3, the page is loaded again after each three plugins.
      if (options["reload-every"] && number > 0 && number % Number(options["reload-every"]) === 0) {
        await stage(`page loaded again before ${row.component}`, async () => {
          await storeNow(site.page);
          await logs();
          await reload(site.page, 900_000);
          site.requests = 0;
        });
      }
      for (const title of ["operate", "list", "update"]) on = on && (await stage(`${row.component} ${title}`, () => recipe[title](kits.get(row))));
    }
    const kept = await stage("closed and opened again", async () => {
      const before = await reading(rows);
      await storeNow(site.page);
      await logs();
      const old = site.page;
      await site.context.close();
      must(old.isClosed(), "the browser is still open");
      await start();
      const after = await reading(rows);
      const changed = differences(before, after);
      must(!changed.length, `the database reads differently in the new browser:\n${changed.slice(0, 30).join("\n")}`);
      for (const row of rows) await recipeFor(row).after?.(kits.get(row));
      const restored = /Install snapshot loaded/.test(await shellLog(site.page));
      return { plugins: rows.length, tablesCompared: Object.values(after).reduce((sum, one) => sum + Object.keys(one.state.tables).length, 0), statementsCompared: Object.values(after).reduce((sum, one) => sum + one.answers.length, 0), rows: Object.assign({}, ...Object.values(after).map((one) => one.state.tables)), snapshotLoadedAgain: restored };
    });
    const gone = rows.find((row) => row.component === "mod_checklist") ?? rows.at(-1);
    kept && (await stage(`${gone.component} uninstalled, the others stay`, async () => {
      const rest = rows.filter((row) => row !== gone);
      const before = await reading(rest);
      const answer = await ask({ do: "uninstall", args: { component: gone.component } }, 900_000);
      must(answer.canUninstall, "Moodle does not let it be uninstalled");
      const { state } = await ask({ do: "state", args: { component: gone.component, tables: gone.archive.tables } });
      const left = Object.entries(state.tables).filter(([, count]) => count !== null).map(([table]) => table);
      must(!state.version && !left.length, `after the uninstall: version ${state.version}, tables left: ${left.join(", ") || "none"}`);
      // One module less in the course is what an uninstall means; every other difference counts.
      const changed = differences(before, await reading(rest)).filter((line) => !/^\/mod_\w+\/answers\/1\//.test(line));
      must(!changed.length, `the other plugins read differently: ${changed.slice(0, 20).join("\n")}`);
      return { othersCompared: rest.length };
    }));
  }
} finally {
  await logs().catch(() => {});
  result.runtimeOfTheHost = hostSaid(await shellLog(site.page).catch(() => ""));
  result.blockedRequests = [...(site?.log.blocked ?? [])].slice(0, 40);
  result.answeredLocally = [...(site?.log.answeredLocally ?? [])];
  result.finished = new Date().toISOString();
  save();
  await site?.context.close().catch(() => {});
  artifacts.close();
  rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 500 });
}
const counts = Object.groupBy(result.stages, (s) => s.status);
process.stdout.write(`${options.browser}: ${Object.entries(counts).map(([k, v]) => `${k}=${v.length}`).join(" ")}; SQL errors ${result.sqlErrors.length}\n`);
process.exit(0);
