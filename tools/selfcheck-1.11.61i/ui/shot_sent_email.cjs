/* Open the Sent Booking Confirmation in the trip's Emails tab and screenshot it.
 *   node shot_sent_email.cjs <cookie> <tripId> <out.png>
 */
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));
const [cookie, tripId, out] = process.argv.slice(2);

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1400 } });
  await ctx.addCookies([{ name: 'LTISESS', value: cookie, domain: 'traveladvisor.pro', path: '/', httpOnly: true, secure: true, sameSite: 'Lax' }]);
  const page = await ctx.newPage();

  await page.goto('https://traveladvisor.pro/#trip/' + tripId, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForTimeout(6000);

  // the Emails tab of the trip
  await page.evaluate(() => {
    const hit = [...document.querySelectorAll('a,button,li,div,span')].find((e) => e.children.length === 0 && (e.textContent || '').trim() === 'Emails' && e.offsetParent !== null);
    if (hit) hit.click();
  });
  await page.waitForTimeout(6000);

  const rows = await page.evaluate(() => [...document.querySelectorAll('tr,li,button,a')].map((e) => (e.innerText || '').replace(/\s+/g, ' ')).filter((t) => /Officially Booked/.test(t)).slice(0, 3));
  console.log('matching rows:', rows.length, rows[0] ? rows[0].slice(0, 120) : '');

  const opened = await page.evaluate(() => {
    const hit = [...document.querySelectorAll('tr,li,button,a')].find((e) => /Officially Booked/.test(e.innerText || '') && e.offsetParent !== null);
    if (!hit) return false;
    hit.click();
    return true;
  });
  console.log('opened the email:', opened);
  await page.waitForTimeout(5000);
  await page.screenshot({ path: out, fullPage: false });
  console.log('saved', out);
  await browser.close();
})();
