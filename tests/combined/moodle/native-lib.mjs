// The control: what lib.mjs offers to core-flows.mjs and plugins.mjs, on a Moodle of the
// same commit that runs in this machine's PHP on a real MySQL server, without the
// Playground and without the bridge. The flows, their checks, probe.php and the plugin
// archives are the same files:
//
//   node --import ./native-hook.mjs core-flows.mjs --control --base http://127.0.0.1:8189 ...
//
// Environment (all required):
//   B8_NATIVE_TREE   A pristine Moodle source with "composer install --no-dev" run in it.
//                    It gets a config.php, probe.php and the plugins of each site. To make
//                    one: git init, fetch --depth 1 the commit of MOODLE_REFS (run-arm.sh)
//                    from github.com/moodle/moodle, check it out, then Composer.
//   B8_NATIVE_DATA   A directory for its data root and PHP's log: emptied for each site.
//   B8_NATIVE_HOST   The checkout of the Playground: its own PHP for the blueprint steps
//                    (users, course, enrolments, module) runs here too.
//   B8_NATIVE_DB     A database of this run only: DROPPED and made again for each site, and
//                    dropped at the end. On B8_MYSQL_HOST, _PORT, _USER, _PASS.
//   PHP_BIN          PHP 8.3 (default: php).
//   B8_NATIVE_BACKEND   "mysql" (default), or "bridge": the same native site on the bridge,
//                    from a tree that the Playground's build has patched. Then no server is
//                    asked, --control is not given, and B8_NATIVE_TRACE names the file that
//                    an instrumented copy of the bridge writes, emptied for each site.
//
// "A site" is that one tree and that one database, made again: one site at a time.

import { execFile, spawn } from "node:child_process";
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { pathToFileURL } from "node:url";
import { promisify } from "node:util";
import * as lib from "./lib.mjs";

export { blueprint, differences, elapsed, encode, here, launch, parseArgs, serveArtifacts, sleep, traceRequests, USERS } from "./lib.mjs";

