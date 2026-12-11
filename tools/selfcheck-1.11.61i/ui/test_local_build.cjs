/* Pre-deploy smoke test: serve the BUILT files from disk (index.html + both bundles + the toggle) and let the API go to the
 * live server. Proves the new file names are wired correctly before anything is uploaded.
 *   node test_local_build.cjs <release/public_html/lti> <cookie> <statement.pdf> [expectedSilver]
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));

const [ltiDir, cookie, pdf, expectSilver] = process.argv.slice(2);
const want = expectSilver === undefined ? null : Number(expectSilver);
let fails = 0;
const ok = (n, c, i = '') => { if (!c) fails++; console.log(`${c ? 'PASS ' : 'FAIL '} ${n}${i ? ' | ' + i : ''}`); };

const types = { '.js': 'application/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.html': 'text/html; charset=utf-8', '.png': 'image/png', '.woff2': 'font/woff2', '.woff': 'font/woff', '.json': 'application/json' };
const served = [];
const missing = [];

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1100 } });
  await ctx.addCookies([{ name: 'LTISESS', value: cookie, domain: 'traveladvisor.pro', path: '/', httpOnly: true, secure: true, sameSite: 'Lax' }]);
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e).slice(0, 160)));

  await page.route('https://traveladvisor.pro/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.startsWith('/api/')) return route.continue();          // the API stays live
    let rel = url.pathname === '/' ? '/index.html' : url.pathname;
    const file = path.join(ltiDir, rel.replace(/^\//, '').replace(/\//g, path.sep));
    if (fs.existsSync(file) && fs.statSync(file).isFile()) {
      served.push(rel);
      return route.fulfill({ status: 200, contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file) });
    }
    if (rel.startsWith('/assets/')) { missing.push(rel); return route.fulfill({ status: 404, body: 'not in the build' }); }
    return route.continue();
  });

  await page.goto('https://traveladvisor.pro/', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(6000);
  ok('index.html served from the build', served.includes('/index.html'), served.join(' '));
  ok('the entry bundle was loaded by its new name', served.some((s) => /\/assets\/index-[0-9a-f]{10}\.js$/.test(s)), served.filter((s) => s.includes('index-')).join(' '));
  ok('the app bundle was loaded by its new name', served.some((s) => /\/assets\/lti-live-[0-9a-f]{10}\.js$/.test(s)), served.filter((s) => s.includes('lti-live-')).join(' '));
  ok('no asset 404s', missing.length === 0, missing.join(' '));
  const booted = (await page.evaluate(() => document.body.innerText)).includes('Back office');
  ok('the app booted from the renamed files', booted);
  ok('no page errors', errors.length === 0, errors.join(' | '));

  // the feature still works through this build
  await page.goto('https://traveladvisor.pro/#stmt', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(3500);
  await page.locator('input[type=file]').first().setInputFiles(pdf);
  await page.waitForTimeout(8000);
  const field = await page.evaluate(() => {
    const l = [...document.querySelectorAll('label.lv-imf')].find((x) => x.innerText.includes('Silver beverage package and gratuities'));
    return l ? { value: l.querySelector('input').value, cls: l.className } : null;
  });
  ok('the Silver field is still there', !!field, JSON.stringify(field));
  if (want !== null) ok(`and reads the PDF's amount (${want})`, !!field && field.value === String(want), JSON.stringify(field));
  await page.screenshot({ path: path.join(__dirname, 'test_out', 'local_build.png') }).catch(() => {});

  await browser.close();
  console.log(`\n${fails === 0 ? 'ALL PASSED' : fails + ' FAILED'}`);
  process.exit(fails ? 1 : 0);
})();
