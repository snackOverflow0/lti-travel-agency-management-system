/* LTI 1.11.61f — per-booking step toggle, collapsed by default.
 *
 * Additive: loaded by index.html, never modifies the minified bundle.
 *
 * Fix over 1.11.61e: the panel was a fixed box at z-index 2147483000 and it
 * covered the import dialog's "Confirm and create" button, so the import could
 * not be completed while it was on screen. It now starts as a small pill, uses a
 * z-index below app dialogs, and only expands when asked.
 */
(function () {
  'use strict';

  var PANEL_ID = 'lti-sop-toggle-panel';
  var Z = 900; /* below app modals, which sit above 1000 */

  function tripIdFromUrl() {
    var m = /#trips?\/(\d+)/.exec(location.hash || '');
    return m ? m[1] : '';
  }

  async function csrf() {
    var r = await fetch('/api/auth/me', { credentials: 'include' });
    var j = await r.json();
    return j.csrf || j.csrfToken;
  }

  async function schedule(tid, keys) {
    var token = await csrf();
    var r = await fetch('/api/trips/' + tid + '/automation/schedule', {
      method: 'POST',
      credentials: 'include',
      headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ skipKeys: keys }),
    });
    var text = await r.text();
    if (!r.ok) throw new Error(text.slice(0, 200));
    return JSON.parse(text);
  }

  function setStatus(msg, bad) {
    var el = document.getElementById('lti-sop-status');
    if (!el) return;
    el.textContent = msg;
    el.style.color = bad ? '#b42318' : '#0a7a3d';
  }

  function build() {
    var pill = document.createElement('button');
    pill.id = PANEL_ID;
    pill.type = 'button';
    pill.textContent = 'Steps';
    pill.title = 'Turn one automation step off or on for this booking';
    pill.style.cssText = 'position:fixed;right:12px;bottom:12px;z-index:' + Z + ';padding:5px 10px;border:1px solid #d0d5dd;border-radius:999px;background:#fff;color:#344054;font:12px system-ui,sans-serif;cursor:pointer;box-shadow:0 2px 8px rgba(16,24,40,.12)';

    var box = document.createElement('div');
    box.id = 'lti-sop-box';
    box.style.cssText = 'display:none;position:fixed;right:12px;bottom:48px;z-index:' + Z + ';background:#fff;border:1px solid #d0d5dd;border-radius:10px;box-shadow:0 8px 24px rgba(16,24,40,.15);padding:12px 14px;font:13px/1.4 system-ui,sans-serif;width:280px';
    box.innerHTML =
      '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">' +
      '<strong>Step for this trip only</strong><button id="lti-sop-close" style="border:0;background:none;font-size:16px;cursor:pointer;line-height:1">×</button></div>' +
      '<div style="color:#667085;margin-bottom:8px">Other bookings are not affected.</div>' +
      '<label style="display:block;margin-bottom:4px">Trip id</label>' +
      '<input id="lti-sop-trip" style="width:100%;box-sizing:border-box;padding:5px 7px;border:1px solid #d0d5dd;border-radius:6px;margin-bottom:8px">' +
      '<label style="display:block;margin-bottom:4px">Step key</label>' +
      '<input id="lti-sop-key" placeholder="sop:ins3" style="width:100%;box-sizing:border-box;padding:5px 7px;border:1px solid #d0d5dd;border-radius:6px;margin-bottom:10px">' +
      '<div style="display:flex;gap:8px">' +
      '<button id="lti-sop-off" style="flex:1;padding:6px 8px;border:1px solid #b42318;background:#b42318;color:#fff;border-radius:6px;cursor:pointer">Turn off</button>' +
      '<button id="lti-sop-on" style="flex:1;padding:6px 8px;border:1px solid #d0d5dd;background:#fff;color:#344054;border-radius:6px;cursor:pointer">Turn on</button>' +
      '</div><div id="lti-sop-status" style="margin-top:8px;min-height:16px"></div>';

    document.body.appendChild(box);
    document.body.appendChild(pill);

    pill.addEventListener('click', function () {
      var open = box.style.display !== 'none';
      box.style.display = open ? 'none' : 'block';
      if (!open) {
        var t = document.getElementById('lti-sop-trip');
        if (!t.value) t.value = tripIdFromUrl();
        document.getElementById('lti-sop-key').focus();
      }
    });
    document.getElementById('lti-sop-close').addEventListener('click', function () { box.style.display = 'none'; });

    document.getElementById('lti-sop-off').addEventListener('click', async function () {
      var tid = (document.getElementById('lti-sop-trip').value || '').trim();
      var key = (document.getElementById('lti-sop-key').value || '').trim();
      if (!/^\d+$/.test(tid) || !/^(?:r\d+|sop):[\w-]+$/.test(key)) { setStatus('Enter a trip id and a step key like sop:ins3', true); return; }
      setStatus('Turning off…');
      try { var r = await schedule(tid, [key]); setStatus('Off. Skipped: ' + ((r.result && r.result.skipped) || 0) + '. Reload the trip to see it.'); }
      catch (e) { setStatus('Failed: ' + e.message, true); }
    });

    document.getElementById('lti-sop-on').addEventListener('click', async function () {
      var tid = (document.getElementById('lti-sop-trip').value || '').trim();
      if (!/^\d+$/.test(tid)) { setStatus('Enter a trip id', true); return; }
      setStatus('Turning back on…');
      try { var r = await schedule(tid, []); setStatus('On. Queued: ' + ((r.result && r.result.queued) || 0) + '. Reload the trip to see it.'); }
      catch (e) { setStatus('Failed: ' + e.message, true); }
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build);
  else build();
})();
