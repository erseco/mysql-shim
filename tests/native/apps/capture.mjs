// Capture the original SQL of one synthetic browser workflow for profile/replay.mjs.
// Use a private, disposable directory. SQL can include the fixture's credentials.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { cpSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { read, replace } from "./stage.mjs";

const [, , app, release, host, plain, revision, output, scope = "workflow"] = process.argv;
assert.ok(["moodle", "facturascripts", "omeka-s"].includes(app));
assert.ok(scope === "workflow" || (app === "facturascripts" && ["purchase", "credit"].includes(scope)));
assert.match(revision, /^[0-9a-f]{40}$/u);
const root = resolve(output);
mkdirSync(root, { mode: 0o700 });
writeFileSync(join(root, ".gitignore"), "*\n");
const dist = join(root, "distribution"), source = join(root, "source"), target = join(root, "capture");
cpSync(plain, dist, { recursive: true });
const engine = join(dist, "src/Engine.php");
let code = replace(read(engine), "return $this->query($sql);", "return $this->runRecorded($sql);");
const database = "$database = $options['database'] ?? 'moodle';";
code = replace(code, database, database + "\n        file_put_contents('/tmp/capture-db', $database);");
// Record once at the public query boundary. No responses, exception messages or stacks.
const entry = "public function query(string $sql): Result\n    {";
code = replace(code, entry, [
  entry,
  "        static $request = null;",
  "        $record = ['request' => $request ??= bin2hex(random_bytes(8)), 'base64' => base64_encode($sql)];",
  "        $line = json_encode($record, JSON_THROW_ON_ERROR) . PHP_EOL;",
  "        if (file_put_contents('/tmp/capture-rows', $line, FILE_APPEND) !== strlen($line)) {",
  "            throw new \\RuntimeException('Incomplete trace write');",
  "        }",
  "        return $this->runRecorded($sql);",
  "    }",
  "",
  "    private function runRecorded(string $sql): Result",
  "    {",
].join("\n"));
writeFileSync(engine, code);
function run(file, args, extra = {}) {
  execFileSync(process.execPath, [fileURLToPath(new URL(file, import.meta.url)), ...args],
    { stdio: "inherit", env: { ...process.env, ...extra } });
}
run("./prepare.mjs", [app, host, source], { BRIDGE_DIST: dist });
const loader = join(source, "src/runtime/php-loader.js");
const hook = 'php.addEventListener("request.end", () => console.info("bridge-end", sampleMemory()));';
writeFileSync(loader, replace(read(loader), hook, [
  'php.addEventListener("request.end", async () => {',
  '  if (!php.fileExists("/tmp/capture-rows")) return;',
  '  if (location.hostname !== "127.0.0.1") throw new Error("Local synthetic fixtures only");',
  '  const batch = php.readFileAsText("/tmp/capture-rows");',
  '  const db = php.readFileAsText("/tmp/capture-db");',
  '  php.unlink("/tmp/capture-rows");',
  '  const key = "/trace/" + crypto.randomUUID();',
  '  console.info("trace-batch", key, batch.length);',
  '  const cache = await caches.open("local-synthetic-requests");',
  '  await cache.put(key, new Response(batch, { headers: { "X-Database": db } }));',
  '});',
].join("\n"), app === "moodle" ? 2 : 1));
run("./qualify.mjs", [source, target, "capture", revision, release, app === "moodle" ? "install" : "normal"]);
const descriptor = join(target, "bridge.json");
const metadata = JSON.parse(read(descriptor));
const spec = join(target, "tests/e2e/mysql-shim.spec.mjs");
const capture = String.raw`
const batches = [];
test.beforeEach(async ({ page }) => {
  page.on("console", event => {
    const [label, key, size] = event.text().split(" ");
    if (label === "trace-batch") batches.push([key, Number(size)]);
  });
});
test.afterEach(async ({ page }, info) => {
  if (info.status !== "passed") return;
  const { writeFileSync, appendFileSync } = await import("node:fs");
  const file = process.env.BRIDGE_TRACE_OUTPUT;
  const database = new Set();
  expect(batches.length).toBeGreaterThan(0);
  writeFileSync(file, "", { flag: "wx", mode: 0o600 });
  for (const [key, size] of batches) {
    const data = await page.evaluate(async key => {
      const cache = await caches.open("local-synthetic-requests");
      const response = await cache.match(key);
      if (!response) throw new Error("Missing SQL batch");
      return { db: response.headers.get("X-Database"), rows: await response.text() };
    }, key);
    expect(data.rows.length).toBe(size);
    expect(data.db).toMatch(/^\w+$/u);
    database.add(data.db);
    appendFileSync(file, data.rows);
  }
  expect(database.size).toBe(1);
  writeFileSync(file + ".db", [...database][0], { flag: "wx", mode: 0o600 });
});
`;
writeFileSync(spec, read(spec) + capture);
metadata.instrumented = true;
metadata.spec_sha256 = createHash("sha256").update(readFileSync(spec)).digest("hex");
writeFileSync(descriptor, JSON.stringify(metadata));
const trace = join(root, "session.jsonl");
run("./run.mjs", [target, "chromium", scope], { BRIDGE_TRACE_OUTPUT: trace });
const rows = readFileSync(trace, "utf8").trimEnd().split("\n").map(line => JSON.parse(line));
assert.ok(rows.length && rows.every(row => /^[a-f0-9]{16}$/u.test(row.request) && typeof row.base64 === "string"));
assert.equal(new Set(rows.map(row => row.request)).size, rows.filter((row, i) => row.request !== rows[i - 1]?.request).length,
  "Split request in captured workload");
console.log({ requests: new Set(rows.map(row => row.request)).size, statements: rows.length });
