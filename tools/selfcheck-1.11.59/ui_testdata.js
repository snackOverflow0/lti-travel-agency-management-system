// 1.11.59: Remove test data shows "Possible test data" (unticked) — opens the dialog only, removes nothing
const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 400) : '')); };
(async () => {
  const gt = sql("select t.id from trips t join bookings b on b.trip_id=t.id where b.confirmation_number='1234567890' and t.deleted_at is null limit 1");
  const was = sql(`select status from bookings where confirmation_number='1234567890' limit 1`); sql(`update bookings set status='cancelled' where confirmation_number='1234567890'`);
  const b = await chromium.launch(); const pg = await (await b.newContext({ viewport: { width: 1440, height: 1000 } })).newPage(); const errs = []; pg.on('pageerror', e => errs.push(e.message));
  await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000);
  await pg.evaluate(() => lvTestData()); await pg.waitForTimeout(2500);
  const r = await pg.evaluate(() => { const box = document.getElementById('tdPossible'); if (!box) return null; const rows = [...box.querySelectorAll('label')].map(l => ({ t: l.innerText.trim(), checked: l.querySelector('input').checked })); return { text: box.innerText.slice(0, 300), rows }; });
  ok('"Possible test data" section is shown', !!r, r);
  ok('2Test Smith is listed there, unticked', r && r.rows.some(x => /2Test Smith/.test(x.t) && !x.checked), r && r.rows);
  ok('The trip with only the cancelled 1234567890 booking is listed there, unticked', r && r.rows.some(x => x.t.indexOf('#' + gt) >= 0 && !x.checked), r && r.rows);
  ok('Nothing in that section is ticked', r && r.rows.every(x => !x.checked), r && r.rows);
  ok('No page errors', !errs.length, errs);
  sql(`update bookings set status='${was}' where confirmation_number='1234567890'`); await b.close(); console.log(`\n${pass}/${n} passed`);
})();
