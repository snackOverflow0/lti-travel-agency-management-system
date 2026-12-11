/* Screenshot the Trip > Automations list with every scheduled email and its status.
 *   node shot_trip_automation.cjs <cookie> <tripId> <out.png>
 */
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));
const [cookie, tripId, out] = process.argv.slice(2);

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 2600 } });
  await ctx.addCookies([{ name: 'LTISESS', value: cookie, domain: 'traveladvisor.pro', path: '/', httpOnly: true, secure: true, sameSite: 'Lax' }]);
  const page = await ctx.newPage();

  await page.goto('https://traveladvisor.pro/#trip/' + tripId, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(7000);

  const clicked = await page.evaluate(() => {
    const els = [...document.querySelectorAll('a,button,li,div,span')];
    const hit = els.find((e) => e.children.length === 0 && (e.textContent || '').trim() === 'Automations' && e.offsetParent !== null);
    if (!hit) return false;
    hit.click();
    return true;
  });
  console.log('clicked Automations:', clicked);
  await page.waitForTimeout(8000);

  const info = await page.evaluate(() => {
    const rows = [...document.querySelectorAll('tr,li')].filter((r) => /Scheduled|Draft|Sent|Task|Hold|Skipped/i.test(r.innerText || ''));
    const list = rows.map((r) => (r.innerText || '').replace(/\s+/g, ' ').slice(0, 150));
    return { count: rows.length, sample: list.slice(0, 20) };
  });
  console.log('rows with a status:', info.count);
  info.sample.forEach((s) => console.log('   ', s));

  await page.screenshot({ path: out, fullPage: true });
  console.log('saved', out);
  await browser.close();
})();
