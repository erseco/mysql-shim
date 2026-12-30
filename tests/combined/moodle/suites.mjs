#!/usr/bin/env node
// The host's own suites against one built arm of Moodle Playground.
//
//   node suites.mjs <playground-dir> <bridge-dir> <port> <output-dir> [--only a,b] [--browsers chromium,firefox,webkit]
//
// In this order, one process at a time: unit tests, lint, then the browser suites with
// one worker and no retries, against a static server that this script starts on
// 127.0.0.1:<port>. It refuses to run when the port is taken, so that a server of
// another build can never answer. A failed test is run again, up to twice, and every
// attempt is written down: nothing is hidden. Writes <output-dir>/suites.json.
//
// Suites (--only): unit, lint, mysql, moodle45, sqlite-control.

import { spawn } from "node:child_process";
import { once } from "node:events";
import { createWriteStream, existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { createConnection } from "node:net";
import { join, resolve } from "node:path";

const [dir, bridge, port, out, ...rest] = process.argv.slice(2);
if (!dir || !bridge || !port || !out) {
  process.stderr.write("usage: suites.mjs <playground-dir> <bridge-dir> <port> <output-dir> [--only ...] [--browsers ...]\n");
  process.exit(2);
}
const flag = (name) => (rest.includes(`--${name}`) ? rest[rest.indexOf(`--${name}`) + 1].split(",") : null);
const only = flag("only");
const browsers = flag("browsers") || ["chromium", "firefox", "webkit"];
const wanted = (name) => !only || only.includes(name);
const base = `http://127.0.0.1:${port}`;
mkdirSync(out, { recursive: true });

const env = {
  ...process.env,
  MYSQL_SQLITE_BRIDGE_DIR: resolve(bridge),
  PLAYWRIGHT_EXTERNAL_SERVER: "1",
  PLAYWRIGHT_PORT: String(port),
  PLAYWRIGHT_BASE_URL: base,
  PLAYWRIGHT_WORKERS: "1",
  PLAYWRIGHT_WEBKIT: "1",
  CI: "",
};

// Runs a command with its output in a log file. Resolves with the exit code and the time.
async function run(name, command, args, extra = {}) {
  const log = createWriteStream(join(out, `${name}.log`));
  const started = Date.now();
  const child = spawn(command, args, { cwd: dir, env: { ...env, ...extra }, stdio: ["ignore", "pipe", "pipe"] });
  child.stdout.pipe(log, { end: false });
  child.stderr.pipe(log, { end: false });
  const [code] = await once(child, "close");
  log.end();
  return { exit: code, seconds: Math.round((Date.now() - started) / 1000), log: `${name}.log` };
}

const listening = () =>
  new Promise((done) => {
    const socket = createConnection({ host: "127.0.0.1", port: Number(port) });
    socket.once("connect", () => (socket.destroy(), done(true)));
    socket.once("error", () => done(false));
  });

// Every test of a Playwright JSON report, with the titles of the blocks around it.
function tests(report) {
  const found = [];
  const walk = (suite, titles) => {
    for (const spec of suite.specs || []) {
      for (const test of spec.tests) {
        const result = test.results.at(-1) || {};
        found.push({
          file: spec.file,
          title: [...titles, spec.title].join(" › "),
          grep: spec.title,
          browser: test.projectName,
          status: result.status || test.status,
          seconds: Math.round((result.duration || 0) / 1000),
          error: (result.error?.message || "").replace(/\u001b\[[0-9;]*m/g, "").split("\n").slice(0, 12).join("\n") || undefined,
        });
      }
    }
    for (const child of suite.suites || []) walk(child, child.title && child.title !== suite.file ? [...titles, child.title] : titles);
  };
  for (const suite of report.suites || []) walk(suite, []);
  return found;
}

async function playwright(name, args) {
  const json = join(out, `${name}.json`);
  const projects = browsers.map((b) => `--project=${b}`);
  const result = await run(name, "npx", ["playwright", "test", "--workers=1", "--retries=0", "--reporter=list,json", ...projects, ...args], {
    PLAYWRIGHT_JSON_OUTPUT_NAME: resolve(json),
    PLAYWRIGHT_OUTPUT_DIR: resolve(out, `${name}-results`),
  });
  const found = existsSync(json) ? tests(JSON.parse(readFileSync(json, "utf8"))) : [];
  for (const test of found) {
    test.attempts = [{ status: test.status, seconds: test.seconds }];
    for (let again = 1; test.status !== "passed" && test.status !== "skipped" && again <= 2; again++) {
      const retry = `${name}-retry${again}-${test.browser}-${found.indexOf(test)}`;
      const escaped = test.grep.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
      await run(retry, "npx", ["playwright", "test", "--workers=1", "--retries=0", "--reporter=list,json", `--project=${test.browser}`, "-g", escaped, test.file.startsWith("tests/") ? test.file : `tests/e2e/${test.file}`], {
        PLAYWRIGHT_JSON_OUTPUT_NAME: resolve(out, `${retry}.json`),
        PLAYWRIGHT_OUTPUT_DIR: resolve(out, `${retry}-results`),
      });
      const rerun = existsSync(join(out, `${retry}.json`)) ? tests(JSON.parse(readFileSync(join(out, `${retry}.json`), "utf8"))).find((t) => t.title === test.title) : null;
      test.attempts.push({ status: rerun?.status || "no result", seconds: rerun?.seconds, error: rerun?.error });
      if (rerun?.status === "passed") break;
    }
    test.verdict = test.status === "passed" ? "passed" : test.status === "skipped" ? "skipped" : test.attempts.some((a) => a.status === "passed") ? "flaky" : "failed";
    delete test.grep;
  }
  return { ...result, tests: found };
}

// A run of some suites (--only) keeps what an earlier run wrote of the others.
const file = join(out, "suites.json");
const results = { arm: resolve(dir).split("/").slice(-2).join("/"), base, browsers, started: new Date().toISOString(), suites: {}, ...(existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : {}) };
const save = () => writeFileSync(file, `${JSON.stringify(results, null, 1)}\n`);

if (wanted("unit")) {
  const unit = await run("unit", "npm", ["test"]);
  const log = readFileSync(join(out, "unit.log"), "utf8");
  const count = (key) => Number(new RegExp(`^(?:#|ℹ) ${key} (\\d+)`, "m").exec(log)?.[1] ?? Number.NaN);
  results.suites.unit = { ...unit, tests: count("tests"), pass: count("pass"), fail: count("fail"), skipped: count("skipped"), todo: count("todo") };
  save();
}
if (wanted("lint")) {
  results.suites.lint = await run("lint", "npx", ["@biomejs/biome", "check"]);
  save();
}

const e2e = [
  ["mysql", ["--grep-invert", "Moodle 4.5", "tests/e2e/mysql-shim.spec.mjs", "tests/e2e/mysql-dialect.spec.mjs"]],
  ["moodle45", ["--grep", "Moodle 4.5", "tests/e2e/mysql-dialect.spec.mjs", "tests/e2e/moodle-45.spec.mjs"]],
  ["sqlite-control", ["tests/e2e/moodle-53.spec.mjs"]],
].filter(([name]) => wanted(name));

if (e2e.length) {
  if (await listening()) {
    process.stderr.write(`suites: port ${port} is taken; refusing to test against a server this script did not start\n`);
    process.exit(1);
  }
  const server = spawn("npx", ["http-server", ".", "-p", String(port), "-a", "127.0.0.1", "-c-1", "-s"], { cwd: dir, stdio: "ignore" });
  try {
    for (let i = 0; i < 50 && !(await listening()); i++) await new Promise((r) => setTimeout(r, 200));
    for (const [name, args] of e2e) {
      results.suites[name] = await playwright(name, args);
      save();
    }
  } finally {
    server.kill();
  }
}
results.finished = new Date().toISOString();
save();

for (const [name, suite] of Object.entries(results.suites)) {
  const summary = suite.tests?.length ? Object.entries(Object.groupBy(suite.tests, (t) => `${t.browser}:${t.verdict}`)).map(([k, v]) => `${k}=${v.length}`).join(" ") : `exit ${suite.exit}`;
  process.stdout.write(`${name}: ${summary} (${suite.seconds}s)\n`);
}
