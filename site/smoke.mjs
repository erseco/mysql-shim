import {chromium} from 'playwright';
import assert from 'node:assert/strict';

const browser = await chromium.launch();
try {
  const page = await browser.newPage();
  page.on('pageerror', console.error);
  await page.goto('http://127.0.0.1:8765/');
  const cases = [
    ['CONCAT', '#2 Frankenstein'],
    ['Book lookup', 'The Odyssey'],
    ['Pagination', 'Don Quixote'],
    ['Grouping', '2'],
    ['Missing values', 'missing'],
    ['Self join', 'NULL'],
    ['Table structure', 'auto_increment'],
    ['Update a row', '1 affected']
  ];
  assert.equal(await page.locator('#sample option').count(), cases.length);
  for (const [label, expected] of cases) {
    await page.selectOption('#sample', {label});
    await page.click('#run');
    await page.waitForSelector('#run:enabled', {timeout:65000});
    const outcome = await page.innerText('#outcome');
    const trace = await page.innerText('#trace');
    const status = await page.innerText('#status');
    console.log(label, outcome, status, trace);
    const output = label === 'Update a row' ? status : await page.innerText('#result');
    assert.ok(output.includes(expected), label + ': ' + output);
    if (label === 'CONCAT') {
      assert.match(await page.inputValue('#sql'), /CONCAT/);
      assert.equal(outcome, 'SQLite · Rewritten');
      assert.ok(trace.includes('||'));
      assert.doesNotMatch(trace, /CONCAT/i);
    }
    if (label === 'Grouping') {
      assert.match(trace, /\bOCTET_LENGTH\s*\(/i);
      assert.deepEqual(await page.locator('#result td').allTextContents(), ['11', '2', '12', '1']);
    }
    if (label === 'Book lookup') {
      assert.equal(outcome, 'SQLite · Unchanged');
      assert.equal(trace, await page.inputValue('#sql'));
    }
    if (label === 'Table structure') {
      assert.equal(outcome, 'SQLite · Translated');
      assert.doesNotMatch(trace.trim(), /^COMMIT;?$/i);
      assert.match(trace, /SELECT|PRAGMA/i);
    }
  }
  await page.fill('#sql', "SELECT LENGTH('niño') AS bytes, CHAR_LENGTH('niño') AS characters");
  await page.click('#run');
  await page.waitForSelector('#run:enabled');
  assert.deepEqual(await page.locator('#result td').allTextContents(), ['5', '4']);
  await page.fill('#sql', 'SELECT title FROM book WHERE id = 1;');
  assert.equal(await page.innerText('#outcome'), 'SQLite');
  await page.press('#sql', 'Control+Enter');
  await page.waitForSelector('#run:enabled');
  assert.match(await page.innerText('#result'), /The Odyssey/);
  assert.equal(await page.innerText('#outcome'), 'SQLite · Unchanged');
  await page.fill('#sql', 'CREATE TABLE author (id INT PRIMARY KEY)');
  await page.click('#run');
  await page.waitForSelector('#run:enabled');
  assert.match(await page.innerText('#trace'), /^CREATE TABLE `author`/);
  // The notices send the reader to these two files.
  for (const name of ['LICENSE', 'README.txt']) {
    assert.equal((await page.request.get('http://127.0.0.1:8765/translator/' + name)).status(), 200, name);
  }
  await page.setViewportSize({width:375, height:800});
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
} finally {
  await browser.close();
}
