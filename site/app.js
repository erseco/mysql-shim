const byId = id => document.getElementById(id);
const sql = byId('sql'), run = byId('run'), sample = byId('sample');
const result = byId('result'), status = byId('status'), trace = byId('trace');
const examples = [
  ['CONCAT', "SELECT CONCAT('#', id, ' ', title) AS label\nFROM book ORDER BY id", 'Compare CONCAT in MySQL with the || operator in SQLite.'],
  ['Book lookup', 'SELECT id, title FROM book WHERE id = 1', 'A simple lookup can go straight to SQLite.'],
  ['Pagination', 'SELECT title FROM book ORDER BY id LIMIT 1, 2', 'Skip the first book and return the next two. SQLite also accepts this MySQL syntax.'],
  ['Grouping', 'SELECT LENGTH(title) AS letters, COUNT(*) AS books\nFROM book GROUP BY LENGTH(title) ORDER BY letters', 'MySQL LENGTH counts bytes. Look for the BLOB cast that preserves this in SQLite.'],
  ['Missing values', "SELECT title, IFNULL(NULLIF(id, 1), 'missing') AS shelf\nFROM book ORDER BY id", 'NULLIF turns the first ID into NULL. IFNULL supplies a fallback.'],
  ['Self join', 'SELECT a.title, b.title AS next_title FROM book a\nLEFT JOIN book b ON b.id = a.id + 1 ORDER BY a.id', 'The last book has no successor. A left join keeps it in the results.'],
  ['Table structure', 'SHOW COLUMNS FROM book', 'Inspect the MySQL column metadata, which the translator keeps in its own tables.'],
  ['Update a row', "UPDATE book SET title = 'Odyssey' WHERE id = 1", 'Check the affected row count. The next run starts with the original titles.']
];
for (const [name] of examples) sample.add(new Option(name));
function resetOutput() {
  result.replaceChildren();
  trace.textContent = 'Run the query to see the SQL prepared by PDO.';
  byId('details').hidden = true;
  byId('outcome').textContent = 'SQLite';
  status.textContent = '';
}
sample.onchange = () => {
  const [,query,hint] = examples[sample.selectedIndex];
  sql.value = query;
  byId('hint').textContent = hint;
  resetOutput();
};
sample.onchange();
sql.oninput = () => {
  byId('hint').textContent = 'Custom query on book(id, title).';
  resetOutput();
};

// Ignore a trailing terminator and surrounding whitespace, never string contents.
const normalize = statement => statement.trim().replace(/;$/, '').trimEnd();
function showSQL(query, data) {
  const statements = data.trace;
  // A metadata lookup can end with COMMIT, and a statement without columns
  // with the translator's empty result. Keep both in the full trace without
  // presenting them as the translated query.
  const relevant = statements.filter(s =>
    !/^(?:BEGIN(?: TRANSACTION)?|COMMIT|ROLLBACK|PRAGMA _wp_sqlite_empty_result)$/i.test(normalize(s)));
  const prepared = relevant.at(-1) || statements.at(-1);
  const same = prepared && normalize(prepared) === normalize(query);
  const translated = data.routes.includes('translated');
  let label = translated ? 'Translated' : 'No SQL captured';
  if (same) label = 'Unchanged';
  else if (statements.length && !translated) label = 'Rewritten';
  byId('outcome').textContent = 'SQLite · ' + label;
  trace.textContent = prepared || 'No PDO statement captured.';
  byId('details').hidden = false;
  if (statements.length > 1) trace.title = 'Last relevant statement. Expand the PDO trace for all statements.';
  else trace.removeAttribute('title');
  byId('route').textContent = 'Engine counters: ' + (data.routes.join(', ') || 'none');
  byId('all').textContent = statements.join('\n\n');
  byId('summary').textContent = 'PDO trace (' + statements.length + ') and engine counters';
}

let worker;
run.onclick = () => {
  resetOutput();
  run.disabled = sql.disabled = sample.disabled = true;
  status.textContent = worker ? 'Running…' : 'Loading PHP-WASM…';
  trace.textContent = '…';
  const timer = setTimeout(() => fail('Timed out. Try again with a smaller query.'), 60000);
  function finish(message) {
    clearTimeout(timer);
    status.textContent = message;
    run.disabled = sql.disabled = sample.disabled = false;
  }
  function fail(message) {
    trace.textContent = 'Query failed.';
    worker?.terminate();
    worker = null;
    finish(message);
  }
  try {
    worker ??= new Worker('./worker.js', {type:'module'});
    worker.onerror = e => fail(e.message || 'Could not load PHP. Check your connection and retry.');
    worker.onmessage = ({data}) => {
      if (data.error) return fail(data.error);
      showSQL(sql.value, data);
      finish([data.ms.toFixed(2)+' ms', data.columns.length ? data.rows.length + (data.rows.length === 1 ? ' row' : ' rows') + ' shown (max 100)' : data.affected+' affected'].join(' · '));
      if (!data.columns.length) return;
      const table = document.createElement('table');
      for (const [i,row] of [data.columns,...data.rows].entries()) {
        const tr = table.insertRow();
        for (const value of row) {
          const cell = document.createElement(i ? 'td' : 'th');
          cell.textContent = value ?? 'NULL';
          tr.append(cell);
        }
      }
      result.append(table);
    };
    worker.postMessage(sql.value);
  } catch (e) { fail(e.message); }
};
sql.onkeydown = e => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') run.click(); };

