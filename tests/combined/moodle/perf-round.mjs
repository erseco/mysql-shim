#!/usr/bin/env node
// One performance round of Moodle in the Moodle Playground, on one built arm:
//
//   node perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json>
//
// It starts the arm's own server (http-server, from the arm's node_modules) on
// 127.0.0.1:<port>, runs the flow list once in a new browser context with an empty
// profile, in the MySQL dialect mode (?db=mysql), stops the server and exits: 0 when the
// round was measured (a flow that failed in Moodle is a result), 1 when the harness itself
// broke.
//
//   cold-start     from the navigation to Moodle's first page, on a site that is new
//   course         a course, through Moodle's form, until its page shows
//   quiz-attempt   a student logs in, attempts a quiz of one question and submits it
//   reload         the same site again, from the database that the browser kept
//
// A time is taken with performance.now() around the calls that do the flow, from its first
// action to the state it waits for, which is looked for every 16 ms. What prepares a flow
// (a user, the quiz) and what reads the database back to say whether the flow did its work
// are outside its time.
//
// More, which the contract of a round does not ask for:
//
//   --files       no round: print what of the arm a round needs (perf-files.txt), with sizes.
//   --requested   keep in the result what the browser asked the arm's server for.
//
// On an arm built from a copy of the bridge that its tests/workload/instrument.php
// instrumented (never an arm that is timed), `statements` is the number of statements of
// the round, and --trace <file> keeps them.
//
// It needs Node, the `playwright` package, the files next to it and the arm. PERF.md says more.

