import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [runtime, copy, instrumented, cached, dbalVendor] = process.argv.slice(2);
const here = path => fileURLToPath(new URL(path, import.meta.url));
function replay(backend, path, extra = {}) {
  const output = execFileSync(process.execPath, [
    here('replay.mjs'), runtime, backend, path, 'sampledb', here('sample.jsonl'),
  ], { env: { ...process.env, VERIFY: '1', ...extra } });
  const { requests } = JSON.parse(output);
  for (const r of requests) {
    assert.equal(r.opcacheShared || r.opcacheFileOnly, process.env.OPCACHE === '1');
    assert.equal(r.sapi === 'cli', runtime === 'cli');
  }
  assert.deepEqual(requests.map(r => r.statements), [5, 4]);
  assert.deepEqual(requests.map(r => r.rows), [0, 6]);
  assert.deepEqual(requests.map(r => r.transaction), [false, false]);
  assert.deepEqual(requests[1].errors, { '23000/1062': 1 });
  assert.deepEqual(requests[1].answers[0], requests[1].answers[3]);
  assert.ok(requests[1].stats.direct && requests[1].stats.translated);
  assert.ok(Object.keys(requests[1].stored).length > 0);
  if (runtime !== 'cli') assert.ok(requests[1].linearBytes > 0);
  return requests;
}
const plain = replay('library', copy);
const invalid = spawnSync(process.execPath, [here('replay.mjs')], { env: { ...process.env, VERIFY: 'field' } });
assert.notEqual(invalid.status, 0);
assert.match(invalid.stderr.toString(), /Expected VERIFY/);
const parts = replay('library', copy, { VERIFY: 'fields' });
assert.deepEqual(parts[1].stored, plain[1].stored);
assert.ok(parts[1].answers[0].length === 4 && parts[1].answers[0].every(hash => /^[a-f0-9]{64}$/.test(hash)));
assert.equal(parts[1].answers[2], plain[1].answers[2]);
if (dbalVendor) {
  const dbal = replay('library', copy, { DBAL_VENDOR: dbalVendor });
  assert.equal(dbal[0].dbalDriver, 'MysqlSqliteBridge\\Doctrine\\Dbal2\\Connection');
  assert.deepEqual(dbal[1].stored, plain[1].stored);
}
const portable = replay('php-mysqli', copy);
assert.deepEqual(portable[1].stored, plain[1].stored);
const measured = replay('profile', instrumented);
const reuse = replay('cache', cached);
assert.equal(reuse[1].stats.statementHits, 1);
for (const [i, request] of measured.entries()) {
  assert.deepEqual(request.answers, plain[i].answers);
  assert.deepEqual(reuse[i].answers, plain[i].answers);
  assert.deepEqual(reuse[i].stored, plain[i].stored);
  assert.deepEqual(request.stored, plain[i].stored);
  assert.deepEqual(request.stats, plain[i].stats);
  assert.ok(request.profile.calls.prepare > 0);
  assert.ok(request.profile.ms.scan > 0);
  assert.equal(plain[i].profile, null);
}
// The metric index belongs to the outer statement loop, independent of the number of columns.
const work = mkdtempSync(join(tmpdir(), 'sqlite-metrics-'));
try {
  // SQLite may recompile a SELECT while PDO still holds the old column names.
  const rename = join(work, 'rename.jsonl');
  const select = 'SELECT * FROM aliases ORDER BY n';
  const bound = "SELECT * FROM aliases WHERE n = '1'";
  writeFileSync(rename, [
    'CREATE TABLE aliases (n INT PRIMARY KEY, label VARCHAR(50))',
    "INSERT INTO aliases VALUES (1.0, 'a')", select, select, bound, bound.replace("'1'", "'01'"),
    'ALTER TABLE aliases RENAME COLUMN label TO name', select, bound, bound.replace("'1'", '1'),
  ].map(sql => JSON.stringify({ request: 'one', sql })).join('\n'));
  const checkRename = (name, dir) => JSON.parse(execFileSync(process.execPath, [
    here('replay.mjs'), runtime, name, dir, 'sampledb', rename,
  ], { env: { ...process.env, VERIFY: '1' } })).requests[0];
  const fresh = checkRename('library', copy);
  const diagnostic = checkRename('profile', instrumented);
  assert.deepEqual(diagnostic.answers, fresh.answers);
  const counters = diagnostic.profile.calls;
  assert.ok(counters.pass0 >= 1);
  if (counters.needsPass) {
    assert.equal(counters['walker:INSERT:changed:roundOrAssign'], 1);
    if (counters.listedValue) assert.equal(counters.listedValue, 2);
  }
  const reused = checkRename('cache', cached);
  assert.deepEqual(fresh.errors, []);
  assert.equal(fresh.answers[2], fresh.answers[4]);
  assert.equal(fresh.answers[4], fresh.answers[5]);
  assert.notEqual(fresh.answers[2], fresh.answers[7]);
  assert.equal(fresh.answers[7], fresh.answers[8]);
  assert.equal(fresh.answers[8], fresh.answers[9]);
  assert.equal(reused.stats.statementHits, 1);
  assert.deepEqual(reused.answers, fresh.answers);
  const trace = join(work, 'sample.jsonl');
  writeFileSync(trace, execFileSync(process.execPath, [here('fixture.mjs'), '100', '1']));
  const { requests } = JSON.parse(execFileSync(process.execPath, [
    here('replay.mjs'), runtime, 'sqlite', copy, 'sampledb', trace,
  ]));
  assert.equal(requests[0].samples.insertBatch.length, 1);
  assert.equal(requests[1].samples.primary.length, 1);
  assert.equal(requests[2].samples.rows.length, 1);
  assert.equal(requests[2].samples.verify.length, 1);
} finally {
  rmSync(work, { recursive: true, force: true });
}
console.log('PASS', runtime, plain[0].php, plain[0].sqlite, 'integer bytes', plain[0].intBytes);
