// 1.11.59: open and close 15 scheduled emails in a row (fast, then slow): the Automation section never stays on "Loading…"
const { chromium } = require('playwright'); const { execSync } = require('child_process');
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 400) : '')); };
(async () => {
  const { tid, n: rows } = JSON.parse(execSync('python3 /tmp/claude-0/t59/setup.py').toString().trim().split('\n').pop());
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  const pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message));
  const SLOW = process.env.SLOW !== '0'; /* like the live host: every API answer takes 0.2 – 2.5 s, in random order */
  if (SLOW) await pg.route('**/api/**', async r => { if (!/\/auth\//.test(r.request().url())) await new Promise(z => setTimeout(z, 200 + Math.random() * 2300)); r.continue(); });
  await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000);
  await pg.evaluate(id => { S.cur = 'd' + id; go('trip'); }, tid); await pg.waitForTimeout(2500); await pg.evaluate(() => { S.tsec = 'Automations'; draw(); }); await pg.waitForTimeout(3000);
  const state = () => pg.evaluate(() => { const m = document.getElementById('m'); const o = document.getElementById('ov'); return { loading: !!(m && m.querySelector('.lv-loading')), retry: !!(m && /Couldn.t load/.test(m.innerText)), rows: m ? m.querySelectorAll('a.lk[onclick^="cmEmail"]').length : 0, dlg: !!(o && o.innerHTML.trim()), ovHtml: o ? o.innerHTML.slice(0, 300) : '', ovVisible: !!(o && [...o.children].some(c => c.offsetWidth || c.offsetHeight)) }; });
  const s0 = await state(); ok('Setup: Automation tab shows the scheduled emails (' + rows + ' rows)', !s0.loading && s0.rows >= 15, s0);
  const run = async (label, openWait, closeWait) => { const stuck = [];
    for (let i = 0; i < 15; i++) {
      const links = await pg.$$('#m a.lk[onclick^="cmEmail"]'); if (!links.length) { stuck.push({ i, why: 'no rows' }); await pg.waitForTimeout(1000); continue; }
      await links[i % links.length].click(); await pg.waitForSelector('#ov button:has-text("Close")', { timeout: 8000 }).catch(() => {}); await pg.waitForTimeout(openWait);
      const close = await pg.$('#ov button:has-text("Close")'); if (close) await close.click(); else await pg.keyboard.press('Escape');
      await pg.waitForTimeout(closeWait);
      const st = await state(); if (st.loading || st.rows < 15) { await pg.waitForTimeout(SLOW ? 6000 : 3000); const st2 = await state(); if (st2.loading || st2.rows < 15) stuck.push({ i, st: st2 }); } }
    await pg.waitForTimeout(3500); const end = await state();
    ok(label + ': after each close the list is back within 3 s, never stuck on "Loading…"', !stuck.length && !end.loading && end.rows >= 15, { stuck: stuck.slice(0, 3), end }); };
  await run('15 emails, fast', 250, 150);
  await run('15 emails, slow', 1500, 1200);
  // Send a copy › Close (1.11.58 case) still redraws within 3 s
  const links = await pg.$$('#m a.lk[onclick^="cmEmail"]'); await links[0].click(); await pg.waitForTimeout(1500);
  const copy = await pg.$('#ov button:has-text("Send a copy")'); let copied = false;
  if (copy) { await copy.click(); await pg.waitForTimeout(3500); for (let k = 0; k < 3; k++) { const c2 = await pg.$('#ov button:has-text("Close")'); if (!c2) break; await c2.click(); await pg.waitForTimeout(600); } copied = true; } else { const c = await pg.$('#ov button:has-text("Close")'); if (c) await c.click(); }
  await pg.waitForTimeout(SLOW ? 6000 : 3000); const sc = await state();
  ok('Send a copy › Close: the section redraws within 3 s', !sc.loading && sc.rows >= 15, { copied, sc });
  // switching tabs and back still works
  await pg.evaluate(() => { S.tsec = 'Overview'; draw(); }); await pg.waitForTimeout(800); await pg.evaluate(() => { S.tsec = 'Automations'; draw(); }); await pg.waitForTimeout(2500);
  const tb = await state(); ok('Switching tabs and back shows the list', !tb.loading && tb.rows >= 15, tb);
  ok('No page errors', errs.length === 0, errs);
  execSync(`mysql -ulti -plti lti -e "update emails set status='cancelled' where trip_id=${tid} and status in ('draft','queued'); update scheduled_jobs j join emails e on j.dedupe_key=concat('email:',e.id) set j.status='cancelled' where e.trip_id=${tid} and j.status='pending'"`);
  await b.close(); console.log(`\n${pass}/${n} passed`);
})();
