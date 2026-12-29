const byId = id => document.getElementById(id);
const sql = byId('sql'), run = byId('run'), sample = byId('sample');
const result = byId('result'), status = byId('status'), trace = byId('trace');
const examples = [sql.value, "SELECT CONCAT('#', id, ' ', title) AS label FROM book ORDER BY id", 'SHOW COLUMNS FROM book'];
sample.onchange = () => { sql.value = examples[sample.selectedIndex]; };
let worker;
run.onclick = () => {
  run.disabled = sql.disabled = sample.disabled = true;
  status.textContent = worker ? 'Running…' : 'Loading PHP-WASM…';
  result.replaceChildren();
  trace.textContent = '';
  const timer = setTimeout(() => fail('Timed out. Try again with a smaller query.'), 60000);
  function finish(message) {
    clearTimeout(timer);
    status.textContent = message;
    run.disabled = sql.disabled = sample.disabled = false;
  }
  function fail(message) {
    worker?.terminate();
    worker = null;
    finish(message);
  }
  try {
    worker ??= new Worker('./worker.js', {type:'module'});
    worker.onerror = e => fail(e.message || 'Could not load PHP. Check your connection and retry.');
    worker.onmessage = ({data}) => {
      if (data.error) return fail(data.error);
      finish([data.routes.join(', '), data.ms.toFixed(2)+' ms', data.columns.length ? 'Showing up to 100 rows' : data.affected+' affected'].join(' · '));
      trace.textContent = data.trace.join('\n\n') || 'No PDO statements captured for this query.';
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
