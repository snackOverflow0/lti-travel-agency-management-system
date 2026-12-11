# LTI 1.11.61i: asset names that change with the build, and a build id

Build on top of **1.11.61h**. **Three files: `index.html`, the entry bundle and the app bundle — plus `api/index.php`.** No database change, no application-code change.

**Testing done for this build**
- The whole app boots from the new file names in a real browser (Chrome, live API): the sidebar renders, the import screen works, the Silver field is there, no page errors.
- `node --check` on both bundles, `php -l` on `api/index.php`, `MANIFEST.sha256` 225/225 against the extracted zip.

## 1. Every asset is named after its own content again
| Before | After |
|---|---|
| `assets/lti-live-2e11139e7c.js` | `assets/lti-live-2f51abf2e6.js` |
| `assets/index-47ed3f7da5.js` | `assets/index-a891b636c5.js` |

`index.html` points at both. **Why:** `/assets/` is served `max-age=31536000, immutable`, so a name that never changes can sit in a browser for a year — that is why every deploy so far needed a Ctrl+Shift+R, and why a forgotten one left an advisor on an old scanner. From this build on, each release ships new names and a plain reload picks them up.

Keep `lti-live-2e11139e7c.js` and `index-47ed3f7da5.js` on the server for a day (a tab opened before the upload still asks for them), then delete them.

## 2. `/api/health` says which build is live
```json
{ "ok": true, "build": "1.11.61i", "version": "1.11.61", "api": "1.11.61", "frontend": "1.11.61",
  "assets": { "index-a891b636c5.js": true, "lti-live-2f51abf2e6.js": true }, "allMatch": true }
```
`build` comes from `const LTI_BUILD` in `public_html/lti/api/index.php`; bump it with every build. `version`/`api`/`frontend`/`allMatch` still pin 1.11.61, so the letter can move without ever turning `allMatch` false.

## Files
- `public_html/lti/index.html`
- `public_html/lti/assets/index-a891b636c5.js` (**new name**), `lti-live-2f51abf2e6.js` (**new name**)
- `public_html/lti/api/index.php`

---

# LTI 1.11.61h: the Silver field on screen

Build on top of **1.11.61g**. **One deployed file:** `public_html/lti/assets/lti-live-2e11139e7c.js`. No database change, no PHP change, `VERSION` stays 1.11.61.

**Testing done for this build** (no database here; no email sent)
- `node --check` passes; the credit scanner still passes its 12 unit cases.
- **End to end in Chrome against the live API**, with the new bundle served to the page: a statement that prints the Silver line sends `sbcSilver: 560` to the server and the review screen shows **560**; a statement without the line leaves the field empty and flagged "Not found in the uploaded PDFs"; the Edit booking dialog shows the field.
- **Real pdf.js + the real scanner** on the statements here (DELAROSA agency, BAILEY guest, PETERS shipboard credits, TEST Idun) and on three synthetic layouts: see below.

## 1. "Silver beverage package and gratuities" is now a field you can see
1.11.61g read the amount and stored it on the booking, but nothing displayed it. Now:

- **Import review screen** › Protection, discounts and credits: the field sits next to the Viking shipboard credit. It shows where its value came from ("From: agency statement"), is **highlighted when the PDFs do not print the line**, and a value typed there wins over the PDF on import.
- **Edit booking** › Protection, discounts and credits: the field shows the stored amount and Save sends it with the other credit fields. Leaving it empty clears it.

Nothing else on either screen changed.

## 2. The two offline PDF checkers list the new field
`tools/viking-credits-check.mjs` and `tools/selfcheck-1.11.45/credits_check.py` (not deployed) now print `sbcSilver` with the other credit fields.

## Testing detail — the credit scanner
Run through the real pdf.js from the live site and the scanner in this bundle:

| PDF | sbcViking | sbcSilver |
|---|---|---|
| Statement row: `Viking Shipboard Credit ($100.00)` with a `($999.00)` column beside it | **100** (1.11.61f read **999**) | – |
| `Viking shipboard credit ($1,100.00)` + `SILVER BEVERAGE PACKAGE AND GRATUITIES ($1,035.00)` in one label | **1,100** | **1,035** |
| Statement with no credit line | null | null |
| Real documents: DELAROSA agency, BAILEY guest, TEST Idun, PETERS shipboard credits | null (correct: those pages print no shipboard credit) | null |

