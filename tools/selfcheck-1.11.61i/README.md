# Self-check 1.11.61i — how the 1.11.61g/h/i work was verified

The scripts behind the 1.11.61g/h/i releases: the SOP wording pass, the Silver
beverage package field, the credit-scanner fix, the cache-busting asset names and the
build id. Committed as they were run, so the checks can be repeated.

Nothing here runs on its own; every script takes its input on the command line.

## sop/ — the 43 highlighted edits of "LTI NEW sop 2.docx"

| Script | What it does |
|---|---|
| `extract_green.py` | reads the docx and writes `sop_green.json`: the 15 paragraphs and 43 bright-green runs, with the email each belongs to |
| `verify_sop.php` | renders every email body from `VikingSop::content()` with a full set of values and checks: every highlighted line is in its email, the wording that was already sent is still there, the replaced wording is gone, and the unhighlighted paragraphs (the 30-Day Recap body, the Stateroom note) were **not** applied → **39/39** |
| `render_bodies.php` | dumps every rendered body to JSON, for the diff below |
| `audit_sop_diff.py` | word-level diff of the old build's bodies against the new: flags any inserted word that is not highlighted → **13 of 19 bodies byte-identical; every inserted word green except two connectives** ("and" in the 124-day sentence, "Hannah Viscount" on the first address line) |

```bash
php sop/verify_sop.php sop/sop_green.json ../server/app
node sop/render_bodies.php ../../server/app/src/VikingSop.php old.json   # php, see file header
python sop/audit_sop_diff.py old.json new.json sop/sop_green.json
```

## credits/ — the credit scanner

| Script | What it does |
|---|---|
| `verify_credits.mjs` | 12 unit cases on the scanner extracted from the bundle: printed amount, amount to the right, inside-label amounts, Silver, no credit line → **12/12** |
| `test_scanner_browser.cjs` | the same scanner against the **real pdf.js from the live site**: synthetic layouts and real statements |
| `make_test_pdfs.py` | builds the synthetic Viking-style statements in `fixtures/` |
| `pdf_from_items.py` | rebuilds a statement from its pdf.js text items, optionally adding a line (used to put a Silver line on a real statement) |

Results on the bundled fixtures: `synthetic_printed_in_label.pdf` → sbcViking **100**
(1.11.61f read **999** from the column) and sbcSilver **560**;
`synthetic_inside_label.pdf` → **1,100** / **1,035**; `synthetic_no_credits.pdf` → all null.

```bash
node credits/verify_credits.mjs ../../server/public/assets/lti-live-*.js
node credits/test_scanner_browser.cjs ../../server/public/assets/lti-live-*.js credits/fixtures/*.pdf
```

## release-tools/ — building and checking a release

| Script | What it does |
|---|---|
| `manifest.py` | `--verify` checks `MANIFEST.sha256` against the tree (BOM and CRLF preserved); `--update <files>` restamps entries; `--rebuild` adds/removes entries after files are renamed |
| `build_zip.py` | rebuilds the release zip from the tree and verifies every entry against it |
| `fingerprint_assets.py` | renames the entry bundles after their own SHA-256 and rewires `index.html` |
| `check_assets.py` | prints the asset names, the index.html references and whether the loader points at the right bundle |
| `cmp_zip.py`, `cmp_entry.py` | compare a zip with the tree, and an entry bundle before/after a rename |

## ui/ — the browser checks

| Script | What it does |
|---|---|
| `test_local_build.cjs` | serves the **built** files from disk (only the API is live) and checks the app boots from the new asset names with no 404, no page errors, and the Silver field reads the statement |
| `test_ui_fields.cjs` | against the live site: the Silver field on the import screen and in Edit booking, with and without a Silver line in the PDF (pass `live` instead of a bundle path to use whatever is deployed) |
| `test_typed_value.cjs` | types an amount in the field and checks it reaches the server and comes back |
| `shots.cjs`, `shot_trip_automation.cjs`, `shot_sent_email.cjs` | the screenshots: the credits section, Trip › Automations with every status, the sent email |

## live/ — the deployed app

Read-only checks (`live_check.py`, `live_bookings.py`, `live_preview.py`, `live_plan.py`,
`show_automation.py`, `check_sends.py`), the immediate test send
(`send_mail_test.py`), and the one write-path test that creates a TEST booking
(`9999002`), verifies import → save → save-without-the-field, and removes it with the
app's own *Remove test data* (`test_write_paths.py`).

```bash
python live/test_write_paths.py <LTISESS-cookie>
```
