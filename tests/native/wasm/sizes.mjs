import { createHash } from "node:crypto";
import { brotliCompressSync, constants, gzipSync } from "node:zlib";

export function measure(bytes) {
  const result = { sha256: createHash("sha256").update(bytes).digest("hex"), bytes: bytes.length };
  if (process.env.WASM_HASH_ONLY !== "1") {
    result.gzip_bytes = gzipSync(bytes, { level: 9 }).length;
    result.brotli_bytes = brotliCompressSync(bytes, { params: { [constants.BROTLI_PARAM_QUALITY]: 6 } }).length;
  }
  return result;
}

// Keep the runtime total separate from the cost of the installed PHP source.
// Use a stable JSON map, including the driver session where needed and no tests.
export function phpPayload(files) {
  const entries = Object.keys(files).sort().filter(name =>
    name === "/copy/autoload.php" || name.startsWith("/copy/src/") || name.startsWith("/copy/translator/") ||
    /\/tests\/native\/[^/]+\/(Session|bootstrap)\.php$/.test(name)
  ).map(name => [name, files[name]]);
  return measure(Buffer.from(JSON.stringify(Object.fromEntries(entries))));
}
