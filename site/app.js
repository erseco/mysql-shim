const byId = id => document.getElementById(id);
const el = (tag, props = {}, ...children) => {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children);
  return node;
};
const count = (n, one, many = one + 's') => n.toLocaleString('en') + ' ' + (n === 1 ? one : many);

const COLUMNS = ['id', 'title', 'city', 'days', 'borrowed'];
const START = [
  [1, 'Don Quijote', 'Málaga', '28', '2026-10-04'], [2, 'Niebla', 'Sevilla', '12', '2026-10-19'],
  [3, 'Nada', 'Cádiz', '21', '2026-11-02'], [4, 'La Regenta', 'Málaga', '35', '2026-11-11'],
  [5, 'Marianela', 'Sevilla', '7', '2026-11-25'], [6, 'El Camino', 'Las Palmas', '16', '2026-12-03'],
  [7, 'La Colmena', 'Málaga', '9', '2026-12-14'], [8, 'Tormento', 'Cádiz', '24', '2026-12-18']
];
/** What the button says, what it asks in plain words, and the query. */
const SAMPLES = [
  ['Loans by city', 'How many books has each city borrowed in the last 60 days, and which ones?', "SELECT city, COUNT(*) AS loans,\n       GROUP_CONCAT(title ORDER BY title\n                    SEPARATOR ', ') AS titles\nFROM loan\nWHERE borrowed >= DATE_SUB('2026-12-31',\n                           INTERVAL 60 DAY)\nGROUP BY city\nORDER BY loans DESC, city"],
  ['Málaga without the accent', 'Which books are in Málaga? Somebody typed it without the accent.', "SELECT title, city\nFROM loan\nWHERE city LIKE 'malaga'"],
  ['Days by month', 'How many days of loan does each month add up to?', "SELECT DATE_FORMAT(borrowed, '%Y-%m') AS month,\n       SUM(days) AS days\nFROM loan\nGROUP BY month\nORDER BY month"],
  ['Book number 3', 'Which book has the number 3?', 'SELECT title, city\nFROM loan\nWHERE id = 3'],
  ['Give Sevilla 14 days', 'This one changes the data: all the loans of Sevilla will last 14 days. Run it twice.', "UPDATE loan\nSET days = 14\nWHERE city = 'Sevilla'"],
  ['What columns are there?', 'What can the table store, and in which format?', 'SHOW COLUMNS FROM loan'],
  ['A setting of the server', 'How large can a question to the server be? There is no server, but applications ask.', "SHOW VARIABLES LIKE 'max_allowed_packet'"]
];

