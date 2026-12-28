import { profile } from "./profile.mjs";
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve, sep } from "node:path";
import { pathToFileURL } from "node:url";
import { zstdCompressSync, zstdDecompressSync, constants as z } from "node:zlib";

const hash = data => createHash("sha256").update(data).digest("hex");
const json = path => JSON.parse(readFileSync(path, "utf8"));

export async function prepareBundle(dir, filename, enable) {
  const local = path => join(dir, path);
  const manifests = local("assets/manifests");
  const latest = json(join(manifests, filename));
  const result = { release: latest.release };
  const archive = resolve(manifests, latest.bundle.path);
  assert.ok(archive.startsWith(local("assets") + sep) && archive.endsWith(".tar.zst"));
  const packed = readFileSync(archive);
  assert.equal(hash(packed), latest.bundle.sha256);
  result.bundle_bytes = packed.length;
  result.bundle_sha256 = hash(packed);
  result.source_sha256 = result.bundle_sha256;

  const distribution = process.env.BRIDGE_DIST;
  const instrument = process.env.BRIDGE_PROFILE;
  const flags = process.env.BRIDGE_FEATURES;
  assert.ok(!flags || enable, "Feature selection requires the accelerator");
  if (flags) result.features = flags.split(",");
  if (enable || distribution || instrument) {
    // Use the host's own USTAR reader/writer, preserving entry order, directories and snapshots.
    const { readUstarTar, createUstarTar, sanitizeArchivePath } = await import(pathToFileURL(local("scripts/lib/tar-ustar.mjs")));
    const entries = readUstarTar(zstdDecompressSync(packed));
    assert.equal(entries.filter(e => e.data).length, latest.bundle.fileCount);
    const marker = entries.filter(e => /(?:^|\/)mysql[-_]shim\/SOURCE\.json$/u.test(e.name));
    assert.equal(marker.length, 1, "Expected exactly one installed bridge");
    const prefix = marker[0].name.slice(0, -"SOURCE.json".length);
    const installed = entries.filter(e => e.data && e.name.startsWith(prefix));
    const checksum = () => hash(installed
      .filter(e => e.name.endsWith(".php") && e.name !== prefix + "mysqli.php")
      .map(e => ["./" + e.name.slice(prefix.length), hash(e.data)])
      .sort(([a], [b]) => Buffer.compare(Buffer.from(a), Buffer.from(b)))
      .map(([path, digest]) => digest + "  " + path + "\n").join(""));
    const original = JSON.parse(Buffer.from(marker[0].data).toString());
    assert.equal(checksum(), original.sha256, "The original library checksum differs");
    // Test another clean build-dist.sh output against the same application
    // snapshots. Preserve the host's mysqli.php and refuse a partial overlay.
    if (distribution) {
      const files = new Map();
      for (const item of readdirSync(distribution, { recursive: true, withFileTypes: true })) {
        assert.ok(item.isFile() || item.isDirectory(), "No links inside BRIDGE_DIST");
        if (!item.isFile()) continue;
        const path = join(item.parentPath, item.name);
        const relative = resolve(path).slice(resolve(distribution).length + 1);
        assert.match(relative, /^(?:LICENSE|README\.txt|autoload\.php|(?:src|translator)\/.+)$/u);
        files.set(prefix + relative, readFileSync(path));
      }
      for (const entry of installed) {
        if (entry === marker[0] || entry.name === prefix + "mysqli.php") continue;
        assert.ok(files.has(entry.name), "Missing installed file " + entry.name);
        entry.data = files.get(entry.name);
        files.delete(entry.name);
      }
      for (const [name, data] of files) {
        const entry = { type: "file", name, data };
        entries.push(entry);
        installed.push(entry);
      }
      entries.sort((a, b) => a.name < b.name ? -1 : a.name > b.name ? 1 : 0);
      result.override_sha256 = checksum();
    }
    const temporary = mkdtempSync(join(tmpdir(), "bridge-playground-"));
    const copy = join(temporary, "distribution");
    try {
      for (const entry of installed) {
        const target = join(copy, sanitizeArchivePath(entry.name.slice(prefix.length)));
        mkdirSync(dirname(target), { recursive: true });
        writeFileSync(target, entry.data, { flag: "wx" });
      }
      if (enable) {
        execFileSync("php", [resolve(enable), copy, ...(flags ? [flags] : [])], { stdio: "inherit" });
        result.enable_sha256 = hash(readFileSync(enable));
      }
      const refresh = directory => {
        for (const entry of installed) {
          const relative = sanitizeArchivePath(entry.name.slice(prefix.length));
          // The profiler copies the implementation and autoloader only. Keep
          // the same notices, host adapter and archive marker in both modes.
          if (directory !== copy && !/^(?:src\/|translator\/|autoload\.php$)/u.test(relative)) continue;
          entry.data = readFileSync(join(directory, relative));
        }
      };
      refresh(copy);
      if (enable) assert.notEqual(checksum(), result.override_sha256 ?? original.sha256);
      if (instrument) {
        const profiled = profile(copy, instrument);
        result.profile_sha256 = hash(readFileSync(instrument));
        const name = prefix + "src/Profile.php";
        assert.ok(!installed.some(e => e.name === name));
        const entry = { type: "file", name };
        entries.push(entry);
        installed.push(entry);
        refresh(profiled);
      }
    } finally {
      rmSync(temporary, { recursive: true, force: true });
    }
    result.installed_sha256 = checksum();
    marker[0].data = Buffer.from(JSON.stringify({ ...original, ref: "local", sha256: checksum() }) + "\n");
    const payload = zstdCompressSync(createUstarTar(entries), { params: {
      [z.ZSTD_c_compressionLevel]: 19, [z.ZSTD_c_enableLongDistanceMatching]: 1, [z.ZSTD_c_windowLog]: 24,
    } });
    result.bundle_bytes = payload.length;
    result.bundle_sha256 = hash(payload);
    writeFileSync(archive, payload);
    for (const file of readdirSync(manifests).filter(name => name.endsWith(".json"))) {
      const path = join(manifests, file);
      const record = json(path);
      if (record.bundle?.path !== latest.bundle.path) continue;
      assert.equal(record.bundle.sha256, latest.bundle.sha256);
      Object.assign(record.bundle, { size: payload.length, sha256: result.bundle_sha256,
        fileCount: entries.filter(e => e.data).length });
      writeFileSync(path, JSON.stringify(record, null, 2) + "\n");
    }
  }

  return result;
}
