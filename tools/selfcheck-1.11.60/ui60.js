// 1.11.60 screen check (local test copy): Skipped reminders shown with the reason; "Edit" on a scheduled email, saved, still scheduled
const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 400) : '')); };
(async () => {
  const { tid } = JSON.parse(execSync('python3 /tmp/claude-0/t59/setup.py').toString().trim().split('\n').pop());
  // pay the booking in full through the API (TEST invoice), like an advisor recording the final payment
  execSync(`python3 - <<'PY'
import sys; sys.path.insert(0,'/tmp/claude-0/t53'); from common import *
s=login(); tid=${tid}; bid=int(one(f"select id from bookings where trip_id={tid}")); cid=int(one(f"select primary_contact_id from trips where id={tid}"))
s.put(B+'/invoicing/payment-instructions',json={'bank':{'on':False},'other':{'on':True,'text':'Pay by check (TEST)'}})
iid=s.post(B+'/invoices',json={'tripId':tid,'contactId':cid,'bookingId':bid,'currency':'USD','dueDate':'2027-12-15','lines':[{'description':'TEST full payment','quantity':'1','unitPrice':'4000.00'}]}).json()['invoice']['id']
s.post(B+f'/invoices/{iid}/issue',json={'dueDate':'2027-12-15'}); s.post(B+'/payments',json={'invoiceId':iid,'amount':'4000.00','method':'check','reference':'TEST ui60'},headers={'Idempotency-Key':'ui60-%d'%time.time()})
PY`);
  const b = await chromium.launch(); const pg = await (await b.newContext({ viewport: { width: 1440, height: 1000 } })).newPage(); const errs = []; pg.on('pageerror', e => errs.push(e.message));
  await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000);
  await pg.evaluate(id => { S.cur = 'd' + id; go('trip'); }, tid); await pg.waitForTimeout(2500); await pg.evaluate(() => { S.tsec = 'Automations'; draw(); }); await pg.waitForTimeout(3000);
  const sk = await pg.evaluate(() => [...document.querySelectorAll('#m tr')].filter(r => /Final payment/i.test(r.innerText) && /statement automation/.test(r.innerText)).map(r => r.innerText.replace(/\s+/g, ' ')));
  ok('Final payment reminders show "Skipped" with "Paid in full"', sk.length >= 2 && sk.every(x => /Skipped/.test(x) && /Paid in full/.test(x)), sk);
  const btn = await pg.$('#m button[onclick^="lvEditScheduled"]'); ok('Scheduled emails have an "Edit" button', !!btn);
  await btn.click(); await pg.waitForSelector('#em5', { timeout: 8000 }).catch(() => {}); await pg.waitForTimeout(800);
  const dlgTxt = await pg.evaluate(() => (document.getElementById('ov') || {}).innerText || '');
  ok('Edit opens with subject and message, and says it is still scheduled', /Edit before it is sent/.test(dlgTxt) && /Still scheduled/.test(dlgTxt) && !!(await pg.$('#em5')), dlgTxt.slice(0, 200));
  const one = await pg.$('#ov .lv-rte.one'); if (one) { await one.click(); await pg.keyboard.press('End'); await pg.keyboard.type(' - edited'); } else { const old = await pg.inputValue('#em5'); await pg.fill('#em5', old + ' - edited'); } await pg.click('#ov button:has-text("Save changes")'); await pg.waitForTimeout(3000);
  const id = Number(sql(`select id from emails where trip_id=${tid} and subject like '%- edited' limit 1`) || 0);
  ok('Saved: the email keeps its date and stays Scheduled', id > 0 && sql(`select status from emails where id=${id}`) === 'queued', { id });
  await pg.evaluate(() => { try { cl(); } catch (x) {} }); await pg.waitForTimeout(3000);
  const row = await pg.evaluate(() => [...document.querySelectorAll('#m tr')].some(r => /- edited/.test(r.innerText) && /Scheduled/.test(r.innerText)));
  ok('The Automation list shows the edited subject as Scheduled', row);
  ok('No page errors', !errs.length, errs);
  sql(`update emails set status='cancelled' where trip_id=${tid} and status in ('draft','queued')`); sql(`update trips set deleted_at=now() where id=${tid}`);
  await b.close(); console.log(`\n${pass}/${n} passed`);
})();
