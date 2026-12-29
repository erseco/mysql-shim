import {chromium} from 'playwright';
import assert from 'node:assert/strict';
const browser = await chromium.launch();
try {
  const page = await browser.newPage();
  page.on('console', m=>console.log(m.text()));
  page.on('pageerror', console.error);
  await page.goto('http://127.0.0.1:8765/');
  for (const [index,expected] of ['The Odyssey','Frankenstein','title'].entries()) {
    await page.selectOption('#sample',{index});
    await page.click('#run');
    await page.waitForSelector('#run:enabled',{timeout:65000});
    console.log(await page.innerText('#status'),await page.innerText('#trace'));
    assert.ok((await page.innerText('#result')).includes(expected));
  }
} finally { await browser.close(); }
