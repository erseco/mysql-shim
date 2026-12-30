// Whether a site that is used for a long time keeps more and more memory: one PHP-WASM instance, as in a tab, serves the
// same request again and again, each one a new PHP request on the same file, and then the same large export.
//
//   node tests/combined/memory.mjs <installed copy> [requests] [exports]      (default 300 and 20)
//
// It prints a line of JSON: the peak of PHP's memory in the first requests and in the last ones, and the size of the
// WebAssembly memory, which never gets smaller, after each fifth of the work. Needs @php-wasm/node, like bench.mjs.
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, resolve } from "node:path";
import { loadNodeRuntime } from "@php-wasm/node";
import { PHP, setPhpIniEntries } from "@php-wasm/universal";

const [copy, requests = "300", exports = "20"] = process.argv.slice(2);
const php = new PHP(await loadNodeRuntime("8.3", { emscriptenOptions: { processId: 1 } }));
php.setSapiName("uwsgi");
await setPhpIniEntries(php, { memory_limit: "256M", "opcache.enable": "1", "opcache.jit": "0",
  "opcache.file_cache": "/internal/shared/opcache", "opcache.file_cache_only": "1" });
const add = (from, to) => {
  if (!statSync(from).isDirectory()) return php.writeFile(to, readFileSync(from));
  php.mkdir(to);
  for (const name of readdirSync(from)) add(join(from, name), `${to}/${name}`);
};
add(resolve(copy), "/copy");
const open = `<?php require '/copy/autoload.php';
  $engine = MysqlSqliteBridge\\Engine::open('/site.sqlite', ['database' => 'site']);`;
const run = async code => {
  const answer = await php.run({ code: open + code + ` echo json_encode([memory_get_peak_usage(), md5(serialize($seen ?? null))]);` });
  if (answer.exitCode !== 0) throw new Error(answer.text + answer.errors);
  return JSON.parse(answer.text);
};
const wasm = () => php[Object.getOwnPropertySymbols(php).find(symbol => php[symbol]?.HEAPU8)].HEAPU8.length;

await run(`
  $engine->query('CREATE TABLE posts (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(120), body TEXT, price DECIMAL(10,2), made DATETIME, KEY title (title), FULLTEXT KEY words (title, body))');
  $engine->query('CREATE TABLE sessions (id VARCHAR(40) PRIMARY KEY, data TEXT, seen INT)');
  for ($i = 0; $i < 40; ++$i) {
      $engine->query('INSERT INTO posts (title, body, price, made) VALUES ' . implode(', ', array_map(static fn (int $n): string
          => sprintf("('Canción %d', 'word%d apple %s', %d.5, '2026-01-%02d 10:00:00')", $n, $n % 97, str_repeat('text ', 20), $n % 300, $n % 28 + 1), range($i * 500, $i * 500 + 499))));
  }`);
const request = `
  $n = (int) ($_SERVER['REQUEST_TIME_FLOAT'] * 1000) % 1000;
  for ($i = 0; $i < 10; ++$i) { $engine->query("SELECT id, title, price FROM posts WHERE id = " . ($n + $i)); }
  $engine->query("SELECT id, title FROM posts WHERE title LIKE 'cancion 1%' ORDER BY title LIMIT 20");
  $engine->query("SELECT COUNT(*), SUM(price) FROM posts WHERE made > '2026-01-10'");
  $engine->query("INSERT INTO sessions VALUES ('one', 'data', $n) ON DUPLICATE KEY UPDATE seen = VALUES(seen)");
  $engine->query("UPDATE posts SET price = price + 1 WHERE id = $n");`;
const report = { copy, requests: +requests, exports: +exports, wasmAtStart: wasm(), request: [], export: [], wasmAfter: [] };
for (let i = 0; i < +requests; i++) {
  report.request.push((await run(request))[0]);
  if ((i + 1) % Math.ceil(+requests / 5) === 0) report.wasmAfter.push(wasm());
}
let digest;
for (let i = 0; i < +exports; i++) {
  const [peak, seen] = await run(` $hash = hash_init('md5'); foreach ($engine->cursor('SELECT * FROM posts ORDER BY id') as $row) { hash_update($hash, serialize($row)); } $seen = hash_final($hash);`);
  if (seen !== (digest ??= seen)) throw new Error("An export gave other rows");
  report.export.push(peak);
}
const mb = bytes => Math.round(bytes / 104857.6) / 10;
const ends = list => ({ first: mb(Math.max(...list.slice(1, 11))), last: mb(Math.max(...list.slice(-10))) });
console.log(JSON.stringify({ requests: report.requests, exports: report.exports, phpPeakMB: { request: ends(report.request), export: ends(report.export) },
  wasmMB: { start: mb(report.wasmAtStart), duringRequests: report.wasmAfter.map(mb), afterExports: mb(wasm()) }, exportDigest: digest }));
process.exit(0); // The runtime keeps the process alive.