---

# LTI 1.11.61g: SOP wording pass, Silver beverage package, credit scanner

Build on top of **1.11.61f**. **No database change. `VERSION` stays 1.11.61** — `/api/health` cannot tell 1.11.61f from 1.11.61g, so identify this build by `MANIFEST.sha256` and the file hashes in the deploy guide.

**Testing done for this build** (no database here; no email sent)
- `php -l` passes on the five changed PHP files; `node --check` passes on `lti-live-2e11139e7c.js`.
- The 43 bright-green edits of "LTI NEW sop 2.docx" were read out of the document and checked one by one against the rendered email body they belong to (`verify_sop.php`: 39 checks, all pass).
- A word-level diff of every email body against 1.11.61f (`audit_sop_diff.py`): **13 of 19 bodies identical**, and every word inserted in the other 6 is highlighted in the SOP except the two named below.
- The credit scanner was run on the label/amount layouts the Viking PDFs print (`verify_credits.mjs`: 12 checks, all pass).
- **Not run here:** a real import with a Viking invoice that prints the Silver beverage package line, and a real send.

## 1. The 43 SOP edits are in the emails
Everything the advisor marked in bright green in "LTI NEW sop 2.docx" is now in the email bodies. **Only the highlighted words changed**: every other word of every email is byte-identical to 1.11.61f, and the 13 emails with no highlighting at all are untouched.

| Email | What changed |
|---|---|
| Booking Confirmation | New line "You can log in to MyVikingJourney now to start selecting shore excursions. The full list of shore excursions becomes available 6 months before departure." The 124-day sentence now reads "I will reach out about 124 days **and, 270 days if you have upgraded to Viking Airplus,** before departure…". New closing line "Of course, at anytime you have a question, please don't hesitate to call me!" |
| Pre-Departure Recap | Same closing line. |
| Mailing Address Confirmation | The line now reads "…you can reply to this email, **call my Office Manager, Hannah Viscount at (772) 267-9139**, or **text my Office Manager your name and mailing address at (772) 267-9139**." Same closing line. |
| Bon Voyage Package Shipped | "Please let me know once it arrives **and we can go over the package together**." Same closing line. |
| 7 Days to Go | "**Our** emergency contact information **is also** on the front cover…"; "Attach your Viking **Leather** luggage tags…"; "Confirm your flights and seats **with the airline website within 24 hours of departure**"; new closing line "Of course, at anytime while you are traveling, I am available for you, please don't hesitate to call me!" |
| Welcome Home | Referral bonus is **$500 per couple**, not "$100 per traveler". |

The Office Manager's number is the SOP's printed `(772) 267-9139` (`VikingSop::HANNAH_PHONE`); change it there if the office line moves.

**Two words carry a highlighted edit without being highlighted themselves**, because a sentence needs them: the "and" in the 124-day sentence, and "Hannah Viscount" on the first address line (only the number is green there). Nothing else outside the green runs was added, removed or reordered.

## 2. Silver beverage package and gratuities (`sbcSilver`)
The credit scanner now reads the **Silver beverage package and gratuities** line from the Viking PDFs into its own field, `sbcSilver`, next to the other credit fields (`Credits::FIELDS`). It is **null** when the PDFs do not print it — it has no LTI rule and never invents an amount. The value is carried into the booking (`extras.sbcSilver`), the import preview's old → new list and `creditSrc`. **The review screen and Edit booking do not show it yet** (that is a front-end build); the number is recorded and returned by the API.

## 3. The shipboard credit reads the printed amount
`sbcViking` took the first amount printed to the right of the label, so a row that also printed a column ("Eligible / Applied / Remaining", a balance) could read the wrong figure, and a line printed as `Shipboard Credit ($100.00)` was not read at all (the closing bracket defeated the end-anchored amount). It now uses **the amount printed on the line itself** when there is one, and the amount to its right only when the line prints none.

