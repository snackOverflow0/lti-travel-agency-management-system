// LTI 1.11.59 unit checks (no browser, no server): node tools/selfcheck-1.11.59/unit.js
// The page loader: overlapping loads, a load that ends while a window is open, stale answers, and a stray box left in the window layer.
const fs = require('fs'), path = require('path'); const dir = path.join(__dirname, '../../public_html/lti/assets');
const f = fs.readdirSync(dir).find(x => /^lti-live-.*\.js$/.test(x)); const src = fs.readFileSync(path.join(dir, f), 'utf8');
const code = src.slice(src.indexOf('  var store = {};'), src.indexOf('  function drop()'));
let fail = 0; const ok = (n, c, g) => { console.log((c ? 'PASS ' : 'FAIL ') + n + (c ? '' : ' → ' + JSON.stringify(g))); if (!c) fail++; };
const run = async () => {
  // fake page: #ov (window layer) and #m (page)
  const ov = { innerHTML: '', querySelector: sel => /\.mo|role=dialog|dialog/.test(sel) && /class="mo"|role="dialog"/.test(ov.innerHTML) ? {} : null };
  const m = { querySelectorAll: () => (m.loading ? [{}] : []) };
  const document = { getElementById: id => (id === 'ov' ? ov : id === 'm' ? m : null) };
  let draws = 0; const draw = () => { draws++; }; const W = {}; let tick = null; const setInterval = fn => { tick = fn; };
  const pending = []; const api = (meth, p) => new Promise((res) => pending.push({ p, res })); const ready = () => Promise.resolve(); const errText = e => String(e);
  const wait = ms => new Promise(r => setTimeout(r, ms));
  const ctx = eval('(function(){' + code + '; return { load: load, store: function(){ return store; }, dialogOpen: dialogOpen, strayOv: strayOv, setStore: function(v){ store = v; } }; })()');
  // 1. two loads of the same section overlap (the first one dropped mid-flight): both finish -> the page is redrawn and shows the newest data
  const a = ctx.load('tauto:1', '/trips/1/automation'); await wait(5); delete ctx.store()['tauto:1'];
  const b = ctx.load('tauto:1', '/trips/1/automation'); await wait(5);
  draws = 0; pending[1].res({ v: 'new' }); await wait(5); pending[0].res({ v: 'old' }); await wait(5);
  ok('overlapping loads: newest answer kept, old answer ignored by request id', ctx.store()['tauto:1'].data && ctx.store()['tauto:1'].data.v === 'new', ctx.store()['tauto:1'].data);
  ok('overlapping loads: the page is redrawn (no lost redraw)', draws >= 1, draws);
  // 2. a load ends while a window is open -> exactly one redraw once it closes
  ov.innerHTML = '<div class="mo">email</div>'; draws = 0; delete ctx.store()['tauto:2'];
  ctx.load('tauto:2', '/trips/2/automation'); ctx.load('tauto:3', '/trips/3/automation'); await wait(5);
  pending[2].res({}); pending[3].res({}); await wait(50);
  ok('window open: no redraw while it is open', draws === 0, draws);
  ov.innerHTML = ''; await wait(700);
  ok('window closed: one redraw for both loads', draws === 1, draws);
  // 3. a box left in the window layer with no window (Attachments added after the email window closed) does not block redraws
  ov.innerHTML = '<div id="lvAtt" class="lv-att"><h4>Attachments</h4></div>'; draws = 0;
  ok('stray box in the window layer is not counted as an open window', ctx.dialogOpen() === false && ov.innerHTML === '', ov.innerHTML);
  ctx.load('tauto:4', '/trips/4/automation'); await wait(5); pending[4].res({}); await wait(20);
  ok('…and the page redraws right away', draws === 1, draws);
  // 4. safety net: "Loading…" on screen with nothing loading -> redraw after 3 s, "Couldn't load. Retry" after 10 s
  const realNow = Date.now; let t0 = realNow(); Date.now = () => t0; m.loading = true; draws = 0;
  tick(); t0 += 3500; tick();
  ok('safety net: redraw after 3 s of "Loading…" with nothing loading', draws === 1, draws);
  const el = { outerHTML: '' }; m.querySelectorAll = () => [el]; t0 += 7000; tick();
  ok('safety net: "Couldn’t load. Retry" after 10 s', /Couldn.t load/.test(el.outerHTML) && /Retry/.test(el.outerHTML), el.outerHTML);
  Date.now = realNow;
  // 5. emailAttach only fills its own, still-open email window
  ok('Attachments box is added only while its email window is still open', /var live = function \(\) \{ return !!\(mo0 && mo0\.isConnected/.test(src) && /if \(!live\(\)\) return; var host = mo0/.test(src));
  console.log(fail ? `\n${fail} FAILED` : '\nAll passed'); process.exit(fail ? 1 : 0);
};
run();
