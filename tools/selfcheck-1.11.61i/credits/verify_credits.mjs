/* 1.11.62 self-check: the credit scanner (VikingParse.credits) with the label / amount layouts the Viking PDFs print.
   No PDF library needed: the rows below are the items pdf.js hands the parser. */
import fs from 'fs';

const jsFile = process.argv[2] || 'release/public_html/lti/assets/lti-live-2e11139e7c.js';
const src = fs.readFileSync(jsFile, 'utf8').split('\n');
const start = src.findIndex(l => l.includes('var VikingParse = (function () {'));
let end = start;
while (!/^\s*\}\)\(\);\s*$/.test(src[end])) end++;
const VikingParse = new Function('var money = function (v) { return v; };\n' + src.slice(start, end + 1).join('\n') + '\nreturn VikingParse;')();

const W = 60; // item width used by the synthetic rows
// row(page, y, [[x, text], ...]) -> raw pdf.js items
function row(p, y, cells) { return cells.map(([x, s]) => ({ s, x, y, w: s.length * 5.2, h: 8, p })); }
function items(...rows) { return rows.flat(); }

let pass = 0, fail = 0;
function check(name, ok, info) { if (ok) pass++; else fail++; console.log((ok ? 'PASS ' : 'FAIL ') + name + (info !== undefined ? ' | ' + JSON.stringify(info) : '')); }
const j = v => JSON.stringify(v);

console.log('== sbcViking: the printed amount is read');
{
  // The label prints its own amount and the row also carries a right-hand column (the trap the old code fell into).
  const r = VikingParse.credits(items(
    row(1, 700, [[40, 'Viking Shipboard Credit'], [300, '($100.00)'], [430, '($100.00)']])
  ));
  check('label, printed amount, plus a column to the right -> 100 (not the column)', r.sbcViking === 100, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Shipboard Credit'], [300, '$250.00']])));
  check('amount printed to the right, label prints none -> 250', r.sbcViking === 250, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Viking shipboard credit $ 1,100.00']])));
  check('amount inside the label, thousands and a space -> 1100', r.sbcViking === 1100, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Shipboard credits on this booking, if applicable, are not included in the amount above.']])));
  check('the "are not included" footnote is still ignored', r.sbcViking === null, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Promo SBT26- $500 SBC per stateroom']])));
  check('a Promo line is still not a Viking shipboard credit', r.sbcViking === null, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'LTI Shipboard Credit'], [300, '$50.00']])));
  check('LTI shipboard credit still goes to sbcLti only', r.sbcLti === 50 && r.sbcViking === null, r);
}

console.log('== sbcSilver: the Silver beverage package and gratuities line');
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Silver beverage package and gratuities'], [330, '$560.00']])));
  check('label + amount to the right -> 560, sbcViking untouched', r.sbcSilver === 560 && r.sbcViking === null, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Silver Beverage Package and Gratuities ($460.00)']])));
  check('printed amount inside the label, parentheses -> 460', r.sbcSilver === 460, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'SILVER BEVERAGE PACKAGE AND GRATUITIES'], [300, '$1,035.00']])));
  check('upper case, thousands separator -> 1035', r.sbcSilver === 1035, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Viking Shipboard Credit'], [300, '$100.00']])));
  check('no silver line on the PDF -> sbcSilver stays null', r.sbcSilver === null, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Silver beverage package and gratuities'], [330, '$560.00']]), row(1, 688, [[40, 'Silver beverage package and gratuities'], [330, '$560.00']])));
  check('printed on two guest columns -> added up (1120)', r.sbcSilver === 1120, r);
}
{
  const r = VikingParse.credits(items(row(1, 700, [[40, 'Pre-paid gratuities'], [330, '$140.00']])));
  check('plain "Pre-paid gratuities" is not the Silver package', r.sbcSilver === null, r);
}

console.log(`\n${pass}/${pass + fail} passed`);
process.exit(fail ? 1 : 0);
