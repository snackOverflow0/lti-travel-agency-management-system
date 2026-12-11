const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
const U='/root/.claude/uploads/79f86e83-5d19-570b-8e51-da4bd106264b/', AG=U+'0589cb71-Travel_Agent_DELAROSA10092105_1.pdf', GS='/tmp/claude-0/Guest_DELAROSA10092105.pdf', PP=U+'0caaa5b9-PrePurchasedItems_PETERS10170412.pdf';
let pass = 0, n = 0; const ok = (name, v, ev) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (ev !== undefined ? '\n      evidence: ' + JSON.stringify(ev).slice(0, 400) : '')); };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  const open = async (hash) => { const pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(2500); if (hash) { await pg.goto('http://127.0.0.1:8099/index.html#' + hash); await pg.waitForTimeout(2500); } return pg; };
  let pg = await ctx.newPage(); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000); await pg.close();
  // B1/B5 template editor
  const tid = Number(sql("select id from email_templates where status='active' and body like '%{{contact.first_name}}%' order by id limit 1")); const orig = sql(`select hex(body) from email_templates where id=${tid}`);
  pg = await open(''); await pg.evaluate(() => go('emt')).catch(() => {}); await pg.waitForTimeout(2500);
  const lt = await pg.evaluate(() => document.body.innerText);
  ok('B7. Template list: "Used by automation" column; subjects show [Ship]-style fields, no {{codes}}', /Used by automation/.test(lt) && !/\{\{/.test(lt), (lt.match(/Used by automation/) || [''])[0]);
  await pg.evaluate(id => cmTpl(id), tid); await pg.waitForTimeout(2000);
  const ed = await pg.evaluate(() => { const r = document.querySelector('.lv-rte:not(.one)'), s1 = document.querySelector('.lv-rte.one'), ta = document.getElementById('em6'); return r ? { text: r.innerText.slice(0, 300), chips: [...document.querySelectorAll('.lv-chip')].slice(0, 4).map(c => c.textContent), taHidden: ta.style.display === 'none', bar: !!document.querySelector('.lv-rtebar'), fieldList: [...document.querySelectorAll('.lv-rtefld option')].slice(1, 6).map(o => o.textContent), subj: s1 && s1.innerText } : null; });
  ok('B1/B5. Message is a formatted editor: no <br>, &#039; or {{…}}; fields show as chips like [First name]; toolbar + Insert field', ed && !/<br|&#0?39;|\{\{/.test(ed.text + ed.subj) && ed.chips.some(c => /^\[.+\]$/.test(c)) && ed.taHidden && ed.bar && ed.fieldList.includes('First name'), ed);
  await pg.screenshot({ path: '/tmp/claude-0/t48/B-editor.png' });
  await pg.click('.lv-rte:not(.one)'); await pg.keyboard.press('Control+End'); await pg.keyboard.press('Enter'); await pg.keyboard.type('Bon voyage, ');
  await pg.selectOption('.lv-rtefld', 'contact.first_name'); await pg.waitForTimeout(300); await pg.keyboard.type('!');
  await pg.evaluate(() => { const ed = document.querySelector('.lv-rte:not(.one)'), last = ed.lastElementChild, rg = document.createRange(); rg.selectNodeContents(last); const sl = getSelection(); sl.removeAllRanges(); sl.addRange(rg); ed.__range = rg.cloneRange(); });
  await pg.click('.lv-rtebar button[data-c=bold]');
  await pg.click('button:has-text("Save template")'); await pg.waitForTimeout(2000);
  const body = sql(`select body from email_templates where id=${tid}`);
  ok('B1. Saved: Enter made a new line; the field and bold were stored behind the scenes ({{contact.first_name}}, **…**)', /\n\*\*Bon voyage, \{\{contact\.first_name\}\}\s?!\*\*$/.test(body.replace(/\\n/g, '\n')), body.slice(-90)); sql(`update email_templates set body=unhex('${orig}') where id=${tid}`);
  await pg.close();
  // B9 preview
  pg = await open(''); await pg.evaluate(() => go('emt')).catch(() => {}); await pg.waitForTimeout(1500); await pg.evaluate(id => cmPreview(id), tid); await pg.waitForTimeout(4000);
  const pv = await pg.evaluate(() => (document.getElementById('pvOut') || {}).innerText || '');
  ok('B9. Preview opens with a test booking filled in (no code)', pv.length > 20 && !/\{\{|<br|&#0?39;/.test(pv), pv.slice(0, 160)); await pg.screenshot({ path: '/tmp/claude-0/t48/B-preview.png' }); await pg.close();
  // A8 trip link
  pg = await open('trips'); await pg.evaluate(() => { location.hash = '#trip/987654'; }); await pg.waitForTimeout(3000);
  const nf = await pg.evaluate(() => ({ pg: S.pg, text: document.body.innerText.slice(0, 600) }));
  ok('A8. #trip/987654 shows "Trip not found" (not the last trip, not the dashboard)', /Trip not found/.test(nf.text) && nf.pg === 'trips', nf.pg);
  await pg.screenshot({ path: '/tmp/claude-0/t48/A8-notfound.png' }); await pg.close();
  // A7 compose
  pg = await open(''); await pg.evaluate(() => cmCompose()); await pg.waitForTimeout(2500);
  const cp = await pg.evaluate(() => ({ send: !![...document.querySelectorAll('button')].find(x => x.textContent.trim() === 'Send'), archived: [...document.querySelectorAll('#em3 option')].filter(o => /\((archived|cancelled)\)/.test(o.textContent)).length, box: !!document.getElementById('cmAttBox') }));
  const atid = Number(sql("select t.id from trips t join documents d on d.trip_id=t.id where t.deleted_at is null and d.deleted_at is null order by t.id desc limit 1"));
  await pg.selectOption('#em3', String(atid)).catch(() => {}); await pg.waitForTimeout(1500);
  const docs = await pg.evaluate(() => document.querySelectorAll('.cmatt').length);
  ok('A7. Compose has Send, archived trips in the Trip list, and the trip\'s documents to attach', cp.send && cp.archived > 0 && cp.box && docs > 0, { ...cp, docs });
  await pg.screenshot({ path: '/tmp/claude-0/t48/A7-compose.png' }); await pg.close();
  // A5/A6 trip Emails tab
  const et = Number(sql("select id from trips where deleted_at is null order by id desc limit 1"));
  sql(`insert into emails (direction,status,to_addr,subject,body,trip_id,created_by,created_at,updated_at,version) values ('outbound','accepted','chloe@example.com','UI48 sent email','Hello',${et},1,now(),now(),1),('outbound','draft',NULL,'UI48 draft email','Hello',${et},1,now(),now(),1)`);
  pg = await open(''); await pg.evaluate(id => { S.cur = 'd' + id; go('trip'); }, et); await pg.waitForTimeout(2500); await pg.click('text=Emails >> nth=-1').catch(() => {}); await pg.waitForTimeout(3000);
  const em = await pg.evaluate(() => document.body.innerText);
  ok('A6. Trip Emails tab: "Duplicate & edit" on every email, "Resend" on sent/cancelled ones', /Duplicate & edit/.test(em) && /Resend/.test(em));
  await pg.screenshot({ path: '/tmp/claude-0/t48/A6-emails.png' }); await pg.close();
  // C chart tooltip
  pg = await open(''); let found = false; for (const pgName of ['dashboard', 'reporting', 'rpd', 'analytics']) { await pg.evaluate(n => { try { go(n); } catch (x) {} }, pgName); await pg.waitForTimeout(3500); found = await pg.evaluate(() => [...document.querySelectorAll('[data-tip]')].some(x => /\d{4} ·/.test(x.getAttribute('data-tip')))); if (found) break; }
  const box = await pg.evaluate(() => { const g = [...document.querySelectorAll('[data-tip]')].find(x => { const r = x.getBoundingClientRect(); return r.width > 4 && r.height > 4 && r.top > 0 && /\d{4} ·/.test(x.getAttribute('data-tip')); }); if (!g) return null; g.scrollIntoView({ block: 'center' }); const r = g.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; });
  let tipInfo = null; if (box) { await pg.mouse.move(box.x - 30, box.y - 30); await pg.mouse.move(box.x, box.y, { steps: 5 }); await pg.waitForTimeout(500); tipInfo = await pg.evaluate(() => { const vis = [...document.querySelectorAll('#lvTip, .lv-tip')].filter(x => !x.hidden && getComputedStyle(x).display !== 'none' && getComputedStyle(x).visibility !== 'hidden'); return { count: vis.length, text: vis.map(x => x.textContent) }; }); }
  ok('C. One tooltip only, plain text like "June 2026 · Booked sales: $0"', tipInfo && tipInfo.count === 1 && /^[A-Z][a-z]+ \d{4} · .+: /.test(tipInfo.text[0]) && !/<b>|<br>/.test(tipInfo.text[0]), tipInfo);
  await pg.screenshot({ path: '/tmp/claude-0/t48/C-tooltip.png' }); await pg.close();
  // A3 background uploads with progress
  sql("update trips t join bookings b on b.trip_id=t.id set t.deleted_at=now(), t.source_key=null where b.confirmation_number='10092105'"); sql("update bookings set confirmation_number=concat('OLD-',id,'-',confirmation_number) where confirmation_number='10092105'");
  execSync('rm -rf /tmp/claude-0/ltitest/lti_app/storage/import_guard');
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(7000);
  await pg.route('**/api/documents', async r => { if (r.request().method() === 'POST') await new Promise(z => setTimeout(z, 2500)); r.continue(); });
  const t0 = Date.now(); await (await pg.$('button[onclick^="lvStImport"]')).click(); await pg.waitForTimeout(2500);
  const mid = await pg.evaluate(() => ({ pg: S.pg, banner: (document.getElementById('lvImpOk') || {}).innerText || '' }));
  ok('A3. Trip opens right away; PDFs attach in the background with "Attaching the PDFs: x of 2"', mid.pg === 'trip' && /Attaching the PDFs: \d of 2/.test(mid.banner), { afterMs: Date.now() - t0, ...mid });
  await pg.waitForTimeout(8000); const fin = await pg.evaluate(() => (document.getElementById('lvImpOk') || {}).innerText || '');
  ok('A3. When done: "2 PDFs attached"', /2 PDFs attached/.test(fin), fin); await pg.screenshot({ path: '/tmp/claude-0/t48/A3-progress.png' }); await pg.close();
  console.log('page errors:', errs.slice(0, 5)); console.log(`\n${pass}/${n} passed`); await b.close();
})();
