// LTI 1.11.45 self-check: reads Viking PDFs with the parser in lti-live-*.js and prints every field of
// "Protection, discounts and credits" with its value and where it came from. Nothing is uploaded or saved.
// Usage (needs Node 18+ and: npm i pdfjs-dist@4.10.38):
//   node viking-credits-check.mjs public_html/lti/assets/lti-live-ebb37cbf2f.js Travel_Agent_DELAROSA10092105_1.pdf PrePurchasedItems_PETERS10170412.pdf
import fs from 'fs';
import * as pdfjs from 'pdfjs-dist/legacy/build/pdf.mjs';
const [,, jsFile, ...pdfs] = process.argv;
const src = fs.readFileSync(jsFile, 'utf8').split('\n');
const start = src.findIndex(l => l.includes('var VikingParse = (function () {')); let end = start; while (!/^\s*\}\)\(\);\s*$/.test(src[end])) end++;
const VikingParse = new Function('var money = function (v) { return v; };\n' + src.slice(start, end + 1).join('\n') + '\nreturn VikingParse;')();
const F = [['tripMate', 'Viking travel protection (TripMate)'], ['achPct', 'eCheck/ACH discount (%)'], ['sbcViking', 'Viking shipboard credit'], ['sbcSilver', 'Silver beverage package and gratuities'], ['sbcCode', 'Viking promotion code'], ['sbcLti', 'LTI shipboard credit'], ['sbcOnboard', 'New onboard booking credit'], ['sbcFcv', 'LTI FCV']];
for (const f of pdfs) {
  const doc = await pdfjs.getDocument({ data: new Uint8Array(fs.readFileSync(f)), isEvalSupported: false, verbosity: 0 }).promise; const items = [];
  for (let p = 1; p <= Math.min(doc.numPages, 8); p++) { const tc = await (await doc.getPage(p)).getTextContent(); tc.items.forEach(i => { if (i.str && i.str.trim()) items.push({ s: i.str, x: i.transform[4], y: i.transform[5], w: i.width, h: Math.abs(i.transform[3]) || i.height || 0, p }); }); }
  const r = VikingParse.parse(items), src2 = r.src || {};
  console.log(`\n== ${f.split('/').pop()}  (${r.type}${r.copy ? ', ' + r.copy : ''}, booking ${r.bookingNumber || '?'})`);
  for (const [k, l] of F) { const v = r[k]; const has = !(v === null || v === undefined || v === ''); console.log('  ' + l.padEnd(38) + String(has ? v : '—').padEnd(12) + (has ? 'From: ' + (src2[k] || 'this PDF') : 'Not found in this PDF (LTI rule or other PDFs may fill it)')); }
  if (r.tripMateGuests) console.log('  TripMate per guest: ' + r.tripMateGuests.map(g => g.name + ' = ' + (g.status || 'not on the statement')).join('; '));
  if (r.fareCodes && r.fareCodes.length) console.log('  Codes on the fare: ' + r.fareCodes.join(', '));
  if (r.type === 'prepurchased') { console.log('  Per guest: ' + r.guests.map(g => `${g.name} eligible ${g.eligible} applied ${g.applied} remaining ${g.remaining} purchased ${g.purchased}`).join('; '));
    console.log(`  Booking total: eligible ${r.sbcViking}, applied ${r.sbcApplied}, remaining ${r.sbcRemaining}, purchased activities ${r.sbcPurchased}; status as of ${r.statusAsOf}`);
    if (r.sbcPromo) console.log(`  Promo ${r.sbcPromo.code}: "${r.sbcPromo.description}", Shared ${r.sbcPromo.shared ? 'Yes' : 'No'}, Complimentary ${r.sbcPromo.complimentary ? 'Yes' : 'No'}`); }
}
