const { chromium } = require('playwright'); const { execSync } = require('child_process'); const fs = require('fs');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 420) : '')); };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  const open = async (hash) => { const pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(2500); if (hash) { await pg.goto('http://127.0.0.1:8099/index.html#' + hash); await pg.waitForTimeout(2500); } return pg; };
  let pg = await ctx.newPage(); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000); await pg.close();
  // a fresh Testrosa trip with an automation, then archived (cancelled emails)
  execSync('rm -rf /tmp/claude-0/ltitest/lti_app/storage/import_guard'); sql("update trips set deleted_at=now(), source_key=null where name like '%Testrosa%' or name like '%Heart Of Normandy%'"); sql("update bookings set confirmation_number=concat('OLD-',id) where confirmation_number='99992105'");
  const D = JSON.parse(fs.readFileSync('/tmp/claude-0/t42/delarosa45.json', 'utf8')); D.bookingNumber = '99992105'; [['Robert', 'Testrosa'], ['Suzanne', 'Testrosa']].forEach((x, i) => { D.guests[i].first = x[0]; D.guests[i].last = x[1]; D.guests[i].full = 'MR ' + x[0].toUpperCase() + ' TESTROSA'; D.guests[i].email = ''; });
  pg = await open('');
  const tid = await pg.evaluate(async (D) => { const me = await (await fetch('/api/auth/me', { credentials: 'same-origin' })).json(); const post = async (u, body) => (await fetch('/api' + u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.csrf, 'Idempotency-Key': 'ui49-' + Date.now() + Math.random().toString(36).slice(2, 6) }, body: JSON.stringify(body) })).json();
    const r = await post('/statements/import', { docs: [D], choices: { perDay: 4, edits: {}, guests: [], tripId: -1, templateId: -1, schedule: true, automationConfirmed: true } }); await post('/trips/' + r.tripId + '/archive', {}); return r.tripId; }, D);
  const eid = Number(sql(`select id from emails where trip_id=${tid} and status='cancelled' and plan_key is not null order by id limit 1`));
  await pg.evaluate(id => cmEmail(id), eid); await pg.waitForTimeout(2500);
  const rb = await pg.evaluate(() => !!document.getElementById('lvResendBtn'));
  ok('2. Email dialog of a cancelled email has "Resend"', rb); await pg.screenshot({ path: '/tmp/claude-0/t49/2-dialog-resend.png' });
  await pg.click('#lvResendBtn'); await pg.waitForTimeout(2500);
  const after = await pg.evaluate(() => document.body.innerText.slice(0, 3000)); const copy = sql(`select status from emails where trip_id=${tid} order by id desc limit 1`);
  ok('2. Resend opens a draft copy to review (nothing sent)', copy === 'draft' && /Draft/i.test(after) && sql(`select count(*) from scheduled_jobs j join emails e on j.dedupe_key=concat('email:',e.id) where e.trip_id=${tid} and j.status='pending'`) === '0', { copy, dialog: (after.match(/Draft[^\n]{0,40}/i) || [''])[0] }); await pg.close();
  pg = await open(''); await pg.evaluate(id => { S.cur = 'd' + id; go('trip'); }, tid); await pg.waitForTimeout(2500); await pg.click('text=Emails >> nth=-1').catch(() => {}); await pg.waitForTimeout(3000);
  const listTxt = await pg.evaluate(() => document.body.innerText); const nRes = (listTxt.match(/Resend/g) || []).length, nCanc = (listTxt.match(/Cancelled/g) || []).length;
  ok('2. Trip › Emails (archived trip): Resend on the cancelled emails', nRes >= 5 && nCanc >= 5, { resend: nRes, cancelled: nCanc }); await pg.screenshot({ path: '/tmp/claude-0/t49/2-list-resend.png' }); await pg.close();
  // 7. template save error in the dialog + blanks highlighted; check card on the page
  const tpl = Number(sql("select id from email_templates where status='active' order by id limit 1")); const orig = sql(`select hex(body) from email_templates where id=${tpl}`);
  sql(`update email_templates set body=concat(body, '\\nSee you at (Hotel Name).') where id=${tpl}`);
  pg = await open(''); await pg.evaluate(() => go('emt')); await pg.waitForTimeout(4000);
  const card = await pg.evaluate(() => (document.getElementById('lvTplChk') || {}).innerText || '');
  ok('7. Email templates page lists the templates that would fail', /need.* fixing/.test(card) && /\(Hotel Name\)/.test(card), card.slice(0, 200));
  await pg.screenshot({ path: '/tmp/claude-0/t49/7-check-card.png' });
  await pg.evaluate(id => cmTpl(id), tpl); await pg.waitForTimeout(2000); await pg.click('button:has-text("Save template")'); await pg.waitForTimeout(1800);
  const er = await pg.evaluate(() => ({ box: (document.getElementById('lvTplErr') || {}).textContent || '', marks: [...document.querySelectorAll('mark.lv-blank')].map(m => m.textContent) }));
  ok('7. Saving shows the server error inside the dialog and marks the blank', /\(Hotel Name\)/.test(er.box) && er.marks.includes('(Hotel Name)'), er); await pg.screenshot({ path: '/tmp/claude-0/t49/7-save-error.png' }); await pg.close();
  sql(`update email_templates set body=unhex('${orig}') where id=${tpl}`);
  // 4. preview with a real booking + contact
  pg = await open(''); await pg.evaluate(() => go('emt')); await pg.waitForTimeout(1500); await pg.evaluate(id => cmPreview(id), tpl); await pg.waitForTimeout(4000);
  const pv = await pg.evaluate(() => ({ contact: (document.getElementById('pv1') || {}).value, trip: (document.getElementById('pv2') || {}).value, out: ((document.getElementById('pvOut') || {}).innerText || '').slice(0, 160) }));
  ok('4. Preview opens with a real booking and its contact preselected', pv.contact && pv.trip && !/Dear ,|Viking ,/.test(pv.out) && pv.out.length > 20, pv); await pg.close();
  // 9. Compose: friendly fields, template labels with the folder
  pg = await open(''); await pg.evaluate(() => cmCompose()); await pg.waitForTimeout(2500);
  const cp = await pg.evaluate(() => ({ editor: !!document.querySelector('#ov .lv-rte:not(.one)'), help: [...document.querySelectorAll('#ov p.mu')].filter(p => /Variables:/.test(p.textContent) && p.style.display !== 'none').length, fields: [...document.querySelectorAll('#ov .lv-rtefld option')].slice(1, 4).map(o => o.textContent), tpl: [...document.querySelectorAll('#em4 option')].slice(1).map(o => o.textContent).filter(t => /BOOKING CONFIRMATION/i.test(t)) }));
  ok('9. Compose shows friendly field names (no {{codes}} help) and template names with the folder', cp.editor && cp.help === 0 && cp.fields.includes('First name') && cp.tpl.some(t => /\((RIVERS|OCEANS|EXPEDITIONS|[A-Z][a-z]+)\)$/.test(t)), cp);
  await pg.screenshot({ path: '/tmp/claude-0/t49/9-compose.png' }); await pg.close();
  // 6. remove test data dialog: ticks + counts
  pg = await open('settings'); await pg.evaluate(() => lvTestData()); await pg.waitForTimeout(2000);
  const td = await pg.evaluate(() => ({ checked: [...document.querySelectorAll('[class^=td_]:checked')].map(x => x.parentElement.textContent.trim().slice(0, 60)), unchecked: [...document.querySelectorAll('[class^=td_]:not(:checked)')].length, counts: (document.getElementById('tdCounts') || {}).textContent }));
  ok('6. Only Testrosa / 9999… items are pre-ticked', td.checked.length > 0 && td.checked.every(t => /Testrosa|9999/.test(t)), td);
  await pg.evaluate(() => [...document.querySelectorAll('[class^=td_]:checked')].forEach(x => { x.checked = false; x.dispatchEvent(new Event('change')); })); await pg.waitForTimeout(1500);
  const c2 = await pg.evaluate(() => (document.getElementById('tdCounts') || {}).textContent);
  ok('6. Counts update when boxes are unticked', /emails \(0\), documents \(0\), tasks \(0\), payments \(0\)/.test(c2) && c2 !== td.counts, { before: td.counts, after: c2 });
  let posts = 0; pg.on('request', r => { if (/test-data\/remove/.test(r.url())) posts++; });
  await pg.evaluate(() => [...document.querySelectorAll('[class^=td_]')].filter(x => /Testrosa|9999/.test(x.parentElement.textContent)).forEach(x => { x.checked = true; })); await pg.fill('#tdC', 'DELETE');
  const btn = await pg.$('button:has-text("Remove permanently")'); await btn.click(); await btn.click().catch(() => {}); await pg.waitForTimeout(3000);
  ok('6. One request per click (double click = 1 remove request)', posts === 1, { requests: posts }); await pg.close();
  // 5. tooltip text + gone after leaving
  pg = await open(''); let found = false; for (const p of ['dashboard', 'reporting']) { await pg.evaluate(x => { try { go(x); } catch (e) {} }, p); await pg.waitForTimeout(3500); found = await pg.evaluate(() => !!document.querySelector('g.col[data-tip]')); if (found) break; }
  const box = await pg.evaluate(() => { const g = [...document.querySelectorAll('g.col[data-tip]')].find(x => x.getBoundingClientRect().width > 4); if (!g) return null; g.scrollIntoView({ block: 'center' }); const r = g.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2, tip: g.getAttribute('data-tip') }; });
  let vis = null; if (box) { await pg.mouse.move(box.x, box.y, { steps: 4 }); await pg.waitForTimeout(400); vis = await pg.evaluate(() => { const t = document.getElementById('lvTip'); return t && getComputedStyle(t).display !== 'none' ? t.textContent : null; }); }
  await pg.evaluate(() => go('settings')); await pg.waitForTimeout(1500); const left = await pg.evaluate(() => { const t = document.getElementById('lvTip'); return t && getComputedStyle(t).display !== 'none'; });
  ok('5. Reporting tooltip "November 2026 · Booked sales: $…" format, and gone after leaving the page', vis && /^[A-Z][a-z]+ \d{4} · (Booked sales|Bookings|Commission): /.test(vis) && !left, { tip: vis, stillVisibleOnSettings: left }); await pg.close();
  console.log('page errors:', errs.slice(0, 5)); console.log(`\n${pass}/${n} passed`); await b.close();
})();
