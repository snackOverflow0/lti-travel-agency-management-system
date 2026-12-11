/* UI test for the new sbcSilver field, against the live app but with the patched bundle served from disk.
 * Read-only: it opens the import preview and the Edit booking dialog, never saves.
 *
 *   node test_ui_fields.cjs <bundle.js> <cookie> <statement.pdf>
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));

const [bundle, cookie, pdf, expectSilver] = process.argv.slice(2);
const want = expectSilver === undefined ? null : Number(expectSilver);
const shots = path.join(__dirname, 'test_out');
fs.mkdirSync(shots, { recursive: true });
let fails = 0;
const ok = (name, cond, info = '') => {
  if (!cond) fails++;
  console.log(`${cond ? 'PASS ' : 'FAIL '} ${name}${info ? ' | ' + info : ''}`);
};

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1000 } });
  await ctx.addCookies([{ name: 'LTISESS', value: cookie, domain: 'traveladvisor.pro', path: '/', httpOnly: true, secure: true, sameSite: 'Lax' }]);
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e).slice(0, 200)));

  let served = 0;
  if (bundle !== 'live') { // 'live' = test whatever the site is really serving, no interception
    await page.route('**/assets/lti-live-2e11139e7c.js', (route) => {
      served++;
      route.fulfill({ status: 200, contentType: 'application/javascript; charset=utf-8', body: fs.readFileSync(bundle) });
    });
  }
  const previews = [];
  page.on('request', (r) => {
    if (r.url().includes('/api/statements/preview') && r.method() === 'POST') {
      try { previews.push(r.postDataJSON()); } catch (e) {}
    }
  });

  // boot the app on the dashboard first, then go to the import screen (a cold #stmt load bounces to the dashboard)
  await page.goto('https://traveladvisor.pro/', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(5000);
  ok('the app booted (sidebar rendered)', (await page.evaluate(() => document.body.innerText)).includes('Back office'));
  ok('the page is running the deployed bundle', bundle === 'live' ? true : served >= 1, bundle === 'live' ? 'live /assets/lti-live-2e11139e7c.js' : `intercepted=${served}`);

  /* ---------- 1. import review: the credits panel field ---------- */
  await page.goto('https://traveladvisor.pro/#stmt', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(3500);
  const fileInput = page.locator('input[type=file]').first();
  await fileInput.waitFor({ state: 'attached', timeout: 20000 });
  await fileInput.setInputFiles(pdf);
  await page.waitForTimeout(8000);
  await page.screenshot({ path: path.join(shots, 'import_review.png'), fullPage: false }).catch(() => {});

  const panelText = await page.evaluate(() => document.body.innerText);
  ok('import preview rendered ("Protection, discounts and credits")', panelText.includes('Protection, discounts and credits'));
  ok('the new field label is on the review screen', panelText.includes('Silver beverage package and gratuities'));

  const silverInput = await page.evaluate(() => {
    const labels = [...document.querySelectorAll('label.lv-imf')];
    const l = labels.find((x) => x.innerText.includes('Silver beverage package and gratuities'));
    if (!l) return null;
    const i = l.querySelector('input');
    return i ? { value: i.value, type: i.type, cls: l.className, onchange: i.getAttribute('onchange') } : null;
  });
  ok('the field is an input wired to lvStEdit', !!silverInput && /lvStEdit\('sbcSilver'/.test(silverInput.onchange || ''), JSON.stringify(silverInput));
  if (want === null) {
    ok('a PDF without the Silver line leaves it empty', !!silverInput && silverInput.value === '', JSON.stringify(silverInput));
    ok('and it is flagged "not found in the PDFs"', !!silverInput && /lv-nf/.test(silverInput.cls), (silverInput || {}).cls);
  } else {
    ok(`the PDF's Silver amount is shown (${want})`, !!silverInput && silverInput.value === String(want), JSON.stringify(silverInput));
    ok('and it is not flagged "not found"', !!silverInput && !/lv-nf/.test(silverInput.cls), (silverInput || {}).cls);
  }

  const payload = previews[previews.length - 1];
  const doc0 = payload && payload.docs && payload.docs[0];
  ok('the browser sent a statement preview to the server', !!doc0, previews.length + ' preview call(s)');
  if (want === null) {
    ok('no Silver line -> the payload carries no sbcSilver', !!doc0 && doc0.sbcSilver == null, doc0 ? 'sbcSilver=' + JSON.stringify(doc0.sbcSilver) : '');
  } else {
    ok('the payload carries sbcSilver (scanner -> server)', !!doc0 && doc0.sbcSilver === want, doc0 ? 'sbcSilver=' + JSON.stringify(doc0.sbcSilver) : '');
  }

  /* ---------- 2. Edit booking dialog: the be20 field ---------- */
  const has = await page.evaluate(() => typeof window.lvBkEditDb);
  ok('the booking edit dialog is reachable from the page', has === 'function', has);
  if (has === 'function') {
    await page.evaluate(() => window.lvBkEditDb(176));
    await page.waitForTimeout(5000);
    await page.screenshot({ path: path.join(shots, 'edit_booking.png') }).catch(() => {});
    const be20 = await page.evaluate(() => {
      const i = document.getElementById('be20');
      if (!i) return null;
      const wrap = i.closest('div');
      return { value: i.value, label: wrap ? (wrap.querySelector('label') || {}).innerText : '', type: i.type };
    });
    ok('Edit booking shows the Silver field (be20)', !!be20, JSON.stringify(be20));
    ok('prefilled from the booking (empty when null)', !!be20 && be20.value === '', JSON.stringify(be20));
    ok('labelled "Silver beverage package and gratuities"', !!be20 && /Silver beverage package/.test(be20.label || ''), (be20 || {}).label);
    await page.keyboard.press('Escape').catch(() => {});
  }

  ok('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  console.log(`\n${fails === 0 ? 'ALL PASSED' : fails + ' FAILED'}`);
  process.exit(fails ? 1 : 0);
})();
