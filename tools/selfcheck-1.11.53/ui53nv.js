const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 300) : '')); };
(async () => {
  const { tid, eid } = JSON.parse(execSync('python3 /tmp/claude-0/t52/setup_ui.py nocancel').toString().trim().split('\n').pop());
  const tpl = sql("select id from content_templates where kind='itinerary' and status='active' order by id limit 1");
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  let pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000);
  await pg.evaluate(id => { S.cur = 'd' + id; go('trip'); }, tid); await pg.waitForTimeout(3000);
  const banner = () => pg.evaluate(() => { const x = document.querySelector('.lv-nv'); return x ? x.innerText : ''; });
  ok('Before: banner waiting for picks', /Waiting for you to pick/.test(await banner()), await banner());
  // stop it from the page (same request the Stop button / Cancel in the email dialog makes)
  await pg.evaluate(a => lvStopMail(a[0], a[1]), [tid, eid]); await pg.waitForTimeout(2500);
  ok('Stopped: banner updates to "Cancelled (stopped)" without a reload', /Cancelled \(stopped\)/.test(await banner()), await banner());
  // pick → body has the idea in the email dialog
  await pg.click('.lv-nv button'); await pg.waitForTimeout(700); await pg.fill('#nvQ', 'Adriatic'); await pg.waitForTimeout(1800); await pg.click('#nvOpts >> text=Adriatic >> nth=0'); await pg.waitForTimeout(300);
  await pg.click('button:has-text("Save and schedule")'); await pg.waitForTimeout(2500);
  const body = (await (await ctx.request.get('http://127.0.0.1:8099/api/emails/' + eid)).json()).email.body;
  ok('After picking: the email text has the itinerary, no "[Next Voyage Ideas: your advisor…]"', /Adriatic/.test(body) && !/your advisor adds the voyages|§IDEAS§/.test(body), body.slice(0, 200));
  ok('Banner: Ready to go', /Ready to go/.test(await banner()), await banner());
  ok('No page errors', errs.length === 0, errs);
  sql(`update scheduled_jobs set status='cancelled' where dedupe_key='email:${eid}' and status='pending'`); sql(`update trips set deleted_at=now() where id=${tid}`);
  await b.close(); console.log(`\n${pass}/${n} passed`);
})();
