/* Type an amount into the new Silver field and prove it reaches the server and comes back.
 * Read-only: the review screen only previews.
 *   node test_typed_value.cjs <cookie> <statement-without-the-silver-line.pdf> <amount>
 */
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));
const [cookie, pdf, amount] = process.argv.slice(2);
let fails = 0;
const ok = (n, c, i = '') => { if (!c) fails++; console.log(`${c ? 'PASS ' : 'FAIL '} ${n}${i ? ' | ' + i : ''}`); };

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1100 } });
  await ctx.addCookies([{ name: 'LTISESS', value: cookie, domain: 'traveladvisor.pro', path: '/', httpOnly: true, secure: true, sameSite: 'Lax' }]);
  const page = await ctx.newPage();
  const seen = [];
  page.on('request', (r) => { if (r.url().includes('/api/statements/preview')) { try { seen.push({ at: Date.now(), body: r.postDataJSON() }); } catch (e) {} } });
  const responses = [];
  page.on('response', async (r) => { if (r.url().includes('/api/statements/preview')) { try { responses.push(await r.json()); } catch (e) {} } });

  await page.goto('https://traveladvisor.pro/', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(5000);
  await page.goto('https://traveladvisor.pro/#stmt', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(3500);
  await page.locator('input[type=file]').first().setInputFiles(pdf);
  await page.waitForTimeout(7000);

  const before = seen.length;
  ok('the first preview ran', before >= 1, seen.length + ' call(s)');
  const firstDoc = seen[seen.length - 1].body.docs[0];
  ok('the PDF prints no Silver line', firstDoc.sbcSilver == null);

  // type into the field: the app's onchange calls lvStEdit('sbcSilver', value) and re-previews
  const input = page.locator('label.lv-imf', { hasText: 'Silver beverage package and gratuities' }).locator('input').first();
  await input.fill(String(amount));
  await input.dispatchEvent('change');
  await page.waitForTimeout(6000);

  ok('typing re-ran the preview', seen.length > before, `${before} -> ${seen.length} call(s)`);
  const lastReq = seen[seen.length - 1].body;
  ok('the typed amount is in choices.edits.sbcSilver', String(lastReq.choices && lastReq.choices.edits && lastReq.choices.edits.sbcSilver) === String(amount), JSON.stringify(lastReq.choices && lastReq.choices.edits));

  const lastRes = responses[responses.length - 1] || {};
  const b = lastRes.booking || {};
  ok('the server read it back as sbc.silver', (b.sbc || {}).silver === Number(amount), JSON.stringify((b.sbc || {}).silver));
  ok('and it says the value was typed here', (b.creditSrc || {}).sbcSilver === 'Typed here', JSON.stringify((b.creditSrc || {}).sbcSilver));

  const shown = await page.evaluate(() => {
    const l = [...document.querySelectorAll('label.lv-imf')].find((x) => x.innerText.includes('Silver beverage package and gratuities'));
    return l ? l.querySelector('input').value : null;
  });
  ok('the field still shows the typed amount', shown === String(amount), shown);

  await page.screenshot({ path: path.join(__dirname, 'test_out', 'typed_value.png') }).catch(() => {});
  await browser.close();
  console.log(`\n${fails === 0 ? 'ALL PASSED' : fails + ' FAILED'}`);
  process.exit(fails ? 1 : 0);
})();