## Files changed since 1.11.61f
- `lti_app/src/VikingSop.php` — the email bodies, `HANNAH_PHONE`
- `lti_app/src/Credits.php` — `FIELDS` + `sbcSilver` from the statement / invoice
- `lti_app/src/Controllers/StatementController.php` — `sbc.silver`, its label
- `lti_app/src/Controllers/BookingController.php` — `extras.sbcSilver` (kept when the booking form does not send it)
- `lti_app/src/Controllers/CreditsController.php` — `sbc.silver` default
- `public_html/lti/assets/lti-live-2e11139e7c.js` — the credit scanner. **The file keeps its 1.11.61 name**, so browsers need **Ctrl+Shift+R** to take it.

---

# LTI 1.11.61: new Viking email automation (SOP)

Upgrade from **1.11.60**. **No database change.** **New JS files.** **New PHP file:** `lti_app/src/VikingSop.php`.

**Testing done for this build** (no database here; no email sent)
- `php -l` passes on every PHP file, and both JS files pass `node --check`.
- New `tools/selfcheck-1.11.61/unit.php`: all passed (schedule dates, skips, blanks, signature, emergency contacts, packing guidance, Rockwell 12 pt HTML).
- Still passing: unit checks 1.11.58 and 1.11.59.
- **Not run here:** a full schedule on a real trip (needs MySQL). Please run the test checklist below on a TEST Viking booking.

## 1. The old Viking email sets are replaced
- **Before:** Viking trips got the RIVERS, OCEANS or EXPEDITIONS emails from the Tern templates.
- **Now:** every Viking booking gets **one set: the Viking Client Email Automation SOP**. The wording is copied from the SOP.
- The RIVERS / OCEANS / EXPEDITIONS tag still turns the automation on for a trip, but the emails are the new set for all three.
- Trips with **another supplier** (Micato, Azamara…) keep their emails as before, because the SOP is written for Viking.
- Emails already sent stay in the history.

## 2. The new set (18 steps)
All times are **6:00 AM New York time**, except Day 1.

| Step | When | Type |
|---|---|---|
| Booking Confirmation | right away (Day 1) | email |
| Travel Insurance: First Reminder | Day 2 | email |
| Travel Insurance: Second Reminder | Day 7 | email |
| Travel Insurance: Final Reminder | Day 13 | email |
| CALL CLIENT: Travel Insurance Deadline Tomorrow | Day 13 | advisor task |
| Final Payment Due in 7 Days | 7 days before the final payment date **on the statement** | email |
| CONTACT CLIENT: Viking Air Plus Flights Now Open | 270 days before departure, **Air Plus bookings only** | advisor task |
| Pre-Departure Recap | 124 days before | email |
| CALL CLIENT: 30-Day Check-In | 30 days before | advisor task |
| Mailing Address Confirmation | 30 days before | email |
| 30-Day Check-In Recap | 29 days before, **draft** for the advisor | email |
| Prepare the Bon Voyage package | 25 days before | **task for Hannah V** (she also gets an email) |
| Bon Voyage Package Shipped | 14 days before, **draft: manual send** | email |
| CALL CLIENT: 10-Day Check-In | 10 days before | advisor task |
| 7 Days to Go: Final Confirmation & Travel Tips | 7 days before | email |
| Welcome Home & Feedback Survey | the day after return | email |
| Next Voyage Ideas ("Where to Next") | 4 days after return; waits for the advisor to pick **3** Library itineraries. The advisor's "pick the ideas" task is due the day after return | email |
| One-Year Trip Anniversary | one year after departure, **only if the client has no new trip** | email |

- **Day N** counts from the booking (deposit) date on the statement. The insurance deadline is deposit date + 14 days.
- A step whose time passed **less than 48 hours ago** goes out right away (catch-up). Older ones show **Skipped · This date has already passed**.
- A booking made more than 13 days ago gets no Booking Confirmation now.
- An email whose step was **already sent** on the trip (by subject) is not sent again.
- **TripMate bought** skips every insurance step. **Balance $0** skips the final payment notice (both still work as in 1.11.60).
- The anniversary email is checked again right before it goes out: a new trip for the client stops it.