import { spawn } from "node:child_process";
import { existsSync, mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { encode, here, launch, moodleFrame, newSite, parseArgs, probe, serveArtifacts, shellLog, sleep, storeNow, traceReader, traceRequests } from "./lib.mjs";

const options = parseArgs(process.argv.slice(2), { browser: "chromium" });
if (!options.arm || (!options.files && (!options.port || !options.out))) {
  console.error("usage: perf-round.mjs --arm <built arm directory> --port <port> --browser chromium|firefox|webkit --out <file.json> [--requested] [--trace <file>]\n       perf-round.mjs --arm <built arm directory> --files");
  process.exit(1);
}
const arm = resolve(String(options.arm));
const browserName = String(options.browser);
const BRANCH = "MOODLE_503_STABLE";
const WEB_ROOT = "/www/moodle/public";
const firstLine = (error) => String(error?.message ?? error).split("\n")[0].slice(0, 600);
const rounded = (ms) => Math.round(ms * 10) / 10;

// ---- what of the arm a round needs ------------------------------------------------------
// perf-files.txt, next to this file: paths relative to the arm, a directory ends with "/".
const LIST = readFileSync(here("./perf-files.txt"), "utf8").split("\n").map((line) => line.trim()).filter((line) => line && !line.startsWith("#"));
function bytesOf(path) {
  if (!existsSync(path)) return null;
  const stats = statSync(path);
  if (!stats.isDirectory()) return stats.size;
  return readdirSync(path, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile()).reduce((sum, entry) => sum + statSync(join(entry.parentPath, entry.name)).size, 0);
}
function files() {
  const entries = LIST.map((path) => ({ path, bytes: bytesOf(join(arm, path)) }));
  const sum = (list) => list.reduce((total, entry) => total + (entry.bytes ?? 0), 0);
  // The library as the build put it into Moodle's source: only where the arm was built.
  const shim = join(arm, ".cache/moodle", BRANCH, "public/lib/dml/mysql_shim");
  const php = existsSync(shim) ? readdirSync(shim, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile() && entry.name.endsWith(".php")) : null;
  return {
    arm: options.arm,
    missing: entries.filter((entry) => entry.bytes === null).map((entry) => entry.path),
    // What the browser is given, and what only serves it or stands in for the public copy of the ICU data.
    servedBytes: sum(entries.filter((entry) => !entry.path.startsWith("node_modules/"))),
    serverAndIcuBytes: sum(entries.filter((entry) => entry.path.startsWith("node_modules/"))),
    totalBytes: sum(entries),
    bundleBytes: bytesOf(join(arm, "assets/moodle", BRANCH)),
    bridge: php ? { files: php.length, bytes: php.reduce((total, entry) => total + statSync(join(entry.parentPath, entry.name)).size, 0), sourceJson: JSON.parse(readFileSync(join(shim, "SOURCE.json"), "utf8")) } : null,
    entries,
  };
}
if (options.files) {
  console.log(JSON.stringify(files(), null, 1));
  process.exit(0);
}

// ---- the result -------------------------------------------------------------------------
const port = Number(options.port);
const base = `http://127.0.0.1:${port}`;
const result = {
  app: "moodle",
  browser: browserName,
  browserVersion: null,
  bridge: { checksum: null, files: null },
  flows: [],
  statements: null,
  memory: { jsHeapPeakBytes: null, wasmMemoryBytes: null, note: "" },
  storage: { databaseBytes: null, note: "" },
  harness: { ok: false, error: null, seconds: 0 },
  extra: { mode: "?db=mysql", moodle: null },
};
const HARNESS_LIMIT = 900_000;
const START_WAIT = 300_000;
const FLOW_WAIT = 60_000;
class HarnessError extends Error {}
const GONE = /Target page, context or browser has been closed|Target closed|browser has been closed|Browser closed|page crashed|Page crashed|Protocol error.*(closed|crash)/i;

// ---- the server of the arm --------------------------------------------------------------
let server = null;
let serverLog = "";
const requested = new Set();
const answers = async () => fetch(`${base}/assets/manifests/latest.json`, { signal: AbortSignal.timeout(2_000) }).then((response) => response.ok, () => false);
async function startServer() {
  const missing = LIST.filter((path) => !existsSync(join(arm, path)));
  if (missing.length) throw new HarnessError(`not an arm that a round can use: ${options.arm} lacks ${missing.slice(0, 5).join(", ")}${missing.length > 5 ? ` and ${missing.length - 5} more` : ""}`);
  // A server that is already there could be another build: it is never measured.
  if (await answers()) throw new HarnessError(`something already answers on ${base}: this round starts its own server`);
  // As the functional runs serve an arm; without -s it prints each request, which --requested reads.
  const flags = [".", "-p", String(port), "-a", "127.0.0.1", "-c-1", ...(options.requested ? [] : ["-s"])];
  server = spawn(process.execPath, [join(arm, "node_modules/http-server/bin/http-server"), ...flags], { cwd: arm, stdio: ["ignore", "pipe", "pipe"] });
  const note = (chunk) => {
    serverLog = (serverLog + chunk).slice(-4000);
    for (const [, path] of String(chunk).matchAll(/"(?:GET|HEAD) ([^"\s?]+)[^"]*"/g)) requested.add(decodeURIComponent(path));
  };
  server.stdout.on("data", note);
  server.stderr.on("data", note);
  const limit = performance.now() + 30_000;
  while (!(await answers())) {
    if (server.exitCode !== null) throw new HarnessError(`the server stopped at once (exit ${server.exitCode}): ${serverLog.trim().slice(-300)}`);
    if (performance.now() > limit) throw new HarnessError(`the server did not answer on ${base} in 30 s: ${serverLog.trim().slice(-300)}`);
    await sleep(100);
  }
  requested.clear();
}
async function stopServer() {
  if (!server || server.exitCode !== null) return;
  const gone = new Promise((done) => server.once("exit", done));
  server.kill("SIGTERM");
  const timer = setTimeout(() => server.kill("SIGKILL"), 5_000);
  await gone;
  clearTimeout(timer);
}

