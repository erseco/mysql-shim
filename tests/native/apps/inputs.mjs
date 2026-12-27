// Pin and verify executable add-ons and all blueprint assets before booting.
// No application data are sent to remote servers.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdirSync, readFileSync, renameSync } from "node:fs";
import { join } from "node:path";

const [, , target] = process.argv;
mkdirSync(target);
const entries = JSON.parse(readFileSync(new URL("./inputs.json", import.meta.url), "utf8"));
for (const [filename, url, sha] of entries) {
  assert.match(filename, /^[A-Za-z0-9-]+\.[A-Za-z0-9]+$/u);
  assert.match(sha, /^[0-9a-f]{64}$/u);
  const output = join(target, filename);
  console.log("Verifying", filename);
  execFileSync("curl", ["--fail", "--silent", "--show-error", "--location", "--proto", "=https",
    "--proto-redir", "=https", "--max-time", "180", "--output", output + ".part", url], { stdio: "inherit" });
  const digest = createHash("sha256").update(readFileSync(output + ".part")).digest("hex");
  assert.equal(digest, sha, filename);
  renameSync(output + ".part", output);
}
