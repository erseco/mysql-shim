// The same measurement in PHP-WASM, where a Playground runs the library:
//
//     npm install --no-save --ignore-scripts --no-package-lock @php-wasm/node@3.1.72 @php-wasm/universal@3.1.72
//     node tests/fulltext/wasm.mjs 8.4 <installed copy> <documents> [passes]
import { readFileSync } from 'node:fs';
import { createNodeFsMountHandler, loadNodeRuntime } from '@php-wasm/node';
import { PHP, setPhpIniEntries } from '@php-wasm/universal';

const [runtime, dist, documents, passes = '7'] = process.argv.slice(2);
const php = new PHP(await loadNodeRuntime(runtime, { emscriptenOptions: { processId: 1 } }));
try {
  await setPhpIniEntries(php, { memory_limit: '1G', 'opcache.enable': '0' });
  await php.mount('/dist', createNodeFsMountHandler(dist));
  php.writeFile('/bench.php', readFileSync(new URL('bench.php', import.meta.url)));
  php.writeFile('/args.json', JSON.stringify(['bench.php', '/dist', documents, passes]));
  const result = await php.run({ code: '<?php $argv = json_decode(file_get_contents("/args.json")); require "/bench.php";' });
  if (result.errors || result.exitCode !== 0) throw Error('PHP-WASM failed: ' + result.errors + result.text);
  process.stdout.write(result.text);
} finally {
  php.exit();
}