// ---- memory of the PHP worker -----------------------------------------------------------
// Runs in the worker as soon as the browser has made it: it notes each WebAssembly memory
// that a module exports or that grows (without holding it) and the highest length of its
// buffer. What a module imports is left alone.
const WATCH_MEMORY = () => {
  if (globalThis.__roundMemory) return;
  const Memory = WebAssembly.Memory;
  const seen = [];
  const keep = (value) => {
    if (value instanceof Memory && !seen.some((entry) => entry.memory.deref() === value)) seen.push({ memory: new WeakRef(value), peak: 0 });
  };
  const measure = () => {
    for (const entry of seen) {
      const memory = entry.memory.deref();
      if (memory) entry.peak = Math.max(entry.peak, memory.buffer.byteLength);
    }
  };
  for (const name of ["instantiate", "instantiateStreaming"]) {
    const original = WebAssembly[name];
    if (typeof original !== "function") continue;
    WebAssembly[name] = function watched(...parameters) {
      return original.apply(WebAssembly, parameters).then((made) => {
        try {
          keep((made.instance ?? made).exports.memory);
          measure();
        } catch {
          // a module without a memory of its own
        }
        return made;
      });
    };
  }
  const grow = Memory.prototype.grow;
  Memory.prototype.grow = function watched(...pages) {
    const before = grow.apply(this, pages);
    keep(this);
    measure();
    return before;
  };
  setInterval(measure, 250);
  globalThis.__roundMemory = () => {
    measure();
    return seen.map((entry) => entry.peak);
  };
};
// One entry for each PHP worker of the round: a reload makes a new one.
const memory = { workers: [], heap: 0, heapSamples: 0, heapError: null };
const isPhp = (url) => /php-worker/u.test(url);
function watchWorkers(page) {
  page.on("worker", (worker) => {
    if (!isPhp(worker.url())) return;
    const entry = { worker, peaks: [], hooked: false, error: null };
    memory.workers.push(entry);
    worker.evaluate(WATCH_MEMORY).then(() => { entry.hooked = true; }, (error) => { entry.error = firstLine(error); });
  });
}
// Chromium does not give performance.memory to a worker: the heap of the PHP worker is asked
// for through the DevTools protocol, four times a second. Elsewhere there is nothing to ask.
let askHeap = () => {};
async function watchHeap(page) {
  if (browserName !== "chromium") return;
  try {
    const client = await page.context().newCDPSession(page);
    const sessions = new Set();
    let id = 0;
    client.on("Target.attachedToTarget", ({ sessionId, targetInfo }) => {
      if (targetInfo.type === "worker" && isPhp(targetInfo.url)) sessions.add(sessionId);
    });
    client.on("Target.detachedFromTarget", ({ sessionId }) => sessions.delete(sessionId));
    client.on("Target.receivedMessageFromTarget", ({ message }) => {
      const used = JSON.parse(message).result?.usedSize;
      if (typeof used !== "number") return;
      memory.heap = Math.max(memory.heap, used);
      memory.heapSamples += 1;
    });
    await client.send("Target.setAutoAttach", { autoAttach: true, waitForDebuggerOnStart: false, flatten: false });
    askHeap = () => {
      for (const sessionId of sessions) client.send("Target.sendMessageToTarget", { sessionId, message: JSON.stringify({ id: (id += 1), method: "Runtime.getHeapUsage" }) }).catch(() => {});
    };
    setInterval(askHeap, 250).unref();
  } catch (error) {
    memory.heapError = firstLine(error);
  }
}
async function sampleMemory() {
  askHeap();
  for (const entry of memory.workers) {
    const peaks = await entry.worker.evaluate(() => globalThis.__roundMemory?.() ?? null).catch(() => null);
    if (peaks) entry.peaks = peaks;
  }
}

