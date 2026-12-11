/* Screenshot evidence: the credits section with the Silver field, and the Edit booking dialog. */
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));
const [bundle, cookie, pdf] = process.argv.slice(2);

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1100 } });
  await ctx.addCookies([{ name: 'LTISESS', value: cookie, domain: 'traveladvisor.pro', path: '/', httpOnly: true, secure: true, sameSite: 'Lax' }]);
  const page = await ctx.newPage();
  if (bundle !== 'live') await page.route('**/assets/lti-live-2e11139e7c.js', (r) => r.fulfill({ status: 200, contentType: 'application/javascript; charset=utf-8', body: fs.readFileSync(bundle) }));
  await page.goto('https://traveladvisor.pro/', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(5000);
  await page.goto('https://traveladvisor.pro/#stmt', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(3500);
  await page.locator('input[type=file]').first().setInputFiles(pdf);
  await page.waitForTimeout(8000);

  const sec = page.locator('section.lv-imsec', { hasText: 'Protection, discounts and credits' }).first();
  await sec.scrollIntoViewIfNeeded().catch(() => {});
  await page.waitForTimeout(800);
  await sec.screenshot({ path: path.join(__dirname, 'test_out', 'credits_section.png') }).catch(async () => {
    await page.screenshot({ path: path.join(__dirname, 'test_out', 'credits_section.png') });
  });
  console.log('credits section saved');

  await page.evaluate(() => window.lvBkEditDb(176));
  await page.waitForTimeout(5000);
  const box = page.locator('#be20');
  await box.scrollIntoViewIfNeeded().catch(() => {});
  await page.waitForTimeout(500);
  const fs2 = page.locator('fieldset.lv-bkx').first();
  await fs2.screenshot({ path: path.join(__dirname, 'test_out', 'edit_booking_credits.png') }).catch(async () => {
    await page.screenshot({ path: path.join(__dirname, 'test_out', 'edit_booking_credits.png') });
  });
  console.log('edit booking fieldset saved');
  await browser.close();
})();
