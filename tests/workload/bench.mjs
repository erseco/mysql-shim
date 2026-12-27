// Runs bench.php in PHP-WASM. It needs @php-wasm/node, which is not a dependency of this library:
//
//     npm install --no-save @php-wasm/node @php-wasm/universal
//     node tests/workload/bench.mjs 8.3 lib <installed copy> [trace.jsonl]
//     node tests/workload/bench.mjs 8.3 alone <wp-includes/database of the plugin> [trace.jsonl]
import { basename, dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { createNodeFsMountHandler, loadNodeRuntime } from "@php-wasm/node";
import { PHP, setPhpIniEntries } from "@php-wasm/universal";

const [version, mode, copy, trace] = process.argv.slice(2);
const php = new PHP(
  await loadNodeRuntime(version, { emscriptenOptions: { processId: 1 } }),
);
await setPhpIniEntries(php, { memory_limit: "1024M" });
const folders = {
  "/workload": dirname(fileURLToPath(import.meta.url)),
  "/copy": resolve(copy),
  ...(trace && { "/trace": dirname(resolve(trace)) }),
};
for (const [target, source] of Object.entries(folders)) {
  php.mkdir(target);
  await php.mount(target, createNodeFsMountHandler(source));
}
const argv = ["bench.php", mode, "/copy"];
if (trace) argv.push(`/trace/${basename(trace)}`);
const { text, errors } = await php.run({
  code: `<?php $argv = json_decode('${JSON.stringify(argv)}'); require '/workload/bench.php';`,
});
process.stdout.write(text);
process.stderr.write(errors);
process.exit(0);