// ---- waiting ----------------------------------------------------------------------------
// The state a flow waits for, looked for every 16 ms. A check that throws is a page that is
// on its way to another one.
async function awaited(what, check, timeout = FLOW_WAIT) {
  const limit = performance.now() + timeout;
  for (;;) {
    let value = false;
    try {
      value = await check();
    } catch (error) {
      if (error?.stop) throw error;
      if (GONE.test(String(error?.message))) throw new HarnessError(firstLine(error));
    }
    if (value) return value;
    if (performance.now() > limit) {
      // Where Moodle is, and what it says there: its error or notice, or the start of the page.
      const at = await Promise.resolve(moodleFrame(state.page)?.evaluate(() => {
        const said = document.querySelector("#loginerrormessage, .alert-danger, .errorbox, .alert")?.innerText || document.querySelector("#region-main")?.innerText || "";
        return `${location.pathname.replace(/^\/playground\/[^/]+\/[^/]+/, "") + location.search}: ${said.replace(/\s+/g, " ").slice(0, 200)}`;
      })).catch(() => null);
      throw new Error(`timeout after ${timeout / 1000} s waiting for ${what}${at ? ` (Moodle is at ${at})` : ""}`);
    }
    await sleep(16);
  }
}
// Moodle's page at a path, loaded, with something of it on the screen and none of its
// scripts still at work: M.util.pending_js is the list that Moodle's own acceptance tests
// wait for before they touch a page. (A form filled while that list is not empty can lose
// what was typed: one login in sixty was sent with an empty password.)
const shown = (page, path, selector) => async () => {
  const frame = moodleFrame(page);
  return Boolean(frame) && frame.evaluate(([expected, wanted]) => {
    if (document.readyState !== "complete" || !new RegExp(expected).test(location.pathname + location.search)) return false;
    if (globalThis.M?.util?.pending_js?.length) return false;
    const element = document.querySelector(wanted);
    return Boolean(element) && element.getClientRects().length > 0;
  }, [path, selector]);
};
const shellUp = (page) => page.evaluate(() => document.querySelector("#runtime-id-value")?.textContent !== "-" && document.querySelector("#address-input")?.disabled === false);
// The host says so itself when its start has failed: no need to wait for the time limit.
async function started(page) {
  await awaited("Moodle's first page", async () => {
    if (/Requesting PHP runtime diagnostics \(bootstrap-error\)/.test(await shellLog(page))) {
      throw Object.assign(new Error("stop"), { stop: `the host's start failed: ${(/\] (Error: [^\n]*)/.exec(await shellLog(page))?.[1] ?? "see the shell's log").slice(0, 500)}` });
    }
    return (await shellUp(page)) && (await shown(page, "^/playground/[^/]+/[^/]+/", "#page-content, main, [role='main']")());
  }, START_WAIT);
}

// ---- the round --------------------------------------------------------------------------
const STUDENT = { username: "avila", password: "Student1234!", firstname: "Ñandú", lastname: "Ávila" };
const COURSE = { fullname: "Álgebra y más", shortname: "SMOKE" };
const QUIZ = readFileSync(here("./quiz.inc"), "utf8");
const state = { page: null, cmid: null };
const php = async (code, args = {}) => {
  const answer = await probe(state.page, { do: "code", args: { code, ...args } });
  if (!answer.ok) throw new Error(`the probe: ${answer.error?.message ?? String(answer.raw ?? answer.output ?? "no answer").slice(0, 300)}`);
  return answer.result;
};
const sql = async (list) => {
  const answer = await probe(state.page, { sql: list });
  if (!answer.ok) throw new Error(`the probe: ${answer.error?.message ?? String(answer.raw ?? "no answer").slice(0, 300)}`);
  const bad = answer.answers.find((rows) => rows?.error);
  if (bad) throw new Error(`the database: ${bad.error.message}`);
  return answer.answers;
};
const within = (page) => moodleFrame(page).url().match(/^.*\/playground\/[^/]+\/[^/]+/)[0];
// As a link does it, from the page itself: the state that the flow then waits for says when
// the new page is there. (A navigation that Playwright starts and waits for can be told
// "aborted" by the redirects that the Service Worker follows.)
const go = (page, path) => moodleFrame(page).evaluate((url) => { location.href = url; }, within(page) + path).catch((error) => {
  if (!/context was destroyed|navigat/i.test(String(error?.message))) throw error;
});

