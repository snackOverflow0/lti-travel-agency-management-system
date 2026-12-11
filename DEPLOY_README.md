# Deploy LTI 1.11.61
Upgrade from **1.11.60**. **No database change.** If 1.11.60 isn't live yet, deploy it first.

1. **Backup:** add `.bak1160` to each file you replace.
2. **New assets** → `htdocs/assets/`: `lti-live-2e11139e7c.js`, `index-47ed3f7da5.js`
3. `lti_app/VERSION` → `htdocs/lti_app/`
4. `htdocs/lti_app/src/`:
   - `VikingSop.php` (**new file**: upload this before the others)
   - `AutomationSchedule.php`, `Template.php`, `Worker.php`
5. `lti_app/src/Controllers/StatementController.php` → `htdocs/lti_app/src/Controllers/`
6. `public_html/lti/api/index.php` → `htdocs/api/`
7. **Last:** `public_html/lti/index.html` → `htdocs/`
8. `traveladvisor.pro/api/health` → `"allMatch":true`, 1.11.61 ×3, both new assets true. Then press Ctrl+Shift+R.

Keep the old assets (`lti-live-57dbed30e8.js`, `index-139884e28c.js`) for a day, then delete them.

## If something goes wrong
Rename the `.bak1160` files back and delete `VikingSop.php`. The old `index.html` points to the old assets.
Note: within an hour of the upgrade the scheduler moves Viking trips that are already scheduled to the new email set (see the release notes, part 4). Rolling back after that does not bring the old unsent emails back; press "Schedule again" on those trips.