const run = promisify(execFile);
const env = (name) => {
  if (!process.env[name]) throw new Error(`native-lib.mjs: ${name} is not set`);
  return process.env[name];
};
const TREE = env("B8_NATIVE_TREE");
const DATA = env("B8_NATIVE_DATA");
const HOST = env("B8_NATIVE_HOST");
const DB = env("B8_NATIVE_DB");
const BRIDGE = (process.env.B8_NATIVE_BACKEND || "mysql") === "bridge";
const TRACE = process.env.B8_NATIVE_TRACE || null;
if (!/^b8_\w+$/.test(DB)) throw new Error(`native-lib.mjs: ${DB} is not a database of these runs (b8_…): it would be dropped`);
if (!/\/scratch\//.test(TREE) || !/\/scratch\//.test(DATA)) throw new Error("native-lib.mjs: the tree and the data must be under a scratch directory: both are emptied");
const PHP = process.env.PHP_BIN || "php";
const LOG = join(DATA, "php-errors.log");
const INI = ["max_input_vars=5000", "memory_limit=512M", "display_errors=1", "log_errors=1", `error_log=${LOG}`, "html_errors=0", "error_reporting=32759", "date.timezone=UTC", "post_max_size=64M", "upload_max_filesize=64M"].flatMap((line) => ["-d", line]);
// What an earlier run left in the tree (its plugins, config.php, the probe) is not of this
// one. A tree that the Playground's build has patched is left alone: its patches are not
// in Git either.
if (!BRIDGE) await run("git", ["clean", "-fdxq", "-e", "/vendor"], { cwd: TREE });
const helpers = await import(pathToFileURL(join(HOST, "src/blueprint/php/helpers.js")).href);

const php = async (args, options = {}) => {
  try {
    return (await run(PHP, [...INI, ...args], { cwd: TREE, maxBuffer: 1 << 28, ...options })).stdout;
  } catch (error) {
    throw new Error(`PHP ended with ${error.code}: ${String(error.stdout).slice(-1500)} ${String(error.stderr).slice(-1500)}`);
  }
};
// PHP of the host's blueprint steps, which names its own root; its answer is JSON.
async function hostPhp(code) {
  const file = join(DATA, "step.php");
  writeFileSync(file, code.replaceAll("/www/moodle/config.php", join(TREE, "config.php")));
  const said = await php([file]);
  if (!/"ok":true/.test(said) || /"ok":false/.test(said)) throw new Error(`a blueprint step failed: ${said.slice(0, 1500)}`);
  return said;
}
const mysql = (sql) => php(["-r", `mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); $m = new mysqli(getenv("B8_MYSQL_HOST"), getenv("B8_MYSQL_USER"), getenv("B8_MYSQL_PASS"), "", (int) getenv("B8_MYSQL_PORT")); foreach (json_decode($argv[1]) as $q) { $m->query($q); }`, JSON.stringify(sql)]);

let server = null;
let base = null;
let said = "";
const plugins = [];
const say = (line) => { said += `[native] ${line}\n`; };

function config() {
  const q = (value) => `'${String(value).replaceAll("\\", "\\\\").replaceAll("'", "\\'")}'`;
  return `<?php
unset($CFG);
global $CFG;
$CFG = new stdClass();
$CFG->dbtype = 'mysqli';
$CFG->dblibrary = ${q(BRIDGE ? "sqlite" : "native")};
$CFG->dbhost = ${q(BRIDGE ? "localhost" : env("B8_MYSQL_HOST"))};
$CFG->dbname = ${q(DB)};
$CFG->dbuser = ${q(BRIDGE ? "" : env("B8_MYSQL_USER"))};
$CFG->dbpass = ${q(BRIDGE ? "" : env("B8_MYSQL_PASS"))};
$CFG->prefix = 'mdl_';
$CFG->dboptions = ${BRIDGE ? `['file' => ${q(join(DATA, "site.mysql.sq3.php"))}]` : `['dbport' => ${Number(env("B8_MYSQL_PORT"))}, 'dbcollation' => 'utf8mb4_unicode_ci']`};
$CFG->wwwroot = ${q(base)};
$CFG->dataroot = ${q(join(DATA, "moodledata"))};
$CFG->admin = 'admin';
$CFG->directorypermissions = 0777;
// As the Playground's configuration has them.
$CFG->disableupdatenotifications = true;
$CFG->updateautocheck = false;
$CFG->debug = 32767;
$CFG->debugdisplay = 1;
$CFG->slasharguments = 1;
$CFG->yuicomboloading = false;
$CFG->noemailever = true;
// Nothing leaves the machine: Moodle's own requests go to a proxy that is not there.
$CFG->proxyhost = '127.0.0.1';
$CFG->proxyport = 9;
$CFG->proxybypass = '127.0.0.1, localhost';
require_once(__DIR__ . '/lib/setup.php');
`;
}

// The host's own "post-install defaults", taken from the script that makes its snapshot.
function postInstall() {
  const script = readFileSync(join(HOST, "scripts/generate-install-snapshot.sh"), "utf8");
  const block = /-r "\n(define\('CLI_SCRIPT', true\);\n[\s\S]*?\/\/ Post-install defaults[\s\S]*?)\n" 2>&1/.exec(script)?.[1];
  if (!block) throw new Error("the host's post-install defaults were not found in generate-install-snapshot.sh");
  // As the shell gives it to PHP: inside double quotes, \\$ is $ and \\\\ is \\.
  return `<?php\n${block.replace(/\\([$\\"`])/g, "$1").replaceAll("$SOURCE_DIR", TREE)}`;
}

async function startServer() {
  if (server) return;
  const { port, hostname } = new URL(base);
  if (hostname !== "127.0.0.1") throw new Error("the control is served on 127.0.0.1 only");
  if (await fetch(base).then(() => true, () => false)) throw new Error(`something already answers on ${base}`);
  server = spawn(PHP, [...INI, "-S", `127.0.0.1:${port}`, "-t", join(TREE, "public")], { cwd: join(TREE, "public"), env: { ...process.env, ...(BRIDGE ? {} : { PHP_CLI_SERVER_WORKERS: "4" }) }, stdio: "ignore", detached: true });
  process.stderr.write(`  native server: pid ${server.pid}\n`);
  const stop = () => { try { process.kill(-server.pid, "SIGTERM"); } catch { /* it is gone */ } };
  process.on("exit", stop);
  for (const signal of ["SIGINT", "SIGTERM"]) process.on(signal, () => process.exit(1));
  for (let i = 0; i < 100; i++) {
    if (await fetch(`${base}/b8up.txt`).then((r) => r.ok, () => false)) return;
    await lib.sleep(100);
  }
  throw new Error("the native server did not start");
}

const TYPES = { mod: "mod", block: "blocks", local: "local", theme: "theme", auth: "auth", enrol: "enrol", filter: "filter", report: "report", tool: "admin/tool", qtype: "question/type", qbehaviour: "question/behaviour", qbank: "question/bank" };
// The archive's files in the plugin's place, instead of those that were there.
async function putPlugin(step) {
  const zip = join(DATA, "plugin.zip");
  const bytes = Buffer.from(await (await fetch(step.url)).arrayBuffer());
  const target = join(TREE, "public", TYPES[step.pluginType], step.pluginName);
  if (existsSync(target) && !plugins.some((p) => p.target === target)) throw new Error(`${target} is part of Moodle`);
  const same = plugins.find((p) => p.target === target)?.bytes?.equals(bytes);
  if (same) return false;
  writeFileSync(zip, bytes);
  rmSync(target, { recursive: true, force: true });
  await php(["-r", `$z = new ZipArchive(); if ($z->open($argv[1]) !== true) { exit(3); } $top = strtok($z->getNameIndex(0), '/'); $tmp = $argv[2] . '.b8tmp'; $z->extractTo($tmp); rename("$tmp/$top", $argv[2]); rmdir($tmp);`, zip, target]);
  const known = plugins.find((p) => p.target === target);
  if (known) known.bytes = bytes;
  else plugins.push({ target, step, bytes });
  return true;
}

const UPGRADE = `<?php define('CLI_SCRIPT', true); require('/www/moodle/config.php');
require_once($CFG->libdir . '/upgradelib.php'); require_once($CFG->libdir . '/clilib.php'); require_once($CFG->libdir . '/adminlib.php');
core_component::reset(); purge_all_caches(); set_config('allversionshash', '');
try { upgrade_noncore(true); echo json_encode(['ok' => true]); } catch (Throwable $e) { echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'debug' => $e->debuginfo ?? null]); }`;

// The steps of lib.mjs's blueprint, each as the host does it.
async function apply(step) {
  switch (step.step) {
    case "installMoodle":
    case "login":
      return;
    case "createUsers": return hostPhp(helpers.phpCreateUsers(step.users));
    case "createCourse": return hostPhp(helpers.phpCreateCourse(step));
    case "enrolUsers": return hostPhp(helpers.phpEnrolUsers(step.enrolments));
    case "setConfig": return hostPhp(helpers.phpSetConfig(step.name, step.value, step.plugin));
    case "addModule": return hostPhp(helpers.phpAddModule(step, []));
    case "writeFile": {
      if (!step.path.startsWith("/www/moodle/")) throw new Error(`writeFile outside the site: ${step.path}`);
      const target = join(TREE, step.path.slice("/www/moodle/".length));
      return writeFileSync(target, Buffer.from(await (await fetch(step.data.url)).arrayBuffer()));
    }
    case "installMoodlePlugin":
      await putPlugin(step);
      return hostPhp(UPGRADE);
    default:
      throw new Error(`the control has no step "${step.step}"`);
  }
}

export async function newSite(browser, address) {
  base = address.replace(/\/$/, "");
  const context = await browser.newContext({ baseURL: base, viewport: { width: 1366, height: 900 } });
  const log = { blocked: new Set(), answeredLocally: new Set(), console: [], pageErrors: [] };
  context.on("request", (request) => {
    const url = request.url();
    if (/^(https?|wss?):/.test(url) && !url.startsWith(`${base}/`)) log.blocked.add(url.split("?")[0]);
  });
  const page = await context.newPage();
  page.on("console", (message) => message.type() === "error" && log.console.push(message.text().slice(0, 500)));
  page.on("pageerror", (error) => log.pageErrors.push(String(error.message).slice(0, 500)));
  return { context, page, log };
}

export async function open(page, query) {
  const plan = JSON.parse(Buffer.from(new URLSearchParams(query).get("blueprint"), "base64url").toString("utf8"));
  said = "";
  for (const { target } of plugins.splice(0)) rmSync(target, { recursive: true, force: true });
  // The last page of the site before may still be writing its cache.
  rmSync(DATA, { recursive: true, force: true, maxRetries: 20, retryDelay: 250 });
  mkdirSync(join(DATA, "moodledata"), { recursive: true });
  // On the bridge a request at a time (the Playground's driver locks the file), as in the browser.
  if (TRACE) for (const file of [TRACE, `${TRACE}.step`]) rmSync(file, { force: true });
  if (!BRIDGE) await mysql([`DROP DATABASE IF EXISTS ${DB}`, `CREATE DATABASE ${DB} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`]);
  writeFileSync(join(TREE, "config.php"), config());
  writeFileSync(join(TREE, "public/b8up.txt"), "up");
  const install = await php([join(TREE, "admin/cli/install_database.php"), "--agree-license", "--adminuser=admin", "--adminpass=password", "--adminemail=admin@example.com", "--fullname=Moodle Playground", "--shortname=Playground"]);
  say(install.trim().split("\n").at(-1));
  writeFileSync(join(DATA, "post.php"), postInstall());
  say((await php([join(DATA, "post.php")])).trim().split("\n").join("; "));
  // As the host's snapshot: without the two tasks that move questions of an older Moodle,
  // and with the rest of the queue done (the themes' style sheets are one of them).
  await hostPhp(`<?php define('CLI_SCRIPT', true); require('/www/moodle/config.php'); foreach (['transfer_question_categories', 'transfer_questions'] as $task) { $DB->delete_records('task_adhoc', ['classname' => "\\\\mod_qbank\\\\task\\\\$task"]); } echo json_encode(['ok' => true]);`);
  await php([join(TREE, "admin/cli/adhoc_task.php"), "--execute", "--force", "--ignorelimits"]);
  await startServer();
  for (const step of plan.steps) await apply(step);
  // The host opens the site with the administrator logged in: through the form here.
  await page.goto(`${base}/login/index.php`, { waitUntil: "load" });
  await page.locator(".toggle-sensitive-wrapper #password").waitFor({ timeout: 15_000 }).catch(() => {});
  await page.locator("#username").fill("admin");
  await page.locator("#password").fill("password");
  await Promise.all([page.waitForNavigation({ waitUntil: "load" }), page.locator("#loginbtn").click()]);
  await page.goto(base + (plan.landingPage || "/"), { waitUntil: "load" });
  await ready(page);
}

export async function ready(page) {
  await page.locator("main, [role='main'], #page-content").first().waitFor({ state: "attached", timeout: 60_000 });
}

export const moodleFrame = (page) => page.mainFrame();
export const shellLog = async () => said;
// Nothing is kept in the browser: MySQL has it already.
export const storeNow = async () => {};

// What a reload is in the Playground, where it can be compared: the page is opened again,
// and an archive that has changed since the plugin was installed puts its code in place,
// for the administrator to upgrade.
export async function reload(page) {
  let changed = false;
  for (const { step } of [...plugins]) changed = (await putPlugin(step)) || changed;
  if (changed) {
    await hostPhp(`<?php define('CLI_SCRIPT', true); require('/www/moodle/config.php'); core_component::reset(); cache_helper::purge_all(); set_config('allversionshash', ''); echo json_encode(['ok' => true]);`);
    say("the code of a plugin is newer than the installed version now");
  }
  await page.reload({ waitUntil: "load" });
  await ready(page);
}

export async function probe(page, body = {}, timeout = 300_000) {
  const response = await fetch(`${base}/b8probe.php`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body), signal: AbortSignal.timeout(timeout) });
  const text = await response.text();
  const at = text.lastIndexOf("@@B8@@");
  if (at < 0) return { ok: false, raw: `no answer from the probe: HTTP ${response.status}\n${text.slice(0, 4000)}` };
  const answer = JSON.parse(text.slice(at + 6));
  const before = text.slice(0, at).trim();
  if (before) answer.printedBefore = before.slice(0, 2000);
  if (answer.traceRequest) lib.traceRequests.add(answer.traceRequest);
  return answer;
}

// As the one of lib.mjs, but the file is on this disk: no request is needed to read it.
export function traceReader() {
  const state = { seen: 0, lines: [] };
  return {
    lines: state.lines,
    async read(step) {
      const bytes = readFileSync(TRACE);
      // Whole lines only: the next call takes the rest.
      const end = bytes.lastIndexOf(10) + 1;
      for (const line of bytes.subarray(state.seen, end).toString("utf8").split("\n")) if (line) state.lines.push(line);
      state.seen = end;
      if (step !== undefined) writeFileSync(`${TRACE}.step`, step);
      return TRACE;
    },
  };
}

export async function phpLog() {
  if (!existsSync(LOG)) return [];
  return [...new Set(readFileSync(LOG, "utf8").split("\n").map((line) => line.replace(/^\[[^\]]+\] /, "").slice(0, 1500)).filter((line) => /exception|error|fatal|data too long|truncated|out of range/i.test(line)))].slice(-60);
}

export async function visit(page, path, timeout = 180_000) {
  for (let attempt = 1; ; attempt++) {
    try {
      await page.waitForLoadState("load", { timeout: 30_000 }).catch(() => {});
      await page.goto(base + path, { waitUntil: "load", timeout });
      return look(page);
    } catch (error) {
      if (attempt >= 4 || !/ERR_ABORTED|interrupted by another navigation|frame was detached/i.test(String(error.message))) throw error;
      await lib.sleep(1500);
    }
  }
}

export async function look(page) {
  await page.waitForLoadState("load").catch(() => {});
  const text = await page.locator("body").innerText({ timeout: 30_000 }).catch(() => "");
  const failed = lib.FAILURE.exec(text);
  return {
    path: page.url().replace(base, ""),
    title: await page.title().catch(() => ""),
    text,
    failure: failed ? text.slice(Math.max(0, failed.index - 200), failed.index + 2500) : null,
    notices: [...new Set(text.match(lib.NOTICE) || [])].slice(0, 20),
  };
}