## 3. What every email looks like
- **Font: Rockwell, 12 pt** (phones that don't have Rockwell show a similar slab font). Headings are **bold**, details are bullets. This applies to every LTI email.
- Every field is filled in from the booking, the statement, the contact and the advisor's staff profile. If one is missing (e.g. the advisor has no phone), the email is saved as a **draft** with a "Review and send" task and the missing field is named. It is never sent with a blank.
- **Signature:** Sincerely, then the **trip advisor's name in bold**, phone, email.
- "Call me" lines use the **trip advisor's phone**.
- **Tasks** list the client, phone, **Viking confirmation #** and date as bullets, one per line.
- **30-Day Check-In Recap:** LTI writes **What to pack**: typical highs and lows in **°F** for the destination and month, what to wear, and the dress code (country-club casual, no formal nights; practical layers for expeditions). The advisor adds the call notes ("Key items discussed"), checks the text, then sends it.
- **7 Days to Go:** Emergency contacts list **the trip advisor, Andy and Chloe**, each with name and phone (from Staff).
- **Welcome Home:** survey link **https://planningourcruise.com/#survey**, with the **QR code** at the bottom.

## 4. Trips already scheduled
- Within the first hour after the upgrade, the scheduler moves Viking trips that still have **unsent** emails from the old sets to the new set (5 trips per run).
- Unsent old emails are removed and replaced. Steps whose date has passed are skipped. No Booking Confirmation is sent again to an old booking.
- An email you **edited by hand** (1.11.60) is not an old-set email anymore, but if it belongs to the old set it is removed like the others.
- You can also press **Schedule again** on any trip to see the new set right away.

## Test checklist
1. `/api/health`: 1.11.61 ×3, `"allMatch":true`. The footer shows `LTI 1.11.61` (after Ctrl+Shift+R).
2. Staff: check that the advisor, **Andy** and **Chloe** each have a phone number.
3. Import a **TEST** Viking statement (e.g. "TEST Viking Rhine"), with the client email **castelochristopher00@gmail.com**, and start the automation.
   - The preview lists the new steps with their dates (6:00 AM New York).
   - Trip › Automation shows the same list.
4. Open each email: no "(…)" left except "(Notes)" in the 30-Day Recap; Rockwell; bold headings; bullets; signature = **advisor**, phone, email.
5. The Booking Confirmation arrives at castelochristopher00@gmail.com.
6. Open the 30-Day Recap: "What to pack" has °F temperatures and the dress code.
7. Open the 7-day email: the trip advisor, Andy and Chloe with phones.
8. Edit booking › TripMate: bought → the insurance steps show **Skipped**.
9. Remove test data cleans up the TEST trip.

## Files
- `VERSION`, `lti_app/VERSION`
- `lti_app/src/VikingSop.php` (new), `AutomationSchedule.php`, `Template.php`, `Worker.php`
- `lti_app/src/Controllers/StatementController.php`
- `public_html/lti/api/index.php`, `public_html/lti/index.html`
- `public_html/lti/assets/lti-live-2e11139e7c.js`, `index-47ed3f7da5.js`
- `tools/selfcheck-1.11.61/unit.php`

---

# LTI 1.11.60

Upgrade from **1.11.59**. **No database change.** **New JS files.**

**Testing done for this build** (local test copy: MySQL + PHP, TEST data only, no email sent)
- `php -l` passes on every changed PHP file, and the JS passes `node --check`.
- New `tools/selfcheck-1.11.60/server.py`: 13/13. New `tools/selfcheck-1.11.60/ui60.js`: 6/6.
- Still passing:
  - unit checks 1.11.58 and 1.11.59 ("All passed");
  - `tools/selfcheck-1.11.59/server.py` 18/18 and `tools/selfcheck-1.11.55/t55.py` 9/9;
  - the 15-email open/close check 6/6 and Possible test data 5/5;
  - the import screen 11/11 and credits screen 16/16.

## 1. Balance $0 / TripMate bought: the reminders are skipped by themselves
- **Before:**
  - The final payment reminders were left out only when the Viking statement already said "paid in full" at import.
  - A payment recorded later in LTI that brought the balance to $0 left every final payment reminder scheduled.
  - Ticking TripMate in Edit booking "stopped" the insurance emails, and "Schedule again" then restarted them.
- **Now:**
  - When the balance is **$0**, every final payment reminder is **Skipped** ("Paid in full (balance $0): no final payment reminder needed"). This is checked after a payment is recorded, reversed or refunded, after Edit booking, after the credits update and after a statement import. Their open tasks are closed.
  - When **TripMate (travel protection) is bought**, every insurance reminder is **Skipped** ("…travel protection was bought: no insurance reminder needed").
  - In Trip › Automation they are listed with the pill **Skipped** and the reason. They are never sent.
  - "Schedule again" keeps them skipped while the reason holds.
  - If the reason goes away (a payment reversed, so a balance again), they are **scheduled again** by themselves.
  - Nothing else on the trip changes.
- **How to check:** test checklist 2–3.

## 2. Edit a scheduled email before the automation sends it
- **Before:** only drafts could be edited. A scheduled email could only be stopped.
- **Now:**
  - Every scheduled email has **Edit** in Trip › Automation › Scheduled emails, and **Edit before it is sent** in the email window.
  - The editor is the same one as Compose (fields as chips).
  - Saving keeps the email **Scheduled for the same date** and recipients. The text is sent as written: the automation no longer rewrites it, even on "Schedule again".
  - The save is refused, with the problem named, if the text would go out with a blank ("(Ship)") or a field the trip has no value for.
  - An email that has already gone out can't be edited.
- **How to check:** test checklist 4.

## 3. Expedition photos (Library › Photos)
- This is content on the live site (photo files), not code, so it isn't in this release.
- A Claude in Chrome prompt to complete it is in the reply with this release.

## Test checklist
1. `/api/health`: 1.11.60 ×3, `"allMatch":true`. The footer shows `LTI 1.11.60` (after Ctrl+Shift+R).
2. TEST trip (e.g. TEST Micato, RIVERS scheduled, with a final payment date):
   - Record a TEST payment that brings the balance to $0.
   - Trip › Automation: every "Final payment…" email shows **Skipped · Paid in full (balance $0)…**.
   - Press "Schedule again": they stay Skipped.
   - Reverse the payment: they are Scheduled again.
3. Edit booking › TripMate: bought › Save. Every insurance email shows **Skipped · Travel protection was bought…**.
4. Click **Edit** on a scheduled email:
   - Change a sentence › Save changes: the toast says it still goes out on its date, and the list shows it Scheduled.
   - Open it: your text is there. "Schedule again" keeps your text.
   - Type "(Ship)" in it › Save: it is refused with "(Ship)" named.
5. Remove test data cleans up the TEST trip.

## Files
- `VERSION`, `lti_app/VERSION`
- `lti_app/src/AutomationSchedule.php`
- `lti_app/src/Controllers/`: `BookingController.php`, `CreditsController.php`, `EmailController.php`, `PaymentController.php`, `StatementController.php`, `WorkflowController.php`
- `public_html/lti/api/index.php`, `public_html/lti/index.html`
- **New assets:** `public_html/lti/assets/lti-live-57dbed30e8.js`, `public_html/lti/assets/index-139884e28c.js`
- Checks (not uploaded): `tools/selfcheck-1.11.60/` (`server.py`, `ui60.js`, `output.txt`)

## Deploy LTI 1.11.60
1. **Backup:** add `.bak1159` to each file you replace.
2. **New assets** → `htdocs/assets/`: `lti-live-57dbed30e8.js`, `index-139884e28c.js`
3. `lti_app/VERSION` → `htdocs/lti_app/`
4. `lti_app/src/AutomationSchedule.php` → `htdocs/lti_app/src/`
5. The 6 controllers above → `htdocs/lti_app/src/Controllers/`
6. `public_html/lti/api/index.php` → `htdocs/api/`
7. **Last:** `public_html/lti/index.html` → `htdocs/`
8. `traveladvisor.pro/api/health` → `"allMatch":true`, 1.11.60 ×3, both new assets true. Then press Ctrl+Shift+R.

If 1.11.59 isn't live yet, deploy 1.11.59 first (its notes are below).

Keep the old assets (`lti-live-f64feb1d29.js`, `index-c2d67ac7bf.js`) for a day, then delete them.

## If something goes wrong
Rename the `.bak1159` files back. The old `index.html` points to the old assets.

---

