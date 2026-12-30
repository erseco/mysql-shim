#!/usr/bin/env node
// Which files the PHP runtime of a Playground site keeps open from one request to the next.
// PHP-WASM has 4096 descriptors; when they are used up, no file opens, PHP crashes and the
// host starts it again. A diagnostic: the browser gets the worker with one line added, which
// lets this script read the runtime's table of open files. No file of the arm changes.
//
//   node open-files.mjs --base http://127.0.0.1:8186 --playground <checkout> [--pages 6]
//        [--idle <times 20 s>] [--mode default] > open-files.json                                    (Chromium)

import { resolve } from "node:path";
import { blueprint, encode, launch, newSite, open, parseArgs, probe, serveArtifacts, shellLog, visit, watchOpenFiles } from "./lib.mjs";

const options = parseArgs(process.argv.slice(2), { pages: "6", mode: "mysql" });
options.playground = resolve(options.playground);
const artifacts = await serveArtifacts(".");
const { browser } = await launch(options.playground);
const { context, page } = await newSite(browser, options.base, options.playground);
const table = await watchOpenFiles(context, page, options.playground);
let asked = 0;
page.on("request", (r) => /\/playground\//.test(r.url()) && asked++);
const db = options.mode === "mysql" ? "&db=mysql" : "";
await open(page, `moodle=5.3${db}&blueprint=${encode(blueprint({ webRoot: "/www/moodle/public", probeUrl: artifacts.url("b8probe.php") }))}`, 900_000);
const out = { mode: options.mode, bridge: (await probe(page, { do: "identity" })).identity?.library?.installedSha256 ?? null, steps: [] };
let before = await table();
const step = async (name, run) => {
  const from = asked;
  await run();
  await new Promise((done) => setTimeout(done, 1500));
  const now = await table();
  const left = new Map();
  for (const path of now) left.set(path, (left.get(path) || 0) + 1);
  for (const path of before) left.set(path, (left.get(path) || 0) - 1);
  out.steps.push({ step: name, requests: asked - from, open: now.length, more: now.length - before.length, left: Object.fromEntries([...left].filter(([, n]) => n > 0).sort((a, b) => b[1] - a[1]).slice(0, 12)) });
  process.stderr.write(`${name}: ${asked - from} requests, ${now.length} open (+${now.length - before.length})\n`);
  before = now;
};
out.steps.push({ step: "after the start", open: before.length });
for (let i = 1; i <= 3; i++) await step(`request of the probe ${i}`, () => probe(page, { do: "code", args: { code: "return 1;" } }));
for (let i = 1; i <= Number(options.pages); i++) await step(`page ${i}`, () => visit(page, i % 2 ? "/course/view.php?id=2" : "/my/"));
// A page that nobody touches: what the host runs by itself.
for (let i = 1; i <= Number(options.idle ?? 0); i++) await step(`idle, 20 s, ${i}`, () => new Promise((done) => setTimeout(done, 18_500)));
out.cron = (await shellLog(page)).split(/\n(?=\[\d{4}-)/).filter((line) => /cron/i.test(line)).map((line) => line.slice(0, 200)).slice(-12);
const all = new Map();
for (const path of before) all.set(path, (all.get(path) || 0) + 1);
out.openAtTheEnd = Object.fromEntries([...all].sort((a, b) => b[1] - a[1]).slice(0, 25));
process.stdout.write(`${JSON.stringify(out, null, 1)}\n`);
await browser.close();
artifacts.close();
process.exit(0);
