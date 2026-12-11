# Deploy LTI 1.11.61i
Upgrade from **1.11.61h**. **No database change. No application-code change** — only the file names of the two bundles, `index.html` and the build id in `/api/health`.

1. **Backup:** add `.bak-pre161i` to each file you replace.
2. **New assets** → `htdocs/assets/`: `lti-live-2f51abf2e6.js`, `index-a891b636c5.js`
3. `public_html/lti/api/index.php` → `htdocs/api/`
4. **Last:** `public_html/lti/index.html` → `htdocs/`
5. `traveladvisor.pro/api/health` → `"build":"1.11.61i"`, `"allMatch":true`, 1.11.61 ×3, both new asset names `true`. A plain reload is enough — the new file names bust the cache.

Keep the old assets (`lti-live-2e11139e7c.js`, `index-47ed3f7da5.js`) on the server for a day — a tab opened before the upload still asks for them — then delete them.

## If something goes wrong
Rename the `.bak-pre161i` files back and restore the old `index.html`; it points to the old asset names, which are still on the server.
Nothing else changed in this build, so there is no data to undo.
