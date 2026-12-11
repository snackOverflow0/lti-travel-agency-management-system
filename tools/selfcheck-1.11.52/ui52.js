const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 400) : '')); };
(async () => {
  const { tid, eid } = JSON.parse(execSync('python3 /tmp/claude-0/t52/setup_ui.py').toString().trim().split('\n').pop());
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  let pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000);
  ok('Setup: email cancelled', sql(`select status from emails where id=${eid}`) === 'cancelled');
  await pg.evaluate(id => { S.cur = 'd' + id; go('trip'); }, tid); await pg.waitForTimeout(3500);
  const ban = await pg.evaluate(() => { const x = document.querySelector('.lv-nv'); return x ? x.innerText : ''; });
  ok('Trip banner: "Cancelled (stopped), not sent" with a Pick itineraries button (not "Ready to go")', /Cancelled \(stopped\), not sent/.test(ban) && /Pick itineraries/.test(ban) && !/Ready to go/.test(ban), ban);
  await pg.locator('.lv-nv').screenshot({ path: '/tmp/claude-0/t52/banner-cancelled.png' }).catch(() => {});
  await pg.click('.lv-nv button'); await pg.waitForTimeout(800); await pg.fill('#nvQ', 'Alaska'); await pg.waitForTimeout(1800);
  await pg.click('#nvOpts >> text=Alaska >> nth=0'); await pg.waitForTimeout(400);
  await pg.click('button:has-text("Save and schedule")'); let txt = ""; for (let i = 0; i < 20 && !/scheduled/.test(txt); i++) { await pg.waitForTimeout(150); txt = await pg.evaluate(() => document.body.innerText); }
  ok('Save and schedule: no "already been sent", toast says scheduled', !/already been sent/.test(txt) && /Next Voyage Ideas scheduled/.test(txt), (txt.match(/Next Voyage Ideas[^\n]*/g) || []).slice(0, 3));
  ok('Email is Queued again with a send job', sql(`select status from emails where id=${eid}`) === 'queued' && sql(`select count(*) from scheduled_jobs where dedupe_key='email:${eid}' and status='pending'`) === '1');
  const ban2 = await pg.evaluate(() => { const x = document.querySelector('.lv-nv'); return x ? x.innerText : ''; });
  ok('Banner now shows "Ready to go" with the picked idea and Change ideas', /Ready to go/.test(ban2) && /Alaska/.test(ban2) && /Change ideas/.test(ban2), ban2);
  ok('No page errors', errs.length === 0, errs);
  sql(`update scheduled_jobs set status='cancelled' where dedupe_key='email:${eid}' and status='pending'`); sql(`update trips set deleted_at=now() where id=${tid}`);
  await b.close(); console.log(`\n${pass}/${n} passed`);
})();