/** What to say of a change: when SQLite gets the first and the query has the second, that this became that, and why. */
const REASONS = [
  [/_wp_sqlite_tmp_/, /\bALTER\b/i, 'ALTER TABLE', 'a new table', 'SQLite can hardly change how a table is made. So the bridge makes a new one, copies the rows and deletes the old one.'],
  [/_wp_sqlite_mysql_information_schema/, /./, 'SHOW COLUMNS', 'a table of the bridge', 'SQLite does not remember that a column was a VARCHAR(80). The bridge writes it down in a table of its own.'],
  [/GROUP_CONCAT/i, /\bSEPARATOR\b/i, "SEPARATOR ', '", "GROUP_CONCAT(…, ', ' …)", 'Both can put several texts in a list, but each one writes the comma in a different place.'],
  [/\bDATE(TIME)?\s*\(/i, /\bINTERVAL\b/i, 'INTERVAL 60 DAY', "DATE(…, '-60 DAY')", 'SQLite does not know INTERVAL. It goes back in time with a text such as “-60 DAY”.'],
  [/\bSTRFTIME\b/i, /\bDATE_FORMAT\b/i, "DATE_FORMAT(date, '%Y')", "STRFTIME('%Y', date)", 'The same job with another name, and the date goes last.'],
  [/\|\|/, /\bCONCAT\s*\(/i, 'CONCAT(a, b)', 'a || b', 'In SQLite two bars join two texts.'],
  [/\bOCTET_LENGTH\b/i, /(?<!CHAR_)\bLENGTH\s*\(/i, 'LENGTH(text)', 'OCTET_LENGTH(text)', 'The same word means two things: LENGTH counts bytes in MySQL, and letters in SQLite.'],
  [/\bmysql_char_length\b/i, /\bCHAR(ACTER)?_LENGTH\b/i, 'CHAR_LENGTH(text)', 'mysql_char_length(text)', 'The bridge counts every character, including those after a zero byte.'],
  [/\bLENGTH\b/i, /\bCHAR(ACTER)?_LENGTH\b/i, 'CHAR_LENGTH(bytes)', 'LENGTH(bytes)', 'SQLite counts the bytes in a binary string.'],
  [/\bCASE\b/i, /\bIF\s*\(/i, 'IF(a, b, c)', 'CASE WHEN a THEN b ELSE c END', 'The same choice, written in the way that every version of SQLite understands.'],
  [/\bON CONFLICT\b/i, /\bON\s+DUPLICATE\b/i, 'ON DUPLICATE KEY UPDATE', 'ON CONFLICT DO UPDATE SET', 'The same idea in other words: if the row is already there, change it.'],
  [/\bWHERE id = \?/i, /\bWHERE id = -?\d+\b/i, 'id = number', 'id = ?', 'SQLite receives the number separately so it can reuse the same statement for another book.'],
  [/mysql_(?:fold|pattern)/i, /./, 'Málaga', 'malaga', 'The bridge uses the column’s collation to ignore case and accents when matching or sorting this text.'],
  [/COLLATE `?NOCASE/i, /./, 'CIUDAD = ciudad', 'COLLATE NOCASE', 'This tells SQLite not to mind capital letters, as MySQL does.'],
  [/ IS \(\+\(/, /\bUPDATE\b/i, 'WHERE …', '… AND NOT (already so)', 'MySQL says how many rows have really changed. SQLite also counts the ones that were already like that, so the bridge leaves them out.'],
  [/\* 1\.0 \//, /\//, '7 / 2 = 3.5', '7 * 1.0 / 2', 'SQLite divides whole numbers without decimals, and says 3. The bridge asks for the decimals, as MySQL does.'],
  [/mysql_round/, /./, '3.5 → 4', 'mysql_round(…)', 'A column of whole numbers cannot keep 3.5. MySQL rounds it, and so does the bridge.'],
  [/mysql_store_datetime/, /./, "'2026-12-20'", 'mysql_store_datetime(…)', 'The bridge checks that the date exists before it stores it, as MySQL does.']
];

/** The errors of MySQL that are easy to get in the table, in plain words. */
const MISTAKES = {1366: 'that is not a number', 1406: 'the text is too long for this column', 1292: 'that date does not exist'};

/* The table */

let rows = structuredClone(START);
const grid = byId('grid').tBodies[0];
function drawGrid() {
  grid.replaceChildren(...rows.map(row => el('tr', {},
    Object.assign(el('th', {}, String(row[0])), {scope: 'row'}),
    ...COLUMNS.slice(1).map((column, i) => {
      const input = el('input', {value: row[i + 1], autocomplete: 'off', oninput() { row[i + 1] = input.value; edited(); }});
      input.setAttribute('aria-label', column + ' of row ' + row[0]);
      return el('td', {}, input);
    }),
    el('td', {}, el('button', {type: 'button', ariaLabel: 'Remove row ' + row[0], onclick() { rows = rows.filter(r => r !== row); drawGrid(); edited(); byId('add').focus(); }}, '×'))
  )));
}
byId('add').onclick = () => {
  rows.push([Math.max(0, ...rows.map(row => row[0])) + 1, 'Platero y yo', 'Huelva', '10', '2026-12-20']);
  drawGrid();
  grid.lastChild.querySelector('input').focus();
  edited();
};
byId('reset').onclick = () => { rows = structuredClone(START); drawGrid(); edited(); };

function showRejected(rejected) {
  for (const input of grid.querySelectorAll('[aria-invalid]')) input.removeAttribute('aria-invalid');
  byId('rejected').replaceChildren(...rejected.map(({id, errno, message}) => {
    // The error of a date does not always say its column, and there is only one.
    const column = errno === 1292 ? COLUMNS.indexOf('borrowed') : COLUMNS.findIndex(name => message.includes('loan.' + name) || message.includes("'" + name + "'"));
    const row = rows.findIndex(r => r[0] === id);
    if (column > 0 && row >= 0) grid.rows[row].cells[column].firstChild.setAttribute('aria-invalid', 'true');
    return el('p', {className: 'error'}, el('strong', {}, 'Row ' + id + ' is not stored: ' + (MISTAKES[errno] ?? message) + '.'), ' MySQL does the same, with error ' + errno + '. SQLite alone would keep it without a word.');
  }));
  if (!rejected.length) byId('rejected').append(el('p', {className: 'note'}, 'Click on any cell to change it. Try a mistake too: write a word in days, or a date that does not exist.'));
}

/* The two statements */

/** Words, texts, spaces and signs. A backslash escapes a quote in MySQL and is one more letter in SQLite. */
const tokens = (sql, mysql) => sql.match(mysql
  ? /'(?:[^'\\]|\\[^]|'')*'|"(?:[^"\\]|\\[^]|"")*"|`[^`]*`|[\p{L}\p{N}_$@]+|\s+|\|\||<=>|<>|<<|>>|->>?|[<>!=]=|[^]/gu
  : /'(?:[^']|'')*'|"(?:[^"]|"")*"|`[^`]*`|[\p{L}\p{N}_$@]+|\s+|\|\||<>|<<|>>|->>?|[<>!=]=|[^]/gu) ?? [];
const isSpace = token => /^\s+$/.test(token);

/** The positions of the tokens of `after` that are not in `before`, by their longest common subsequence, and whether some of `before` are not in `after`. */
function compare(before, after) {
  const same = token => /^['"]/.test(token) ? "'" + token.slice(1, -1) : token.replaceAll('`', '').toLowerCase();
  const words = list => list.map((token, i) => [same(token), i]).filter(([, i]) => !isSpace(list[i]));
  const a = words(before), b = words(after);
  const marked = new Set(b.map(([, i]) => i));
  // ponytail: quadratic, so a very long statement goes without marks. Myers' algorithm if somebody needs them.
  if (a.length * b.length > 4e6) return {marks: new Set(), tooLong: true};
  const best = Array.from({length: a.length + 1}, () => new Uint16Array(b.length + 1));
  for (let i = a.length - 1; i >= 0; i--) {
    for (let j = b.length - 1; j >= 0; j--) best[i][j] = a[i][0] === b[j][0] ? best[i + 1][j + 1] + 1 : Math.max(best[i + 1][j], best[i][j + 1]);
  }
  for (let i = 0, j = 0; i < a.length && j < b.length;) {
    if (a[i][0] === b[j][0]) { marked.delete(b[j][1]); i++; j++; }
    else if (best[i + 1][j] >= best[i][j + 1]) i++;
    else j++;
  }
  return {marks: marked, removed: best[0][0] < a.length};
}

/** The translator puts a space around everything. Take out the ones that nobody would write, and start a line for each clause. */
function tidy(list) {
  const words = list.filter(token => !isSpace(token));
  let depth = 0;
  return words.flatMap((token, i) => {
    const last = words[i - 1];
    if (token === '(') depth++;
    if (token === ')') depth--;
    if (i === 0) return [token];
    if (last === ';') return ['\n', token];
    if (depth === 0 && /^(FROM|WHERE|GROUP|HAVING|ORDER|LIMIT|SET|UNION)$/i.test(token)) return ['\n', token];
    const call = token === '(' && /^[\w`]+$/.test(last) && !/^(AS|IN|AND|OR|NOT|ON|WHEN|THEN|ELSE|BY|SELECT|FROM|WHERE|VALUES|SET|LIKE|IS|EXISTS|CHECK|KEY)$/i.test(last);
    return call || /^[,).;]$/.test(token) || /^[(.]$/.test(last) ? [token] : [' ', token];
  });
}

function showStatement(query, {route, statement, trace, error}) {
  for (const step of byId('path').children) {
    step.classList.toggle('on', step.dataset.route === route);
    step.setAttribute('aria-current', String(step.dataset.route === route));
  }
  const mine = tokens(query.trim().replace(/;$/, ''), true);
  let theirs = tokens((statement ?? '').replace(/;$/, ''), false);
  const {marks, removed, tooLong} = compare(mine, theirs.filter(token => !isSpace(token)));
  if (route === 'translated') theirs = tidy(theirs);
  let word = 0, run = null;
  const pieces = [];
  for (const token of theirs) {
    const marked = isSpace(token) ? run?.marked && marks.has(word) : marks.has(word++);
    if (run?.marked === marked) run.text += token;
    else pieces.push(run = {marked, text: token});
  }
  byId('statement').replaceChildren(...pieces.map(({marked, text}) => marked ? el('mark', {}, text) : text));
  if (!statement) {
    byId('statement').textContent = error ? 'There is an error in the question. The answer below says which one.'
      : route === 'canned' ? 'Nothing. SQLite does not even know that somebody asked.' : 'Several small steps. Open the list to see them.';
  }

  const reasons = marks.size ? REASONS.filter(([lite, my]) => lite.test(statement) && my.test(query)) : [];
  byId('changes').replaceChildren(...reasons.map(([,, from, to, why]) => el('div', {},
    el('mark', {className: 'my'}, from), ' → ', el('mark', {}, to), el('p', {}, why))));
  if (!reasons.length) {
    byId('changes').append(el('p', {}, !statement
      ? error ? 'There is nothing to compare.' : route !== 'canned' ? 'What is one order in MySQL takes several here.' : 'There is nothing to translate. Many applications ask the same things about the server when they start, and the bridge knows what to answer.'
      : marks.size ? 'The bridge has written the marked words so that SQLite does the same as MySQL.'
      : tooLong ? 'It is too long to compare it here word by word.'
      : removed ? 'The bridge has taken out some words that mean nothing to SQLite.'
      : 'It is not. Both databases understand this in the same way, so the bridge does not touch it.'));
  }
  byId('more').hidden = !trace.length;
  byId('more').firstChild.textContent = trace.length === 1 ? 'See the only thing that the bridge sent' : 'See the ' + trace.length + ' things that the bridge sent the first time';
  byId('trace').textContent = trace.map(sql => sql.trim()).join('\n\n');
}

/* The answers */

const says = (kind, {columns, count: n, affected}) => columns.length ? count(n, 'row') : kind === 'write' ? count(affected, 'row') + ' changed' : 'done';
const table = ({columns, rows: lines}) => el('div', {className: 'scroll'}, el('table', {},
  el('thead', {}, el('tr', {}, ...columns.map(name => Object.assign(el('th', {}, name), {scope: 'col'})))),
  el('tbody', {}, ...lines.map(line => el('tr', {}, ...line.map(value => el('td', {}, value === null ? 'NULL' : String(value))))))));

/** Bars for [name, value, what to write, class]. */
const bars = list => {
  const top = Math.max(...list.map(([, value]) => value)) || 1;
  return el('div', {className: 'bars'}, ...list.flatMap(([name, value, text, className = '']) => {
    const bar = el('i', {className});
    bar.style.setProperty('--part', value / top);
    return [el('span', {}, name), el('div', {}, bar, text)];
  }));
};

/** 60 and 60.00 are the same number. */
const value = cell => cell !== null && cell !== '' && !isNaN(cell) ? Number(cell) : cell;
const lines = list => list.map(row => JSON.stringify(row.map(value)));
const equal = (a, b, sorted = true) => String(sorted ? lines(a) : lines(a).sort()) === String(sorted ? lines(b) : lines(b).sort());

function showAnswers(query, {kind, result, error, table: mine, alone, rejected}) {
  byId('answer').textContent = 'The answer, with the bridge: ' + (error ? 'an error' : says(kind, result));
  byId('result').replaceChildren(error ? el('p', {className: 'error'}, error.errno ? el('strong', {}, 'MySQL error ' + error.errno + ': ') : '', error.message)
    : result.rows.length ? table(result)
    : el('p', {}, result.columns.length ? 'There is nothing like that in the table.' : kind !== 'read' && !mine ? 'It is done, but the table is now too long or too different to show it here.' : kind === 'write' ? 'Look at the table above: it has the new data.' : 'It is done, and there is nothing to show. The next question starts again with the table above.'));
  if (result?.count > result?.rows.length) byId('result').append(el('p', {className: 'note'}, 'These are the first ' + result.rows.length + '.'));

  byId('alone').textContent = 'Without the bridge: ' + (alone.error ? 'an error' : says(kind, alone));
  const alike = !alone.error && result && says(kind, alone) === says(kind, result) && equal(alone.rows, result.rows, /\bORDER\s+BY\b/i.test(query));
  // A write can say the same and leave something else.
  const left = mine && alone.table ? alone.table.filter(row => !mine.some(other => equal([other], [row]))) : [];
  const same = alike && (kind === 'read' || !left.length);
  byId('without').replaceChildren(...alone.error ? [el('p', {}, 'SQLite gets the question in MySQL and does not understand it:'), el('p', {className: 'error'}, alone.error)]
    : kind === 'other' && !left.length ? [el('p', {}, 'SQLite accepts it too.')]
    : same ? [el('p', {}, String(alone.rows.toSorted()) === String(result.rows.toSorted()) ? 'The same answer. Here the bridge was not needed.' : 'The same numbers, but the bridge writes the decimals as MySQL does.')]
    : [...alone.rows.length ? [table({...alone, rows: alone.rows.slice(0, 5)})] : [],
      ...kind !== 'read' && left.length ? [el('p', {}, 'This is what it stores, and the bridge does not:'), table({columns: COLUMNS, rows: left.slice(0, 5)})] : [],
      el('p', {}, rejected.length ? 'SQLite has also stored the rows with mistakes.'
        : 'The answer is another one, and SQLite does not warn you. The application would believe it.')]);

  // A name in the first column and a number in another make a chart.
  const at = result?.columns.length > 1 && result.rows.length > 1 && result.rows.length <= 12
    ? result.columns.findIndex((_, i) => i && result.rows.every(row => /^\d+(\.\d+)?$/.test(row[i] ?? ''))) : -1;
  byId('chart').replaceChildren(...at > 0 ? [el('h3', {}, result.columns[at] + ' by ' + result.columns[0]),
    bars(result.rows.map(row => [row[0] ?? 'NULL', Number(row[at]), String(row[at]), 'lite']))] : []);
}

function showTime({first, next, bare, plan, route}) {
  const ms = value => value.toLocaleString('en', {maximumSignificantDigits: 2}) + ' ms';
  byId('time').replaceChildren(...first === null ? [el('p', {}, 'There was an error, so there is nothing to measure.')] : [
    bars([['The first time', first, ms(first)], ...next ? [['After that', next[0], ms(next[0])]] : [], ...bare ? [['Only SQLite', bare[0], ms(bare[0]), 'lite']] : []]),
    el('p', {className: 'note'}, next ? 'Measured now in your browser, ' + (next[1] === 1 ? 'once.' : next[1] + ' times in a row.') + (bare ? ' The blue bar is SQLite with the text already translated. The rest is the work of the bridge.' : '')
      : first > 500 ? 'It is slow, so it has been done only once.' : 'This can only be done once.')]);
  const meaning = step => /^SCAN/.test(step) ? 'It reads all the rows, one by one.' : /^SEARCH/.test(step) ? 'It goes straight to the rows that it needs.' : /TEMP B-TREE/.test(step) ? 'It puts them in order.' : '';
  byId('plan').replaceChildren(plan.length ? el('ol', {}, ...plan.map(step => el('li', {}, meaning(step), el('code', {}, step))))
    : el('p', {}, route === 'canned' ? 'It does not have to look.' : 'SQLite does not say it for this one.'));
}

/* Running */

const sql = byId('sql'), status = byId('status'), run = byId('run');
// The query that is running, and the one that was asked for meanwhile.
let running = null, next = null;
let worker, timer, edits = 0;

/** The answer to the last question is not the one to this. */
function clear() {
  for (const id of ['statement', 'changes', 'plan', 'result', 'chart', 'without', 'time']) byId(id).replaceChildren();
  for (const step of byId('path').children) { step.classList.remove('on'); step.removeAttribute('aria-current'); }
  byId('more').hidden = true;
  byId('answer').textContent = 'The answer, with the bridge';
  byId('alone').textContent = 'Without the bridge';
}

function start() {
  clearTimeout(timer);
  if (running !== null) {
    // A second click does not repeat a change.
    if (sql.value !== running || isRead(running)) next = sql.value;
    return;
  }
  const query = running = sql.value, before = edits;
  status.textContent = worker ? 'Running…' : 'Getting ready. The first time it downloads about 9 MB.';
  const limit = setTimeout(() => fail('It took too long. Try a smaller question.'), 60000);
  function finish(message) {
    clearTimeout(limit);
    const asked = next;
    running = next = null;
    status.textContent = message;
    // Not when the box has something else by now: nobody has asked for that.
    if (asked === sql.value) start();
  }
  function fail(message) {
    worker?.terminate();
    worker = null;
    clear();
    finish(message);
  }
  try {
    worker ??= new Worker('./worker.js', {type: 'module'});
    worker.onerror = e => fail(e.message || 'The page could not download what it needs. Check your connection and press Run.');
    worker.onmessage = ({data}) => {
      if (data.failure) return fail(data.failure);
      // What a write leaves goes to the table of the page, unless somebody has changed it since.
      const late = data.kind !== 'read' && edits !== before;
      if (data.table && data.kind !== 'read' && !late) {
        const refused = rows.filter(row => data.rejected.some(({id}) => id === row[0]));
        // The bridge may have given the number of a refused row to a new one.
        let last = Math.max(0, ...data.table.map(([id]) => id), ...refused.map(([id]) => id));
        for (const row of refused.filter(row => data.table.some(([id]) => id === row[0]))) {
          data.rejected.find(({id}) => id === row[0]).id = ++last;
          row[0] = last;
        }
        rows = [...data.table.map(([id, ...values]) => [id, ...values.map(String)]), ...refused].sort((a, b) => a[0] - b[0]);
        drawGrid();
      }
      showRejected(data.rejected);
      showStatement(query, data);
      showAnswers(query, data);
      showTime(data);
      if (sql.value === query) byId('bench').classList.remove('stale');
      finish(sql.value !== query ? 'Press Run to ask the new question.' : late ? 'Done, but you changed the data meanwhile. Press Run again.' : data.error ? 'Done, with an error.' : isRead(query) ? 'Done. Change the data and the answer changes too.' : 'Done.');
    };
    worker.postMessage({sql: query, rows});
  } catch (e) { fail(e.message); }
}

// A WITH can also change rows, so it waits for the button when it seems to.
const isRead = query => /^\s*(\(|SELECT|SHOW|DESC|EXPLAIN|WITH|VALUES|TABLE)/i.test(query) && !/^\s*WITH\b[^]*\b(UPDATE|DELETE)\b/i.test(query);
/** A query that only reads follows each change of the table. One that writes waits for the button. */
function edited() {
  edits++;
  follow(300);
}
function follow(wait) {
  clearTimeout(timer);
  if (isRead(sql.value)) timer = setTimeout(start, wait);
  else waiting();
}
function waiting() {
  byId('bench').classList.add('stale');
  if (running === null) status.textContent = 'Press Run, or Ctrl or ⌘ + Enter.';
}

function choose(sample) {
  for (const button of byId('samples').children) button.ariaPressed = String(button.textContent === sample?.[0]);
  byId('meaning').textContent = sample?.[1] ?? 'A question of your own. The table is called loan.';
  if (sample) { sql.value = sample[2]; follow(0); }
}
byId('samples').append(...SAMPLES.map(sample => el('button', {type: 'button', onclick: () => choose(sample)}, sample[0])));
sql.oninput = () => { clearTimeout(timer); choose(); waiting(); };
sql.onkeydown = e => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); start(); } };
run.onclick = start;

drawGrid();
showRejected([]);
choose(SAMPLES[0]);
if (navigator.connection?.saveData) { clearTimeout(timer); waiting(); }
