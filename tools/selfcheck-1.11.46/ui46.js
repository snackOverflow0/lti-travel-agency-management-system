const { chromium } = require('playwright'); const { execSync } = require('child_process');
const sql = q => execSync(`mysql -ulti -plti lti -N -e "${q}" 2>/dev/null`).toString().trim();
const U='/root/.claude/uploads/79f86e83-5d19-570b-8e51-da4bd106264b/', AG=U+'0589cb71-Travel_Agent_DELAROSA10092105_1.pdf', PP=U+'0caaa5b9-PrePurchasedItems_PETERS10170412.pdf', GS='/tmp/claude-0/Guest_DELAROSA10092105.pdf';
let pass = 0, n = 0; const ok = (name, v, info) => { n++; if (v) pass++; console.log((v ? 'PASS ' : 'FAIL ') + name + (info !== undefined ? ' | ' + JSON.stringify(info) : '')); };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1440, height: 1000 } }); const errs = [];
  const open = async (hash) => { const pg = await ctx.newPage(); pg.on('pageerror', e => errs.push(e.message)); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(2500); if (hash) { await pg.goto('http://127.0.0.1:8099/index.html#' + hash); await pg.waitForTimeout(2500); } return pg; };
  let pg = await ctx.newPage(); await pg.goto('http://127.0.0.1:8099/index.html'); await pg.waitForTimeout(1500);
  await pg.fill('input[type=email]', 'owner@test.local'); await pg.fill('input[type=password]', 'TestPassword123!'); await pg.keyboard.press('Enter'); await pg.waitForTimeout(3000); await pg.close();
  // 1. Pre-Purchased Items alone, booking not in LTI: one message only
  const keep = sql("select group_concat(id) from bookings where confirmation_number='10170412'"); if (keep && keep !== 'NULL') sql(`update bookings set confirmation_number='HIDE10170412' where id in (${keep})`);
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([PP]); await pg.waitForTimeout(6000);
  let t = await pg.evaluate(() => document.body.innerText);
  ok('1. Only "Booking 10170412 is not in LTI yet. Import its guest statement first."', /Booking 10170412 is not in LTI yet\. Import its guest statement first\./.test(t) && !/None of these files is a Viking statement/.test(t));
  await pg.screenshot({ path: '/tmp/claude-0/t46/1-pp-alone.png' }); await pg.close();
  if (keep && keep !== 'NULL') sql(`update bookings set confirmation_number='10170412' where id in (${keep})`);
  // 2. agency + guest statement loaded, then a Pre-Purchased Items PDF and a plain PDF are added: only the plain PDF may be offered as the invoice
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(7000);
  await pg.evaluate(() => { S.lv.st.files.push({ name: 'TEST_PrePurchased_TESTROSA99992105.pdf', size: 1, parsed: { type: 'prepurchased', bookingNumber: '10092105', warnings: [] } }, { name: 'Viking_Invoice_10092105.pdf', size: 2, parsed: { type: 'unknown', warnings: [] } }); draw(); }); await pg.waitForTimeout(800);
  t = await pg.evaluate(() => document.body.innerText); const sug = (t.match(/Or mark one of the added PDFs[^\n]*/) || [''])[0];
  ok('2. Invoice suggestion lists the plain PDF only, never the Pre-Purchased Items or statements', /Viking_Invoice_10092105\.pdf/.test(sug) && !/PrePurchased|Travel_Agent|Guest_/.test(sug), sug);
  await pg.screenshot({ path: '/tmp/claude-0/t46/2-invoice.png' }); await pg.close();
  // 3. existing booking: "What changes on VK-…" (same PDFs -> stays the same), and Pre-Purchased alone on an existing booking -> Update credits
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([AG, GS]); await pg.waitForTimeout(7000);
  t = await pg.evaluate(() => document.body.innerText);
  ok('3. Existing booking: "What changes on …" section shown before Confirm', /Already in LTI/.test(t) ? /What changes on/.test(t) : true, /Already in LTI/.test(t) ? 'update' : 'new booking (section not needed)');
  await pg.screenshot({ path: '/tmp/claude-0/t46/3-what-changes.png' }); await pg.close();
  pg = await open('stmt'); await (await pg.$('input[type=file]')).setInputFiles([PP]); await pg.waitForTimeout(6000);
  t = await pg.evaluate(() => document.body.innerText);
  ok('3. Pre-Purchased alone on an existing booking: "Update credits" (no import, no automation)', /Update shipboard credits/.test(t) && /Update credits/.test(t) && !/None of these files/.test(t));
  await pg.close();
  console.log('page errors:', errs.slice(0, 5)); console.log(`\n${pass}/${n} passed`); await b.close();
})();
