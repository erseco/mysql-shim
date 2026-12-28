import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const round = n => Math.round(n * 1000) / 1000;
const sum = list => list.reduce((total, n) => total + n, 0);
function distribution(values) {
  const sorted = values.slice().sort((a, b) => a - b);
  const mid = Math.floor(values.length / 2);
  const median = values.length % 2 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
  const mean = sum(values) / values.length;
  const sd = Math.sqrt(sum(values.map(n => (n - mean) ** 2)) / values.length);
  return { median: round(median), p95: round(sorted[Math.ceil(values.length * 0.95) - 1]), sd: round(sd) };
}
function totals(items) {
  const out = {};
  for (const item of items) {
    for (const [k, n] of Object.entries(item ?? {})) {
      out[k] = (out[k] ?? 0) + n;
    }
  }
  return out;
}

const files = process.argv.slice(2);
if (!files.length) throw Error('summary.mjs <one or more replay JSON files>');
const summaries = [];
let reference;
for (const file of files) {
  const { requests, ...run } = JSON.parse(readFileSync(file, 'utf8'));
  const { php, sqlite, opcache, sapi, opcacheShared, opcacheFileOnly, intBytes, extensionVersion, dbalDriver } = requests[0];
  const metrics = key => requests.map(r => r[key]);
  const statements = sum(metrics('statements'));
  const queryMs = sum(metrics('queryMs'));
  const calls = totals(requests.map(r => r.profile?.calls));
  const phaseMs = totals(requests.map(r => r.profile?.ms));
  const pct = {};
  if (Object.keys(phaseMs).length) {
    phaseMs.other = queryMs - sum(Object.values(phaseMs));
    for (const [phase, ms] of Object.entries(phaseMs)) {
      pct[phase] = round(100 * ms / queryMs);
      phaseMs[phase] = round(ms);
    }
  }
  if (run.verify) {
    const data = { sha256: run.sha256, database: run.database, results: requests.map(
      ({ answers, errors, transaction, stored }) => ({ answers, errors, transaction, stored })
    ) };
    reference ??= data;
    assert.equal(data.sha256, reference.sha256, 'Different workloads');
    assert.equal(data.database, reference.database, 'Different databases');
    assert.equal(data.results.length, reference.results.length, 'Different request counts');
    data.results.forEach((request, i) => {
      const expected = reference.results[i];
      assert.equal(request.answers.length, expected.answers.length);
      request.answers.forEach((answer, j) => assert.deepEqual(answer, expected.answers[j], 'Request ' + i + ', SQL ' + j));
      assert.equal(request.transaction, expected.transaction, 'Transaction ' + i);
      assert.deepEqual(request.errors, expected.errors);
      assert.deepEqual(request.stored, expected.stored);
    });
  }
  const samples = {};
  if (requests[0].samples?.schema) {
    for (const [phase, ns] of Object.entries(requests[0].samples)) {
      samples['setup.' + phase] = distribution(ns.map(n => n / 1000));
    }
    const rounds = requests.slice(2);
    for (const phase of Object.keys(rounds[0].samples)) {
      samples[phase] = distribution(rounds.flatMap(r => r.samples[phase].map(n => n / 1000)));
    }
  }
  summaries.push({
    ...run, php, sqlite, opcache, sapi, opcacheShared, opcacheFileOnly, intBytes, extensionVersion, dbalDriver, requests: requests.length,
    statements, rows: sum(metrics('rows')), errors: totals(metrics('errors')), stats: totals(metrics('stats')),
    autoloadMs: round(sum(metrics('autoloadMs'))), connectMs: round(sum(metrics('connectMs'))),
    queryMs: round(queryMs), statementsPerSecond: round(statements * 1000 / queryMs),
    requestQueryMs: distribution(metrics('queryMs')), wallMs: round(sum(metrics('wallMs'))),
    cpuMs: metrics('cpuMs').every(Number.isFinite) ? round(sum(metrics('cpuMs'))) : null,
    peakBytes: Math.max(...metrics('peakBytes')), linearBytes: requests.at(-1).linearBytes,
    calls, phaseMs, pct, samplesUs: samples,
  });
}
console.log(JSON.stringify(summaries, null, 2));
