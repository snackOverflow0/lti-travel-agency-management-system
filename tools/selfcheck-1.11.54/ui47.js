const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
const U='/root/.claude/uploads/79f86e83-5d19-570b-8e51-da4bd106264b/', AG=U+'0589cb71-Travel_Agent_DELAROSA10092105_1.pdf', GS='/tmp/claude-0/Guest_DELAROSA10092105.pdf';
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev) : '')); };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  const open = async (hash) => { const pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(2500); if (hash) { await pg.goto('http://127.0.0.1:8099/index.html#' + hash); await pg.waitForTimeout(2500); } return pg; };
  let pg = await ctx.newPage(); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000); await pg.close();
  sql("update trips t join bookings b on b.trip_id=t.id set t.deleted_at=now(), t.source_key=null where b.confirmation_number='10092105'"); sql("update bookings set confirmation_number=concat('OLD-',id,'-',confirmation_number) where confirmation_number='10092105'");
  const load = async (pg) => { await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(7000); const cb = await pg.$('label.lv-imcheck input[type=checkbox]'); if (cb && !(await cb.isChecked())) await cb.click(); await pg.waitForTimeout(600); };
  // 1a. Schedule ticked -> Confirm -> Import without automation
  const t0 = Number(sql('select count(*) from trips')); pg = await open('stmt'); await load(pg);
  await pg.route('**/api/statements/import', async r => { await new Promise(z => setTimeout(z, 3000)); r.continue(); }); // a slow server, like live
  await (await pg.$('button[onclick^="lvStImport"]')).click(); await pg.waitForTimeout(700); await (await pg.$('#lvAutoNo')).click(); await pg.waitForTimeout(800);
  const lock = await pg.evaluate(() => { const b = document.querySelector('button[onclick^="lvStImport"]'); const c = document.querySelector('button[onclick^="lvStCancel"]'); const side = document.querySelector('.lv-imside'); return { busy: S.lv.st.busy, confirmDisabled: b ? b.disabled : 'gone', cancelDisabled: c ? c.disabled : 'gone', progress: (document.getElementById('lvStProg') || {}).textContent || '', side: side ? side.innerText.slice(0, 160) : '' }; });
  await pg.screenshot({ path: '/tmp/claude-0/t47/1-busy.png' });
  ok('1. While importing: Confirm and Cancel disabled, progress shown', lock.confirmDisabled === true && lock.cancelDisabled === true && /Import/.test(lock.progress), lock);
  await pg.evaluate(() => lvStImport(false)).catch(() => {}); // a second click while busy
  await pg.waitForTimeout(12000); await pg.unroute('**/api/statements/import');
  const st = await pg.evaluate(() => ({ pg: S.pg, cur: S.cur, files: (S.lv.st.files || []).length, preview: !!S.lv.st.preview, banner: (document.getElementById('lvImpOk') || {}).innerText || '', inList: (S.trips || []).some(t => 'd' + t.db === S.cur) }));
  const t1 = Number(sql('select count(*) from trips'));
  ok('1. Success message "Imported VK-… · trip created · automation not started"', /Imported VK-10092105.*trip created.*automation not started/.test(st.banner), st.banner);
  ok('1. The trip opens, the form is cleared, the Trips list has it (no reload)', st.pg === 'trip' && st.files === 0 && !st.preview && st.inList, st);
  ok('1. Exactly one trip created (second click ignored)', t1 === t0 + 1, { before: t0, after: t1 });
  await pg.screenshot({ path: '/tmp/claude-0/t47/1-success.png' });
  const bk = await pg.evaluate(() => { const txt = document.body.innerText; return { noBookings: /No bookings yet/.test(txt), hasConf: /10092105/.test(txt) }; });
  await pg.evaluate(() => { try { S.tsec = 'Bookings'; draw(); } catch (x) {} }); await pg.waitForTimeout(1500);
  const bk2 = await pg.evaluate(() => ({ noBookings: /No bookings yet/.test(document.body.innerText), hasConf: /10092105/.test(document.body.innerText) }));
  ok('1.11.54: right after the import the trip shows its booking (Overview and Bookings tab), no "No bookings yet"', !bk.noBookings && !bk2.noBookings && bk2.hasConf, { overview: bk, bookingsTab: bk2 });
  const newTrip = Number(String(st.cur).replace(/\D/g, ''));
  // 1b. the same PDFs again right away -> server guard, nothing new
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(7000);
  const cb2 = await pg.$('label.lv-imcheck input[type=checkbox]'); if (cb2 && await cb2.isChecked()) await cb2.click(); await pg.waitForTimeout(500);
  await (await pg.$('button[onclick^="lvStImport"]')).click(); await pg.waitForTimeout(9000);
  const st2 = await pg.evaluate(() => ({ pg: S.pg, cur: S.cur, banner: (document.getElementById('lvImpOk') || {}).innerText || '' }));
  ok('1. Confirm with Schedule unticked, same PDFs within 60 s: "Already imported…", no second trip', /Already imported a moment ago/.test(st2.banner) && Number(sql('select count(*) from trips')) === t1 && st2.cur === 'd' + newTrip, st2);
  // 1c. error path: the form stays, the server's text shows, buttons come back
  pg = await open('stmt'); await load(pg);
  await pg.route('**/api/statements/import', r => r.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ error: 'Test: the sail date could not be read' }) }));
  await (await pg.$('button[onclick^="lvStImport"]')).click(); await pg.waitForTimeout(700); await (await pg.$('button:has-text("Yes, start the automation")')).click(); await pg.waitForTimeout(3000);
  const st3 = await pg.evaluate(() => ({ pg: S.pg, files: (S.lv.st.files || []).length, err: S.lv.st.error, text: document.body.innerText.includes('Test: the sail date could not be read'), btn: (document.querySelector('button[onclick^="lvStImport"]') || {}).disabled }));
  ok('1. On an error: form kept, server error shown, Confirm usable again', st3.pg === 'stmt' && st3.files === 2 && st3.text && st3.btn === false, st3);
  await pg.screenshot({ path: '/tmp/claude-0/t47/1-error.png' });
  // 3. archived trip offered only under Archived (reopen)
  sql(`update trips set status='Archived', archived_at=now() where id=${newTrip}`); await pg.unroute('**/api/statements/import');
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(7000);
  const sel = await pg.evaluate(() => { const s = [...document.querySelectorAll('select')].find(x => /Create a new trip/.test(x.innerText)); return s ? { value: s.value, selectedText: s.options[s.selectedIndex].text, groups: [...s.querySelectorAll('optgroup')].map(g => g.label + ': ' + g.innerText.trim()) } : null; });
  ok('3. Trip select defaults to "Create a new trip"; the archived trip is under "Archived (reopen)"', sel && sel.selectedText === 'Create a new trip' && sel.groups.some(g => /^Archived \(reopen\)/.test(g)), sel);
  await pg.screenshot({ path: '/tmp/claude-0/t47/3-trip-select.png' }); await pg.close();
  // Settings: Maintenance card
  const pf = await open('settings'); const ft = await pf.evaluate(() => document.body.innerText);
  ok('Settings › Maintenance › Remove test data card (owner)', /Maintenance › Remove test data/.test(ft)); ok('Footer version LTI 1.11.54', /LTI 1\.11\.54/.test(ft));
  await pf.evaluate(() => lvTestData()); await pf.waitForTimeout(1500); const dt = await pf.evaluate(() => document.body.innerText);
  ok('Remove test data dialog: the list first + type DELETE (or "No test data found")', /Remove test data/.test(dt) && (/Type DELETE to confirm/.test(dt) || /No test data found/.test(dt)), (dt.match(/No test data found|Type DELETE to confirm/) || [''])[0]);
  await pf.screenshot({ path: '/tmp/claude-0/t47/tool.png' });
  console.log('page errors:', errs.slice(0, 5)); console.log(`\n${pass}/${n} passed`); await b.close();
})();
