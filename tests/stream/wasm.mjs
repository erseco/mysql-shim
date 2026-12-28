import { readFileSync } from 'node:fs';
import { createNodeFsMountHandler, loadNodeRuntime } from '@php-wasm/node';
import { PHP, setPhpIniEntries, __private__dont__use } from '@php-wasm/universal';

const [runtime, dist, mode, rows, ...options] = process.argv.slice(2);
const [bytes, passes, session, ...manifests] = options;
const easyadmin = mode === 'easyadmin';
const verify = process.env.VERIFY === '1' || rows === 'restore';
const limit = process.env.VERIFY_LIMIT ?? '1G';
if (limit !== '1G' && (!verify || limit !== '32M')) throw Error('Use VERIFY_LIMIT=32M with VERIFY=1');
const extensions = manifests.map(manifestUrl => ({ source: { format: 'manifest', manifestUrl } }));
const php = new PHP(await loadNodeRuntime(runtime, { extensions, emscriptenOptions: { processId: 1 } }));
try {
  await setPhpIniEntries(php, { memory_limit: limit, 'opcache.enable': '0', 'mysqli.allow_persistent': '0' });
  await php.mount('/dist', createNodeFsMountHandler(dist));
  if (easyadmin) {
    const [omeka, backup, backend] = options;
    await php.mount('/omeka', createNodeFsMountHandler(omeka));
    php.writeFile('/DatabaseBackup.php', readFileSync(backup));
    php.writeFile('/args.json', JSON.stringify(['easyadmin.php', '/dist', '/omeka', '/DatabaseBackup.php', rows, backend]));
  } else {
    if (session) php.writeFile('/Session.php', readFileSync(session));
    php.writeFile('/args.json', JSON.stringify(['bench.php', '/dist', mode, rows, bytes, passes, '/Session.php']));
  }
  php.writeFile('/bench.php', readFileSync(new URL(easyadmin ? 'easyadmin.php' : 'bench.php', import.meta.url)));
  const measurements = [];
  let before;
  // Sample only outside the timed PHP loop. Linear memory includes SQLite and the loaded runtime.
  php.onMessage(signal => {
    if (verify) {
      if (signal === 'ready') before = true;
      else if (signal === 'finished' && before) {
        measurements.push({});
        before = false;
      } else throw Error('Unexpected measurement boundary');
      return;
    }
    const linearBytes = php[__private__dont__use].HEAPU8.byteLength;
    if (signal === 'ready') {
      before = { linearBytes, cpu: process.cpuUsage() };
    } else if (signal === 'finished') {
      const cpu = process.cpuUsage(before.cpu);
      measurements.push({
        initialLinearBytes: before.linearBytes, linearBytes,
        cpuMs: (cpu.user + cpu.system) / 1000, processPeakBytes: process.resourceUsage().maxRSS * 1024,
      });
    } else throw Error('Unexpected measurement boundary');
  });
  const result = await php.run({
    code: '<?php if (ini_get("memory_limit") !== "' + limit + '") throw new RuntimeException("Unexpected PHP limit"); ' +
      'putenv("VERIFY=' + Number(verify) + '"); $argv = json_decode(file_get_contents("/args.json")); require "/bench.php";',
  });
  if (result.errors || result.exitCode !== 0) throw Error('PHP-WASM failed: ' + result.errors + result.text);
  const samples = result.text.trim().split('\n').map(line => JSON.parse(line));
  if (rows !== 'restore' && measurements.length !== samples.length) throw Error('Missing PHP-WASM memory sample');
  samples.forEach((sample, index) => console.log(JSON.stringify({ ...sample, ...measurements[index] })));
} finally {
  php.exit();
}
