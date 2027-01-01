import {chromium} from 'playwright';
import assert from 'node:assert/strict';

const browser = await chromium.launch();
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  const text = selector => page.innerText(selector);
  const sample = name => page.click(`#samples button:text-is("${name}")`);
  const done = () => page.waitForFunction(() => /^Done/.test(document.getElementById('status').textContent), null, {timeout: 65000});
  // The page says that it has finished until the next run starts.
  const after = async action => {
    await page.evaluate(() => { document.getElementById('status').textContent = ''; });
    await action();
    await done();
  };
  const query = sql => after(async () => { await page.fill('#sql', sql); await page.press('#sql', 'Control+Enter'); });

  // The first example runs without touching anything.
  await page.goto('http://127.0.0.1:8765/');
  await done();
  assert.match(await text('#path .on'), /Translates/);
  assert.equal(await page.locator('#path [aria-current=true]').count(), 1);
  assert.match(await text('#answer'), /4 rows/);
  assert.match(await text('#alone'), /an error/);
  assert.match(await text('#without'), /SEPARATOR/);
  assert.equal(await page.locator('#chart .bars i').count(), 4);
  assert.ok(await page.locator('#statement mark').count() > 0);
  assert.equal(await page.locator('#time .bars i').count(), 3);

  // A query that reads follows the table.
  await after(() => sample('Málaga without the accent'));
  assert.match(await text('#path .on'), /Lets it through/);
  assert.deepEqual([await text('#answer'), await text('#alone')], ['The answer, with the bridge: 3 rows', 'Without the bridge: 0 rows']);
  assert.equal(await text('#statement mark >> nth=0'), 'mysql_pattern(');
  assert.match(await text('#changes'), /case and accents/);
  await after(() => page.fill('#grid tr:nth-child(2) input >> nth=1', 'MÁLAGA'));
  assert.match(await text('#answer'), /4 rows/);
  await after(() => page.click('[aria-label="Remove row 1"]'));
  assert.match(await text('#answer'), /3 rows/);

  // MySQL refuses a row, and the page says which cell.
  await after(() => page.fill('[aria-label="days of row 4"]', 'many'));
  assert.match(await text('#rejected'), /Row 4 is not stored: that is not a number.*1366/);
  assert.equal(await page.getAttribute('[aria-label="days of row 4"]', 'aria-invalid'), 'true');
  await after(() => page.fill('[aria-label="borrowed of row 5"]', '2026-02-31'));
  assert.match(await text('#rejected'), /Row 5 is not stored: that date does not exist.*1292/);
  assert.equal(await page.getAttribute('[aria-label="borrowed of row 5"]', 'aria-invalid'), 'true');
  await after(() => page.click('#reset'));
  assert.equal(await page.locator('#rejected .error').count(), 0);

  // A write waits for the button, and the table shows what it leaves.
  await sample('Give Sevilla 14 days');
  assert.equal(await page.inputValue('[aria-label="days of row 2"]'), '12');
  await after(() => page.click('#run'));
  assert.match(await text('#answer'), /2 rows changed/);
  assert.equal(await page.inputValue('[aria-label="days of row 2"]'), '14');
  await after(() => page.click('#run'));
  assert.match(await text('#answer'), /0 rows changed/);
  assert.match(await text('#alone'), /2 rows changed/);
  await page.click('#reset');

  for (const [name, route, bridge, lite] of [
    ['Days by month', 'Translates', '2026-11', 'STRFTIME'], ['Book number 3', 'Lets it through', 'Nada', 'WHERE id = ?'],
    ['What columns are there?', 'Translates', 'auto_increment', 'column_type'], ['A setting of the server', 'Answers on its own', '67108864', 'Nothing']
  ]) {
    await after(() => sample(name));
    assert.ok((await text('#path .on')).includes(route), name);
    assert.ok((await text('#result')).includes(bridge), name);
    assert.ok((await text('#statement')).includes(lite), name);
  }

  await query("SELECT LENGTH('niño') AS bytes, CHAR_LENGTH('niño') AS characters");
  assert.deepEqual(await page.locator('#result td').allTextContents(), ['5', '4']);
  assert.match(await text('#changes'), /OCTET_LENGTH/);
  await query("SELECT CHARACTER_LENGTH('n\\0iño') AS characters");
  assert.equal(await text('#result td'), '5');
  assert.match(await text('#changes'), /mysql_char_length/i);
  await query("SELECT CONCAT(title, ' <b>\\'x\\'</b>') AS label FROM loan WHERE id = 1;");
  assert.equal(await text('#result td'), "Don Quijote <b>'x'</b>");
  assert.match(await text('#changes'), /a \|\| b/);
  await query("SELECT city, DATE_FORMAT(borrowed, '%Y') AS y FROM loan WHERE city <> 'Sevilla' GROUP BY city, y");
  assert.match(await text('#statement'), /`city` <> 'Sevilla'/);
  for (const [sql, errno] of [['SELEC 1', 1064], ['SELECT nope FROM loan', 1054]]) {
    await query(sql);
    assert.match(await text('#result'), new RegExp('MySQL error ' + errno));
    assert.match(await text('#statement'), /^There is an error/);
    assert.equal(await page.locator('#path .on').count(), 0);
  }

  // SQLite counts the same rows and stores another number.
  await query('UPDATE loan SET days = 7/2 WHERE id = 1');
  assert.equal(await page.inputValue('[aria-label="days of row 1"]'), '4');
  assert.match(await text('#without'), /the bridge does not[^]*Don Quijote[^]*3/);
  assert.match(await text('#changes'), /without decimals[^]*rounds it/);
  await page.click('#reset');

  // A refused row keeps its place when the bridge gives its number to a new one.
  await page.click('#add');
  await page.fill('[aria-label="days of row 9"]', 'many');
  await query("INSERT INTO loan (title, city, days, borrowed) VALUES ('Zalacaín', 'Irún', 3, '2026-01-01')");
  assert.equal(await page.inputValue('[aria-label="title of row 9"]'), 'Zalacaín');
  assert.equal(await page.inputValue('[aria-label="days of row 10"]'), 'many');
  assert.equal(await page.getAttribute('[aria-label="days of row 10"]', 'aria-invalid'), 'true');
  assert.equal(await page.getAttribute('[aria-label="days of row 9"]', 'aria-invalid'), null);
  await page.click('#reset');

  // What somebody types while a write runs stays.
  await page.fill('#sql', 'UPDATE loan SET days = 1');
  await after(() => page.evaluate(() => {
    document.getElementById('run').click();
    const input = document.querySelector('[aria-label="title of row 1"]');
    input.value = 'Fortunata';
    input.dispatchEvent(new Event('input'));
  }));
  assert.equal(await page.inputValue('[aria-label="title of row 1"]'), 'Fortunata');
  assert.match(await text('#status'), /meanwhile/);
  await page.click('#reset');

  // A write that reads its own table ends, and one that begins with WITH is a write.
  await query('INSERT INTO loan (title, city, days, borrowed) SELECT a.title, a.city, a.days, a.borrowed FROM loan a, loan b');
  assert.match(await text('#answer'), /64 rows changed/);
  assert.equal(await page.locator('#grid tbody tr').count(), 72);
  await page.click('#reset');
  await query('WITH x AS (SELECT 1 AS n) DELETE FROM loan WHERE id IN (SELECT n FROM x)');
  assert.match(await text('#answer'), /1 row changed/);
  assert.equal(await page.locator('#grid tbody tr').count(), 7);
  await page.click('#reset');

  // A second click does not repeat a change, and one that nobody has asked for does not run.
  await page.fill('#sql', "INSERT INTO loan (title, city, days, borrowed) VALUES ('Zalacaín', 'Irún', 3, '2026-01-01')");
  await after(() => page.evaluate(() => { for (const press of [1, 2]) document.getElementById('run').click(); }));
  await page.waitForTimeout(500);
  assert.equal(await page.locator('#grid tbody tr').count(), 9);
  await page.click('#reset');
  await sample('Book number 3');
  await after(async () => {
    await page.evaluate(() => {
      document.getElementById('run').click();
      document.getElementById('grid').querySelector('input').dispatchEvent(new Event('input'));
      document.getElementById('run').click();
      for (const button of document.querySelectorAll('#samples button')) if (button.textContent === 'Give Sevilla 14 days') button.click();
      document.getElementById('status').textContent = '';
    });
    await page.waitForTimeout(700);
    assert.match(await text('#status'), /Press Run/);
    assert.equal(await page.inputValue('[aria-label="days of row 2"]'), '12');
    await page.click('#run');
  });
  assert.equal(await page.inputValue('[aria-label="days of row 2"]'), '14');
  await page.click('#reset');

  // The same numbers written in another way, one that JSON does not have, and words that SQLite does not need.
  await query('SELECT SUM(days) * 1.50 AS price FROM loan');
  assert.match(await text('#without'), /The same numbers/);
  for (const sql of ['SELECT city FROM loan', 'SELECT DISTINCT days, title FROM loan', 'SELECT id FROM loan LIMIT 3']) {
    await query(sql);
    assert.match(await text('#without'), /The same answer/, sql);
  }
  await query('SELECT EXP(1000) AS n');
  assert.match(await text('#answer'), /1 row/);
  await query('SELECT title FROM loan FORCE INDEX (city) WHERE id = 1');
  assert.match(await text('#changes'), /taken out/);

  // A failure does not leave the answer to another question.
  await page.evaluate(() => {
    Worker.prototype.postMessage = function () { this.onmessage({data: {failure: 'It broke.'}}); };
    document.getElementById('run').click();
    delete Worker.prototype.postMessage;
  });
  assert.equal(await text('#status'), 'It broke.');
  assert.equal(await text('#result'), '');
  await page.reload();
  await done();

  await query('ALTER TABLE loan DROP COLUMN days');
  assert.match(await text('#statement'), /^CREATE TABLE[^]*DROP TABLE `loan`;\nALTER TABLE/);
  assert.match(await text('#changes'), /makes a new one/);
  assert.equal(await text('#without'), 'SQLite accepts it too.');
  await query('TRUNCATE TABLE loan');
  assert.equal(await text('#statement'), 'DELETE\nFROM `loan`');
  await page.click('#reset');
  await query('CREATE TABLE author (id INT PRIMARY KEY)');
  assert.match(await text('#statement'), /^CREATE TABLE `author`/);
  assert.match(await text('#time'), /only be done once/);

  // The notices send the reader to the first two files, and a shared link to the last one.
  for (const name of ['translator/LICENSE', 'translator/README.txt', 'fonts/LICENSE', 'THIRD-PARTY-NOTICES.txt', 'social-card.png']) {
    assert.equal((await page.request.get('http://127.0.0.1:8765/' + name)).status(), 200, name);
  }
  await page.setViewportSize({width:375, height:800});
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  assert.deepEqual(errors, []);
  console.log('ok');
} finally {
  await browser.close();
}
