// Runs a script of this directory in PHP-WASM, with the SQLite and the mbstring that a Playground has:
//
//     npm install --no-save --ignore-scripts --no-package-lock @php-wasm/node@3.1.72 @php-wasm/universal@3.1.72
//     node tests/unicode/wasm.mjs 8.3 bench.php S2 100000 mixed
//     node tests/unicode/wasm.mjs 8.5 digest.php
//
// The database of bench.php is a file of the memory of the runtime, not of the disk.
import { fileURLToPath } from 'node:url';
import { createNodeFsMountHandler, loadNodeRuntime } from '@php-wasm/node';
import { PHP, setPhpIniEntries } from '@php-wasm/universal';

const [version, script, ...args] = process.argv.slice(2);
const php = new PHP(await loadNodeRuntime(version, { emscriptenOptions: { processId: 1 } }));
try {
  await setPhpIniEntries(php, { memory_limit: '1G', 'opcache.enable': '0' });
  await php.mount('/bridge', createNodeFsMountHandler(fileURLToPath(new URL('../..', import.meta.url))));
  php.writeFile('/args.json', JSON.stringify([script, ...args]));
  const result = await php.run({ code: '<?php $argv = json_decode(file_get_contents("/args.json")); require "/bridge/tests/unicode/" . $argv[0];' });
  process.stdout.write(result.text);
  if (result.errors) process.stderr.write(result.errors);
  process.exitCode = result.exitCode;
} finally {
  php.exit();
}