// A flow: its time runs from the first action of `run` to the end of `run`; `check` is
// outside it and says whether the flow did its work. `mark` notes how far a flow has got.
async function flow(name, run, check) {
  const entry = { name, ok: false };
  result.flows.push(entry);
  const steps = [];
  try {
    const from = performance.now();
    let last = from;
    const mark = (step) => {
      const now = performance.now();
      steps.push({ step, ms: rounded(now - last) });
      last = now;
    };
    await run(mark);
    const ms = performance.now() - from;
    if (check) await check();
    entry.ok = true;
    entry.ms = rounded(ms);
    entry.steps = steps;
  } catch (error) {
    if (error instanceof HarnessError || GONE.test(String(error?.message))) throw new HarnessError(`${name}: ${firstLine(error)}`);
    entry.error = error.stop ?? firstLine(error);
    if (steps.length) entry.reached = steps.at(-1).step;
  }
  await sampleMemory();
  process.stderr.write(`  ${name}: ${entry.ok ? `${entry.ms} ms` : `failed: ${entry.error}`}\n`);
  return entry.ok;
}

async function round() {
  await startServer();
  const artifacts = await serveArtifacts(here("."));
  const { browser, version } = await launch(arm, { browser: browserName });
  result.browserVersion = version;
  let trace = null;
  try {
    const { page, log } = await newSite(browser, base, arm);
    state.page = page;
    watchWorkers(page);
    await watchHeap(page);
    // The site: Moodle installed, its administrator logged in, and the harness's probe.
    const blueprint = { landingPage: "/my/", steps: [
      { step: "installMoodle", options: { siteName: "Bridge round" } },
      { step: "login", username: "admin" },
      { step: "writeFile", path: `${WEB_ROOT}/b8probe.php`, data: { url: artifacts.url("b8probe.php") } },
    ] };

    const up = await flow("cold-start", async () => {
      await page.goto(`/?moodle=5.3&db=mysql&blueprint=${encode(blueprint)}`, { waitUntil: "commit" });
      await started(page);
    }, async () => {
      const answer = await probe(page, { do: "identity" });
      if (!answer.ok) throw new Error(`the site does not answer the probe: ${answer.error?.message ?? String(answer.raw).slice(0, 200)}`);
      const id = answer.identity;
      if (id.driver !== "mysqli_sqlite_moodle_database") throw new Error(`the site runs on ${id.driver}, not on the bridge`);
      result.bridge = { checksum: id.library.installedSha256, files: id.library.phpFiles, bytes: id.library.phpBytes, source: id.library.source };
      result.extra.moodle = id.moodle.release;
      result.extra.php = id.php;
      result.extra.sqlite = id.library.sqlite;
      result.extra.installedFrom = /Install snapshot loaded/.test(await shellLog(page)) ? "the snapshot of the bundle" : "the installer, in the browser";
      if (id.library.traceFile) trace = traceReader(page);
    });
    if (!up) return;
    await trace?.read("fixture: the student");

    // Outside the times: the student, and no real mail.
    await php(
      `require_once($CFG->dirroot . '/user/lib.php');
       set_config('noemailever', 1);
       return user_create_user((object) ($args['user'] + ['email' => $args['user']['username'] . '@example.com', 'auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id]), true, false);`,
      { user: STUDENT },
    );

    await trace?.read("course");
    const made = await flow("course", async (mark) => {
      await go(page, "/course/edit.php?category=1");
      await awaited("the course form", shown(page, "/course/edit\\.php", "#id_saveanddisplay"));
      mark("the form");
      const frame = moodleFrame(page);
      await frame.locator("#id_fullname").fill(COURSE.fullname);
      await frame.locator("#id_shortname").fill(COURSE.shortname);
      await frame.locator("#id_saveanddisplay").click();
      await awaited("the page of the new course", shown(page, "/course/view\\.php\\?id=\\d+", "#page-header h1, .page-header-headings h1, h1"));
      mark("saved and shown");
    }, async () => {
      const [[row]] = await sql([`SELECT fullname FROM {course} WHERE shortname = '${COURSE.shortname}'`]);
      if (row?.[0] !== COURSE.fullname) throw new Error(`the course is not in the database as it was typed: ${JSON.stringify(row)}`);
    });

    // Outside the times: the student in the course, the quiz, and the administrator out.
    let prepared = false;
    if (made) {
      await trace?.read("fixture: the enrolment and the quiz");
      await php(
        `$plugin = enrol_get_plugin('manual');
         $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
         $plugin->enrol_user($instance, $DB->get_field('user', 'id', ['username' => $args['username']], MUST_EXIST), $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST));
         return true;`,
        { username: STUDENT.username },
      );
      state.cmid = (await php(QUIZ)).cmid;
      // Moodle sends who logs out to its login page: the next flow starts there, and not
      // before, or the login would overlap the logout and be refused.
      const key = await moodleFrame(page).evaluate(() => globalThis.M?.cfg?.sesskey);
      await go(page, `/login/logout.php?sesskey=${key}`);
      // The form is ready when Moodle has put the password field inside its show/hide
      // control: that script builds the field again from its HTML, and a password typed
      // before it is lost (it does not announce itself in M.util.pending_js).
      await awaited("the login form after the logout", shown(page, "/login/index\\.php", ".toggle-sensitive-wrapper #password"));
      prepared = true;
    }

    await trace?.read("quiz-attempt");
    if (!prepared) result.flows.push({ name: "quiz-attempt", ok: false, error: "not run: it needs the course of the flow before it" });
    else await flow("quiz-attempt", async (mark) => {
      let frame = moodleFrame(page);
      await frame.locator("#username").fill(STUDENT.username);
      await frame.locator("#password").fill(STUDENT.password);
      await frame.locator("#loginbtn").click();
      await awaited("the student's first page", shown(page, "^(?!.*/login/index\\.php)", "#page-content, main, [role='main']"));
      mark("logged in");
      await go(page, `/mod/quiz/view.php?id=${state.cmid}`);
      await awaited("the quiz", shown(page, "/mod/quiz/view\\.php", "#region-main form button[type=submit], #region-main form input[type=submit]"));
      mark("the quiz");
      frame = moodleFrame(page);
      await frame.getByRole("button", { name: /Attempt quiz/i }).first().click();
      await awaited("the question", shown(page, "/mod/quiz/attempt\\.php", "input[type=radio]"));
      mark("the attempt started");
      await frame.getByLabel("True", { exact: true }).check();
      await frame.locator('input[name="next"], button[name="next"]').first().click();
      await awaited("the summary of the attempt", shown(page, "/mod/quiz/summary\\.php", "#region-main button[type=submit], #region-main input[type=submit]"));
      mark("the answer saved");
      // The button opens a confirmation, whose button submits.
      await frame.getByRole("button", { name: /Submit all and finish/i }).first().click();
      await frame.locator('.modal.show [data-action="save"], .modal.show button.btn-primary').first().click();
      // This quiz gives its students no review: Moodle sends them back to the quiz, which
      // now lists the attempt.
      await awaited("the quiz with the finished attempt", shown(page, "/mod/quiz/view\\.php", "#region-main table.quizreviewsummary"));
      mark("submitted and listed");
    }, async () => {
      const [[row]] = await sql([`SELECT a.state, g.grade FROM {quiz_attempts} a JOIN {quiz_grades} g ON g.quiz = a.quiz AND g.userid = a.userid JOIN {user} u ON u.id = a.userid WHERE u.username = '${STUDENT.username}'`]);
      if (row?.[0] !== "finished" || Number(row?.[1]) !== 10) throw new Error(`the attempt is not finished with 10 in the database: ${JSON.stringify(row)}`);
    });

    // Outside the times: what the round wrote is stored, as the shell does on its own later.
    await trace?.read("store");
    const KEPT = [`SELECT COUNT(*) FROM {course} WHERE shortname = '${COURSE.shortname}'`, "SELECT COUNT(*) FROM {quiz_attempts} WHERE state = 'finished'", "SELECT COUNT(*) FROM {user}"];
    const kept = JSON.stringify(await sql(KEPT));
    const before = performance.now();
    await storeNow(page);
    result.extra.storeMs = rounded(performance.now() - before);
    await trace?.read("reload");

    await flow("reload", async () => {
      await page.reload({ waitUntil: "commit" });
      await started(page);
    }, async () => {
      const back = JSON.stringify(await sql(KEPT));
      if (back !== kept) throw new Error(`the database did not come back as it was (the course, the finished attempts, the users): ${back}, and before the reload ${kept}`);
    });

    // The database that the browser kept, as the site has it open after the reload.
    const after = await probe(page, { do: "identity" });
    if (after.ok && typeof after.identity.library?.databaseBytes === "number") {
      result.storage = { databaseBytes: after.identity.library.databaseBytes, note: "size of the SQLite file that the bridge has open, read in the site after the reload" };
    } else {
      result.storage.note = `not available: ${after.error?.message ?? "the site did not answer after the reload"}`;
    }
    if (trace) {
      await trace.read("end");
      const lines = trace.lines.map((line) => JSON.parse(line));
      result.statements = lines.length;
      result.extra.trace = {
        requests: new Set(lines.map((line) => line.request)).size,
        statementsOfTheHarness: lines.filter((line) => traceRequests.has(line.request)).length,
        requestsOfTheHarness: new Set(lines.filter((line) => traceRequests.has(line.request)).map((line) => line.request)).size,
        database: after.ok ? after.identity.dbname : null,
        note: "an instrumented arm: its times are not for comparing",
      };
      if (typeof options.trace === "string") {
        mkdirSync(dirname(resolve(options.trace)), { recursive: true });
        writeFileSync(resolve(options.trace), lines.map((line) => `${JSON.stringify(traceRequests.has(line.request) ? { ...line, harness: true } : line)}\n`).join(""), { mode: 0o600 });
      }
    }
    await sampleMemory();
    result.extra.blocked = [...log.blocked];
    result.extra.answeredLocally = [...log.answeredLocally];
    result.extra.pageErrors = log.pageErrors.slice(0, 10);
  } finally {
    await browser.close().catch(() => {});
    artifacts.close();
  }
}

