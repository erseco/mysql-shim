// Runs bench.php in PHP-WASM or, with a folder of sessions.php, every request in it. The copy is in the memory of PHP and
// opcache has a file cache, as in a playground. It needs @php-wasm/node, which is not a dependency of this library:
//
//     npm install --no-save @php-wasm/node @php-wasm/universal
//     node tests/workload/bench.mjs 8.3 lib <installed copy>
//     node tests/workload/bench.mjs 8.3 alone <wp-includes/database of the plugin>
import { readdirSync, readFileSync, statSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { loadNodeRuntime } from "@php-wasm/node";
import { PHP, setPhpIniEntries } from "@php-wasm/universal";

const [version, mode, copy, folder, database] = process.argv.slice(2);
const php = new PHP(
  await loadNodeRuntime(version, { emscriptenOptions: { processId: 1 } }),
);
// Before PHP 8.5, opcache does not start with the name "wasm".
php.setSapiName("uwsgi");
await setPhpIniEntries(php, {
  memory_limit: "1024M",
  "opcache.enable": "1",
  "opcache.jit": "0",
  "opcache.file_cache": "/internal/shared/opcache",
  "opcache.file_cache_only": "1",
});
const add = (from, to) => {
  if (!statSync(from).isDirectory())
    return php.writeFile(to, readFileSync(from));
  php.mkdir(to);
  for (const name of readdirSync(from)) add(join(from, name), `${to}/${name}`);
};
add(resolve(copy), "/copy");
add(dirname(fileURLToPath(import.meta.url)), "/workload");
php.writeFile(
  "/run.php",
  "<?php $argv = json_decode(file_get_contents('/argv.json')); require $argv[0];",
);
// opcache leaves out a file of the last two seconds.
await new Promise((done) => setTimeout(done, 3000));
const run = async (...argv) => {
  php.writeFile("/argv.json", JSON.stringify(argv));
  const { text, errors } = await php.run({ scriptPath: "/run.php" });
  process.stderr.write(errors);
  return JSON.parse(text);
};
let result;
if (folder) {
  result = [];
  for (const name of readdirSync(folder)) {
    if (!name.endsWith(".json")) continue;
    php.writeFile("/list.json", readFileSync(join(folder, name)));
    result.push(
      await run("/workload/request.php", mode, "/copy", "/tmp/data", database, "/list.json"),
    );
  }
} else {
  result = await run("/workload/bench.php", mode, "/copy");
}
console.log(JSON.stringify(result));
process.exit(0);
