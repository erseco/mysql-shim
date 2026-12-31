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
  assert.equal(await text('#statement mark >> nth=0'), 'mysql_fold(');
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
    ['Days by month', 'Translates', '2026-11', 'STRFTIME'], ['Book number 3', 'Lets it through', 'Nada', 'WHERE id = 3'],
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
  await query("SELECT CONCAT(title, ' <b>\\'x\\'</b>') AS label FROM loan WHERE id = 1;");
  assert.equal(await text('#result td'), "Don Quijote <b>'x'</b>");
  assert.match(await text('#changes'), /a \|\| b/);
  await query('SELEC 1');
  assert.match(await text('#result'), /MySQL error 1064/);
  await query('CREATE TABLE author (id INT PRIMARY KEY)');
  assert.match(await text('#statement'), /^CREATE TABLE `author`/);
  assert.match(await text('#time'), /only be done once/);

  // The notices send the reader to the first two files.
  for (const name of ['translator/LICENSE', 'translator/README.txt', 'fonts/LICENSE', 'THIRD-PARTY-NOTICES.txt']) {
    assert.equal((await page.request.get('http://127.0.0.1:8765/' + name)).status(), 200, name);
  }
  await page.setViewportSize({width:375, height:800});
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  assert.deepEqual(errors, []);
  console.log('ok');
} finally {
  await browser.close();
}