function notes() {
  const peaks = memory.workers.flatMap((entry) => (entry.peaks.length ? [Math.max(...entry.peaks)] : []));
  result.memory.wasmMemoryBytes = peaks.length ? Math.max(...peaks) : null;
  result.memory.jsHeapPeakBytes = memory.heapSamples ? memory.heap : null;
  const late = memory.workers.map((entry) => entry.error).filter(Boolean)[0];
  result.memory.note = [
    peaks.length
      ? `WebAssembly memory of the PHP worker: highest length of the buffer of its largest WebAssembly.Memory, read in the worker at each growth and every 250 ms (${memory.workers.length} PHP worker(s) in the round, ${peaks.length} seen)`
      : `WebAssembly memory: not available in this browser (the harness could see no WebAssembly.Memory in ${memory.workers.length} PHP worker(s)${late ? `: ${late}` : ""})`,
    memory.heapSamples
      ? `JS heap of the PHP worker: highest usedSize of Runtime.getHeapUsage, asked through the DevTools protocol every 250 ms and after each flow (${memory.heapSamples} readings)`
      : `JS heap of the PHP worker: not available in this browser (${browserName === "chromium" ? memory.heapError ?? "the DevTools protocol gave no reading" : "performance.memory does not exist in a worker, and only Chromium has the DevTools protocol"})`,
  ].join(". ");
  if (result.statements === null) result.extra.statementsNote = "not available: the site does not count the statements of a round; an arm built from an instrumented copy of the bridge does (see PERF.md)";
  if (options.requested) result.extra.requested = [...requested].sort();
}

const began = performance.now();
const limit = setTimeout(() => {
  result.harness.error = `the round took more than ${HARNESS_LIMIT / 1000} s`;
  finish(1);
}, HARNESS_LIMIT);
let finishing = false;
async function finish(code) {
  if (finishing) return;
  finishing = true;
  clearTimeout(limit);
  await stopServer().catch(() => {});
  notes();
  result.harness.seconds = Math.round((performance.now() - began) / 100) / 10;
  if (options.out) {
    mkdirSync(dirname(resolve(String(options.out))), { recursive: true });
    writeFileSync(resolve(String(options.out)), `${JSON.stringify(result, null, 1)}\n`);
  }
  process.exit(code);
}
try {
  await round();
  result.harness.ok = true;
  await finish(0);
} catch (error) {
  result.harness.error = firstLine(error);
  process.stderr.write(`perf-round: ${result.harness.error}\n`);
  await finish(1);
}
