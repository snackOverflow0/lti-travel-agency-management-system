const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
const U='/root/.claude/uploads/79f86e83-5d19-570b-8e51-da4bd106264b/', AG=U+'0589cb71-Travel_Agent_DELAROSA10092105_1.pdf', PP=U+'0caaa5b9-PrePurchasedItems_PETERS10170412.pdf', GS='/tmp/claude-0/Guest_DELAROSA10092105.pdf';
let pass = 0, n = 0; const ok = (name, v, info) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (info !== undefined ? ' | ' + JSON.stringify(info) : '')); };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  const open = async (hash) => { const pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(2500); if (hash) { await pg.goto('http://127.0.0.1:8099/index.html#' + hash); await pg.waitForTimeout(2500); } return pg; };
  let pg = await ctx.newPage(); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000); await pg.close();
  // fresh start for booking 10092105: its old trip and booking are moved aside, so the import below creates a NEW trip (item 14)
  sql("update trips t join bookings b on b.trip_id=t.id set t.deleted_at=now(), t.source_key=null where b.confirmation_number='10092105'"); sql("update bookings set confirmation_number=concat('OLD-',id,'-',confirmation_number) where confirmation_number='10092105'");
  const tripsBefore = Number(sql("select max(id) from trips"));
  // A. import screen: every credit field with its source
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(6000);
  const sec = await pg.evaluate(() => { const h = [...document.querySelectorAll('.lv-imsec')].find(x => /Protection, discounts and credits/.test(x.innerText)); return h ? { text: h.innerText, nf: h.querySelectorAll('.lv-nf').length, tm: (h.querySelector('select') || {}).value } : null; });
  ok('A. TripMate select = Declined', sec && sec.tm === 'declined', sec && sec.tm);
  ok('A. "From: agency statement" + per-guest declined shown', sec && /From: agency statement/.test(sec.text) && /Robert Eric Delarosa: declined/i.test(sec.text));
  ok('A. 5 fields highlighted "Not found in the uploaded PDFs"', sec && sec.nf === 5 && /Not found in the uploaded PDFs/.test(sec.text), sec && sec.nf);
  ok('A. "LTI credit rules…" button for the owner', sec && /LTI credit rules/.test(sec.text));
  ok('A. Fare codes shown (DN26)', sec && /DN26/.test(sec.text));
  const s1 = await pg.$('text=Protection, discounts and credits'); if (s1) await s1.scrollIntoViewIfNeeded(); await pg.screenshot({ path: '/tmp/claude-0/t45/A-credits.png' });
  // rules dialog opens
  await pg.evaluate(() => lvCreditRules()); await pg.waitForTimeout(1200); const rt = await pg.evaluate(() => document.body.innerText);
  ok('A. LTI credit rules dialog: 3 rules, off by default', /LTI shipboard credit/.test(rt) && /New onboard booking credit/.test(rt) && /LTI FCV/.test(rt) && !(await pg.$$eval('[id$="_on"]', a => a.some(x => x.checked))));
  await pg.screenshot({ path: '/tmp/claude-0/t45/A-rules.png' }); await pg.keyboard.press('Escape'); await pg.waitForTimeout(500);
  // B. Import without automation -> success, form cleared, trip opens, Trips list has it without reload
  const before = sql("select count(*) from trips"); const cb = await pg.$('label.lv-imcheck input[type=checkbox]'); if (cb && !(await cb.isChecked())) await cb.click(); await pg.waitForTimeout(600);
  await (await pg.$('button[onclick^="lvStImport"]')).click(); await pg.waitForTimeout(800); await (await pg.$('#lvAutoNo')).click(); await pg.waitForTimeout(9000);
  const st = await pg.evaluate(() => ({ pg: S.pg, cur: S.cur, files: (S.lv.st.files || []).length, toast: (document.querySelector('.toast, #toast, [role=status]') || {}).innerText || '', inList: (S.trips || []).some(t => 'd' + t.db === S.cur || t.id === S.cur) }));
  ok('10. After Import: the trip opens and the form is cleared (no double import)', st.pg === 'trip' && st.files === 0, st);
  ok('14. A NEW trip was created and is in the Trips list without reloading', st.inList && Number(String(st.cur).replace(/\D/g, '')) > tripsBefore, { cur: st.cur, tripsBefore });
  await pg.screenshot({ path: '/tmp/claude-0/t45/B-after-import.png' });
  const tid = Number(String(st.cur).replace(/\D/g, ''));
  ok('12. Trip documents have the guest statement and the agency statement', Number(sql(`select count(*) from documents where trip_id=${tid} and deleted_at is null and title like 'Viking guest statement%'`)) >= 1 && Number(sql(`select count(*) from documents where trip_id=${tid} and deleted_at is null and title like 'Viking agency statement%'`)) >= 1);
  // C. Booking edit: sources next to the fields, Cancelled in the status list, Void for the owner
  const bid = Number(sql(`select id from bookings where trip_id=${tid} and confirmation_number='10092105' limit 1`));
  await pg.evaluate(id => lvBkEditDb(id), bid).catch(e => console.log('edit err', e.message)); await pg.waitForTimeout(1500);
  let et = await pg.evaluate(() => document.body.innerText);
  if (!/Protection, discounts and credits/.test(et)) { const fn = await pg.evaluate(() => Object.keys(window).filter(k => /^lvBk/.test(k))); console.log('   booking edit functions:', fn); }
  ok('C. Booking edit shows "From: agency statement" and "Not found in the uploaded PDFs"', /From: agency statement/.test(et) && /Not found in the uploaded PDFs/.test(et));
  ok('13. Booking status list has Cancelled; owner sees Void', await pg.$('#be1 option[value=cancelled]') !== null && /Void booking/.test(et));
  await pg.screenshot({ path: '/tmp/claude-0/t45/C-booking-edit.png' }); await pg.keyboard.press('Escape'); await pg.waitForTimeout(400);
  // D. Archived trip: Emails tab says Cancelled, no Next Voyage banner
  const arch = Number(sql("select t.id from trips t join emails e on e.trip_id=t.id where t.status='Archived' and t.deleted_at is null and e.status='cancelled' order by t.id desc limit 1"));
  const pd = await open(''); await pd.evaluate(id => { S.cur = 'd' + id; S.tsec = 'Emails'; go('trip'); }, arch); await pd.waitForTimeout(3500);
  const dt = await pd.evaluate(() => document.body.innerText);
  ok('11. Archived trip Emails tab shows Cancelled (not Draft)', /Cancelled/.test(dt) && !/\bDraft\b/.test((document => '')(null) || dt.split('Emails').slice(-1)[0].slice(0, 2000).replace(/Draft — needs review/g, '')), arch);
  ok('11. No Next Voyage Ideas banner on the archived trip', !/Next Voyage Ideas/.test(dt));
  await pd.screenshot({ path: '/tmp/claude-0/t45/D-archived-emails.png' });
  // E. Pre-Purchased Items alone, booking in LTI -> old/new preview and Update credits
  const pe = await open('stmt'); await (await pe.$('input[type=file]')).setInputFiles([PP]); await pe.waitForTimeout(6000);
  const pt = await pe.evaluate(() => document.body.innerText);
  ok('8. PETERS alone: "Update shipboard credits" with old → new, no "None of these files" error', /Update shipboard credits/.test(pt) && /From this PDF/.test(pt) && !/None of these files/.test(pt));
  await pe.screenshot({ path: '/tmp/claude-0/t45/E-update-credits.png' });
  // F. Settings card + version label
  const pf = await open('settings'); const ft = await pf.evaluate(() => document.body.innerText);
  ok('Settings › LTI credit rules card', /LTI credit rules/.test(ft)); ok('Frontend version label LTI 1.11.47', /LTI 1\.11\.47/.test(ft));
  console.log('page errors:', errs.slice(0, 5)); console.log(`\n${pass}/${n} passed`); await b.close();
})();
