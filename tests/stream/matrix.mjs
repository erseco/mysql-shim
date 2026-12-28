import { spawnSync } from 'node:child_process';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const [runtime, dist, rows, bytes, rounds = '1', bridge, session, ...modules] = process.argv.slice(2);
const cli = runtime === 'cli';
if (!bytes || !/^[1-9]\d*$/.test(rounds) || (bridge && (!session || !modules.length))) {
  throw Error('matrix.mjs cli|8.3 <copy> <rows> <bytes per row> [rounds] [#44 copy Session.php extension.so|manifests...]');
}
const delegate = process.env.DELEGATED_SESSION;
if (delegate && (!bridge || resolve(delegate) === resolve(session))) {
  throw Error('Delegation needs the cursor plugin and a separate session for the portable distribution');
}
const modes = process.env.MODES?.split(',') ?? [
  'buffered', 'cursor', 'generator', 'batch', 'translated', 'pdo', ...(bridge ? ['mysqlnd', 'mysqlnd-buffered'] : []),
  ...(delegate ? ['delegated'] : []),
];
const passes = process.env.PASSES ?? '1';
const runner = fileURLToPath(new URL(cli ? 'bench.php' : 'wasm.mjs', import.meta.url));
let digest;
for (let round = 1; round <= Number(rounds); ++round) {
  // Reverse each pair and rotate the starting mode for the next pair.
  const shift = Math.floor((round - 1) / 2) % modes.length;
  const order = [...modes.slice(shift), ...modes.slice(0, shift)];
  if (round % 2 === 0) order.reverse();
  for (const label of order) {
    const delegated = label === 'delegated';
    const mode = delegated ? 'mysqlnd' : label;
    const mysqlnd = mode.startsWith('mysqlnd');
    const portable = mode === 'buffered' ? process.env.BASELINE ?? dist : dist;
    const copy = mysqlnd && !delegated ? bridge : portable;
    const inputs = [resolve(copy), mode, rows, bytes, passes, mysqlnd ? resolve(delegated ? delegate : session) : ''];
    const extra = mysqlnd ? modules.map(path => resolve(path)) : [];
    const child = cli
      ? spawnSync(process.env.PHP || 'php', [
        '-d', 'memory_limit=1G', '-d', 'opcache.enable_cli=0', '-d', 'mysqli.allow_persistent=0',
        ...extra.flatMap(file => ['-d', 'extension=' + file]), runner, ...inputs,
      ], { encoding: 'utf8' })
      : spawnSync(process.execPath, [...process.execArgv, runner, runtime, ...inputs, ...extra], { encoding: 'utf8' });
    if (child.error) throw child.error;
    if (child.status !== 0 || child.stderr) throw Error(mode + ' failed: ' + (child.stderr || child.signal || child.stdout));
    const samples = child.stdout.trim().split('\n').map(line => JSON.parse(line));
    if (samples.length !== Number(passes)) throw Error('Incomplete export sequence');
    for (const sample of samples) {
      digest ??= sample.digest;
      if (sample.mode !== mode || !digest || digest !== sample.digest) throw Error('Backend or ordered result mismatch');
      console.log(JSON.stringify({ runtime, round, ...sample, mode: label }));
    }
  }
}
