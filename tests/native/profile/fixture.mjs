// A deterministic fixture for the cases where the private application traces cannot be shared.
// The first request builds the database. Discard round 0 as warm-up.
import { once } from 'node:events';

const n = Number(process.argv[2] ?? 1000);
const rounds = Number(process.argv[3] ?? 30);
if (![100, 1000, 10000, 100000].includes(n) || !Number.isInteger(rounds) || rounds < 1) {
  throw Error('fixture.mjs 100|1000|10000|100000 [rounds]');
}
let request = 'setup';
async function emit(metric, sql) {
  if (!process.stdout.write(JSON.stringify({ request, metric, sql }) + '\n')) await once(process.stdout, 'drain');
}

await emit('schema', 'CREATE TABLE entries (id INTEGER PRIMARY KEY, label VARCHAR(100) NOT NULL, score INT NOT NULL)');
await emit('index', 'CREATE INDEX entries_score ON entries (score)');
await emit('begin', 'BEGIN');
const labels = ['niño', 'Niño', 'Árbol', 'Zürich', 'Straße', 'Αθήνα', 'القاهرة'];
for (let first = 1; first <= n; first += 100) {
  const values = Array.from({ length: 100 }, (_, i) => {
    const k = first + i;
    return '(' + k + ", '" + labels[k % labels.length] + ' ' + k + "', " + (k * 73 % 997) + ')';
  });
  await emit('insertBatch', 'INSERT INTO entries VALUES ' + values.join(','));
}
await emit('commit', 'COMMIT');
await emit('alter', 'ALTER TABLE entries ADD COLUMN active INT NOT NULL DEFAULT 1');
for (let i = 0; i <= rounds; i++) {
  request = 'round' + i;
  const id = (i * 43 % n) + 1;
  await emit('primary', 'SELECT id, label FROM entries WHERE id = ' + id);
  await emit('indexed', 'SELECT id FROM entries WHERE score = ' + (id * 73 % 997) + ' ORDER BY id');
  await emit('join', 'SELECT a.id, b.label FROM entries a JOIN entries b ON a.id=b.id WHERE a.id=' + id);
  await emit('group', 'SELECT score, COUNT(*) FROM entries GROUP BY score ORDER BY score');
  await emit('numeric', 'SELECT id FROM entries ORDER BY score, id');
  await emit('text', 'SELECT id FROM entries ORDER BY label, id');
  await emit('rows', 'SELECT * FROM entries ORDER BY id');
  await emit('begin', 'BEGIN');
  await emit('insert', "INSERT INTO entries (id, label, score) VALUES (" + (n + 1) + ", 'temporary', 42)");
  await emit('update', 'UPDATE entries SET score = score + 1 WHERE id=' + id);
  await emit('delete', 'DELETE FROM entries WHERE id=' + (n + 1));
  await emit('rollback', 'ROLLBACK');
  await emit('verify', 'SELECT COUNT(*), SUM(score), SUM(active) FROM entries');
}
