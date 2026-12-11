/* End-to-end scanner test: the real pdf.js from the live site reads the PDF, the real scanner (from the patched bundle)
 * turns the items into credits. Runs against the production origin, only reads bytes.
 *
 *   node test_scanner_browser.cjs <bundle.js> <pdf...>
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, 'automation', 'node_modules', 'playwright'));

const bundlePath = process.argv[2];
const pdfs = process.argv.slice(3);

const lines = fs.readFileSync(bundlePath, 'utf8').split('\n');
const start = lines.findIndex((l) => l.includes('var VikingParse = (function () {'));
let end = start;
while (!/^\s*\}\)\(\);\s*$/.test(lines[end])) end++;
const scannerSrc = lines.slice(start, end + 1).join('\n');

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const page = await browser.newPage();
  await page.goto('https://traveladvisor.pro/robots.txt', { waitUntil: 'domcontentloaded', timeout: 60000 });
  // the live CSP forbids new Function(); an inline script tag is allowed ('unsafe-inline'), so install the scanner that way
  await page.addScriptTag({ content: 'var money = function (v) { return v; };\n' + scannerSrc + '\nwindow.__VikingParse = VikingParse;' });

  let fails = 0;
  for (const pdf of pdfs) {
    const b64 = fs.readFileSync(pdf).toString('base64');
    let out;
    try {
      out = await page.evaluate(async ({ b64 }) => {
        const lib = await import(new URL('assets/pdfjs-6.2.108/pdf.min.js', location.href).href);
        lib.GlobalWorkerOptions.workerSrc = new URL('assets/pdfjs-6.2.108/pdf.worker.min.js', location.href).href;
        const bin = atob(b64);
        const bytes = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
        const doc = await lib.getDocument({ data: bytes, isEvalSupported: false }).promise;
        const items = [];
        for (let p = 1; p <= doc.numPages; p++) {
          const tc = await (await doc.getPage(p)).getTextContent();
          tc.items.forEach((i) => {
            if (i.str && i.str.trim())
              items.push({ s: i.str, x: i.transform[4], y: i.transform[5], w: i.width, h: Math.abs(i.transform[3]) || i.height || 0, p });
          });
        }
        return { items: items.length, credits: window.__VikingParse.credits(items) };
      }, { b64 });
    } catch (e) {
      console.log(`FAIL ${path.basename(pdf)}: ${e.message}`);
      fails++;
      continue;
    }
    const c = out.credits;
    console.log(
      `${path.basename(pdf).padEnd(46)} items=${String(out.items).padStart(3)}  ` +
        `sbcViking=${String(c.sbcViking).padEnd(6)} sbcSilver=${String(c.sbcSilver).padEnd(6)} ` +
        `sbcLti=${String(c.sbcLti).padEnd(6)} sbcOnboard=${String(c.sbcOnboard).padEnd(6)} sbcFcv=${String(c.sbcFcv).padEnd(6)} sbcCode=${c.sbcCode}`
    );
  }
  await browser.close();
  process.exit(fails ? 1 : 0);
})();
