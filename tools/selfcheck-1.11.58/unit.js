// LTI 1.11.58: the import schedule summary wording. node tools/selfcheck-1.11.58/unit.js
const fs = require('fs'), path = require('path'); const dir = path.join(__dirname, '../../public_html/lti/assets');
const f = fs.readdirSync(dir).find(x => /^lti-live-.*\.js$/.test(x)); const s = fs.readFileSync(path.join(dir, f), 'utf8');
const i = s.indexOf('function stSummary('); const j = s.indexOf('\n', s.indexOf('return head + (parts.length', i)); const e = x => String(x); eval(s.slice(i, j));
let fail = 0; const ok = (n, c, g) => { console.log((c ? 'PASS ' : 'FAIL ') + n + (c ? '' : ' → ' + g)); if (!c) fail++; };
let r = stSummary({ send: 1, draft: 0, task: 0, skip: 20, skipWhy: { unticked: 20 } }, [{ status: 'send', dateLabel: 'Dec 9' }], 1);
ok('unticked steps', /^1 email \(1 ready, 0 drafts to review\) and 0 tasks.* · 20 steps unticked/.test(r) && !/date has passed/.test(r), r);
r = stSummary({ send: 0, draft: 19, task: 2, noEmail: 19, skip: 0, skipWhy: {} }, [{ status: 'draft', dateLabel: 'Dec 9' }], 19);
ok('no client email', /^19 emails saved as drafts until the client's email is added/.test(r), r);
r = stSummary({ send: 16, draft: 0, task: 2, skip: 4, skipWhy: { past: 2, offAll: 1, noFinal: 1 } }, [{ status: 'send', dateLabel: 'Dec 9' }], 16);
ok('each reason counted', / · 2 dates have passed · 1 step turned off for every booking · 1 without a final payment date/.test(r), r);
console.log(fail ? `\n${fail} FAILED` : '\nAll passed'); process.exit(fail ? 1 : 0);
