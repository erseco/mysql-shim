// Checks the baseline in PHP-WASM, where SQLite and PCRE are the ones a Playground has:
//
//     npm install --no-save --ignore-scripts --no-package-lock @php-wasm/node@3.1.72 @php-wasm/universal@3.1.72
//     node tests/differential/wasm.mjs 8.3
//
// It fails when the engine does not differ from the servers there as baseline.json and collations.json tell.
import { fileURLToPath } from 'node:url';
import { createNodeFsMountHandler, loadNodeRuntime } from '@php-wasm/node';
import { PHP } from '@php-wasm/universal';

const php = new PHP(await loadNodeRuntime(process.argv[2] ?? '8.3', { emscriptenOptions: { processId: 1 } }));
try {
  await php.mount('/bridge', createNodeFsMountHandler(fileURLToPath(new URL('../..', import.meta.url))));
  const result = await php.run({ code: '<?php $argv = ["baseline.php"]; require "/bridge/tests/differential/baseline.php";' });
  process.stdout.write(result.text);
  if (result.errors) process.stderr.write(result.errors);
  process.exitCode = result.exitCode;
} finally {
  php.exit();
}
