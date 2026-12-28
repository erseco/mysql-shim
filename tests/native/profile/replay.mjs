import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { createReadStream, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { cpus, tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';

const [runtime, backend, source, database, trace, ...modules] = process.argv.slice(2);
if (![undefined, '0', '1', 'fields'].includes(process.env.VERIFY)) {
  throw Error('Expected VERIFY=0, 1 or fields');
}
const verify = process.env.VERIFY === 'fields' ? 'fields' : process.env.VERIFY === '1';
const opcache = process.env.OPCACHE === '1';
const wasm = runtime !== 'cli';
const vendor = process.env.DBAL_VENDOR;
if (vendor && !['library', 'accelerator', 'pdo', 'mysqlnd'].includes(backend)) {
  throw Error('DBAL requires the portable adapter, accelerator, PDO replacement or mysqlnd via PDO');
}
const dbal = vendor ? join(wasm ? '/dbal' : resolve(vendor), 'autoload.php') : null;
const accelerator = backend === 'accelerator' || process.env.ACCELERATED === '1';
const driver = ['pdo', 'mysqli', 'mysqlnd', 'mysqlnd-mysqli'].includes(backend);
if (!trace || !/^\w+$/.test(database) ||
    (!driver && !['library', 'wordpress', 'sqlite', 'cache', 'profile', 'accelerator', 'php-mysqli'].includes(backend)) ||
    (accelerator && !driver && backend !== 'accelerator' && backend !== 'php-mysqli') ||
    (accelerator || driver) !== (modules.length > 0)) {
  throw Error('replay.mjs cli|8.3 library|wordpress|sqlite|cache|profile|accelerator|pdo|mysqlnd|php-mysqli|mysqli|mysqlnd-mysqli <copy> <dbname> <trace.jsonl> [extension.so|manifest.json ...]');
}
// Different JSPI builds can have byte-identical manifests. Fingerprint the actual binaries.
const digest = file => createHash('sha256').update(readFileSync(file)).digest('hex');
const binaries = wasm ? modules.map(path => {
  const { artifacts } = JSON.parse(readFileSync(path, 'utf8'));
  const [artifact] = artifacts;
  if (artifacts.length !== 1 || artifact.phpVersion !== runtime || !/^[\w.-]+\.so$/.test(artifact.sourcePath)) {
    throw Error('Expected one local JSPI side module for PHP ' + runtime);
  }
  return join(dirname(path), artifact.sourcePath);
}) : modules;
const moduleSha256 = binaries.map(digest);
const entry = fileURLToPath(new URL('request.php', import.meta.url));
const dir = mkdtempSync(join(tmpdir(), 'bridge-'));
const copy = wasm ? '/copy' : resolve(source);
const requests = [];
const checksum = createHash('sha256');
let php, heap, runtimeMs;
try {
  if (wasm) {
    const { loadNodeRuntime } = await import('@php-wasm/node');
    const { PHP, setPhpIniEntries, __private__dont__use } = await import('@php-wasm/universal');
    const extensions = modules.map(path => ({ source: { format: 'manifest', manifestUrl: resolve(path) } }));
    const start = performance.now();
    php = new PHP(await loadNodeRuntime(runtime, { extensions, emscriptenOptions: { processId: 1 } }));
    await php.setSapiName('uwsgi');
    await setPhpIniEntries(php, {
      memory_limit: '1024M', 'opcache.enable': opcache ? '1' : '0', 'opcache.jit': '0',
      'opcache.file_cache': '/internal/shared/opcache', 'opcache.file_cache_only': '1',
      'opcache.file_update_protection': '0',
      ...(backend.startsWith('mysqlnd') ? { 'mysqli.allow_persistent': '0' } : {}),
    });
    runtimeMs = performance.now() - start;
    // The pinned runtime exposes linear memory only on its internal Emscripten object.
    heap = () => php[__private__dont__use]?.HEAPU8?.byteLength ?? null;
    function install(dir, dest) {
      php.mkdir(dest);
      for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const path = join(dir, entry.name);
        const target = dest + '/' + entry.name;
        if (entry.isDirectory()) install(path, target);
        else if (entry.isFile()) php.writeFile(target, readFileSync(path));
        else throw Error('Expected a standalone installation without symlinks');
      }
    }
    install(resolve(source), copy);
    if (vendor) install(resolve(vendor), '/dbal');
    php.mkdir('/session');
    php.chdir('/session');
    php.writeFile('/session/request.php', readFileSync(entry));
  }
  if (!wasm) writeFileSync(join(dir, 'request.php'), readFileSync(entry));
  const initialBytes = heap?.();
  let current, batch = [], metrics = [];
  async function run(last) {
    const input = JSON.stringify([backend, copy, database, verify, last, batch, metrics, accelerator, dbal]);
    if (wasm) php.writeFile('/session/batch.json', input);
    else writeFileSync(join(dir, 'batch.json'), input);
    const start = performance.now();
    const cpu = process.cpuUsage();
    let output;
    if (wasm) {
      const result = await php.run({ scriptPath: '/session/request.php' });
      if (result.errors || result.exitCode !== 0) throw Error('PHP-WASM request failed at batch ' + requests.length);
      output = result.text;
    } else {
      const flags = ['-d', 'memory_limit=1G', '-d', 'opcache.enable_cli=' + Number(opcache), '-d', 'opcache.jit=0'];
      if (backend.startsWith('mysqlnd')) flags.push('-d', 'mysqli.allow_persistent=0');
      for (const path of modules) flags.push('-d', 'extension=' + resolve(path));
      const child = spawnSync(process.env.PHP || 'php', [...flags, 'request.php'], {
        cwd: dir, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024,
      });
      if (child.error) throw child.error;
      if (child.stderr && process.env.SYNTHETIC_DEBUG === '1') process.stderr.write(child.stderr);
      if (child.status !== 0 || child.stderr) throw Error('PHP request failed at batch ' + requests.length + ' (' + (child.signal || child.status) + ')');
      output = child.stdout;
    }
    const wallMs = performance.now() - start;
    const used = process.cpuUsage(cpu);
    const data = JSON.parse(output);
    if (data.opcache !== opcache) throw Error('Requested OPcache mode is unavailable');
    if (data.statements !== batch.length) throw Error('Incomplete replay');
    if (wasm) data.cpuMs = (used.user + used.system) / 1000;
    requests.push({ ...data, wallMs, linearBytes: heap?.() });
    batch = [];
    metrics = [];
  }
  const stream = createReadStream(trace);
  stream.on('data', chunk => checksum.update(chunk));
  for await (const line of createInterface({ input: stream, crlfDelay: Infinity })) {
    const row = JSON.parse(line);
    if (typeof row.request !== 'string' || (!('sql' in row) && !('base64' in row))) {
      throw Error('Expected request and SQL from tests/workload/instrument.php');
    }
    if (current !== row.request && batch.length) await run(false);
    current = row.request;
    if (row.metric !== undefined) {
      if (!/^[a-zA-Z]+$/.test(row.metric)) throw Error('Invalid metric');
      metrics.push(row.metric);
    }
    batch.push(row.base64 ?? Buffer.from(row.sql).toString('base64'));
  }
  if (!batch.length) throw Error('Empty trace');
  await run(true);
  if (accelerator && !requests.some(r => r.extension?.scans || r.extension?.classifications || r.extension?.connections)) {
    throw Error('Loaded accelerator did no work in this session');
  }
  if (binaries.some((file, i) => digest(file) !== moduleSha256[i])) throw Error('Module changed during replay');
  console.log(JSON.stringify({
    runtime, backend, database, verify: Boolean(verify), accelerator,
    dbal: Boolean(vendor), moduleSha256, manifestSha256: wasm ? modules.map(digest) : undefined,
    cpu: cpus()[0].model, node: process.version,
    sha256: checksum.digest('hex'), runtimeMs, initialBytes, requests,
  }));
} finally {
  php?.exit();
  rmSync(dir, { recursive: true, force: true });
}
