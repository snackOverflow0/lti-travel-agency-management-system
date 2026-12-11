/* LTI live layer (release 1.3.0; 1.11.1 fixes: dashboard layout, Commission and Bookings for every role).
 * Loaded by the app shell after sign-in, once the API adapter has connected the interface.
 * Replaces three pages with versions driven only by the database:
 *   - Dashboard        GET /dashboard/analytics
 *   - Library › Itineraries  folders + templates, create / edit / move / duplicate / archive
 *   - Library › Photos       folders + uploaded images, gallery & table views
 * Pages are sized to the window so they fit on one screen; long lists page instead of scrolling.
 * No sample or placeholder figures: an empty database shows zeros and empty states. */
(function () {
  'use strict';
  var W = window;
  if (W.__LTI_LIVE_LAYER) return;
  W.__LTI_LIVE_LAYER = true;

  /* ------------------------------------------------------------------ API */
  var csrf = '';
  function ApiError(status, message, fields) { this.status = status; this.message = message; this.fields = fields || {}; }
  /* One request. Saves carry an Idempotency-Key; when a save times out or the host answers 502/503/504, it is sent again
   * with the same key, so the server returns the result of the first attempt instead of saving twice. */
  function api(method, path, body, form, key, tries) {
    tries = tries || 0;
    if (method !== 'GET' && !csrf) return ready().then(function () { return api(method, path, body, form, key, tries); });
    if (method !== 'GET' && !form && !key) key = 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
    var headers = { Accept: 'application/json' };
    if (method !== 'GET') headers['X-CSRF-Token'] = csrf;
    if (key) headers['Idempotency-Key'] = key;
    if (body !== undefined && !form) headers['Content-Type'] = 'application/json';
    var again = function () { return new Promise(function (r) { setTimeout(r, 3000 * (tries + 1)); }).then(function () { return api(method, path, body, form, key, tries + 1); }); };
    var canRetry = !form && tries < 2; // 1.11.16: a page load is retried twice when the host answers 502/503/504
    var ctl = new AbortController(); var timer = setTimeout(function () { ctl.abort(); }, form ? 120000 : (method === 'GET' ? 20000 : 45000));
    var json = body === undefined || form ? null : JSON.stringify(body);
    // The web host refuses request bodies over about 1 MB (World Voyage itineraries are 1.5 MB+), so big saves go gzip-compressed.
    var payload = json && json.length > 700000 && typeof CompressionStream === 'function'
      ? new Response(new Blob([json]).stream().pipeThrough(new CompressionStream('gzip'))).arrayBuffer().then(function (buf) { headers['X-LTI-Body-Encoding'] = 'gzip'; return buf; }, function () { return json; })
      : Promise.resolve(body === undefined ? undefined : (form ? body : json));
    return payload.then(function (pb) { return fetch('./api' + path, { method: method, credentials: 'same-origin', headers: headers, signal: ctl.signal, body: pb }); })
      .then(function (r) {
        clearTimeout(timer);
        return r.json().catch(function () { return null; }).then(function (d) {
          if (r.status === 401) { try { localStorage.removeItem('lti-proto-r26'); } catch (x) { } toast('Your session has ended. Please sign in again.'); setTimeout(function () { location.hash = '#/login'; location.reload(); }, 900); }
          if (!r.ok) {
            if (canRetry && ([502, 503, 504].indexOf(r.status) >= 0 || (key && r.status === 409 && d && /still being processed/.test(d.error || '')))) return again();
            throw new ApiError(r.status, (d && d.error) || ('Request failed (' + r.status + ')'), d && d.fields);
          }
          return d;
        });
      }, function (e) {
        clearTimeout(timer);
        if (canRetry) return again();
        throw new ApiError(0, e && e.name === 'AbortError' ? 'The server did not answer in time. Please try again.' : 'Cannot reach the server. Check your connection and try again.');
      });
  }
  function errText(e) { if (!e) return 'Request failed'; var f = e.fields && Object.keys(e.fields).length ? ': ' + Object.values(e.fields).join('; ') : ''; return (e.message || 'Request failed') + f; }
  /* Who is signed in (and the CSRF token). If this fails it is asked again on the next request, so Retry always works. */
  var readyP = null;
  function ready() {
    if (!readyP) readyP = api('GET', '/auth/me').then(function (r) { csrf = r.csrf; W.__LTI_USER = r.user; return r.user; }, function (e) { readyP = null; throw e; });
    return readyP;
  }
  function can(p) { var u = W.__LTI_USER; return !!(u && u.permissions && u.permissions.indexOf(p) >= 0); }

  /* Small cache: one request per key, page redraws when data arrives (not while a dialog is open). */
  var store = {};
  /* 1.11.59: content left in the window layer with no window around it (e.g. an Attachments box added after its email window was closed) is
     cleared, so it can't block the page's redraw ("Loading…" for good after opening and closing several emails) */
  function strayOv() { var o = document.getElementById('ov'); if (o && o.innerHTML.trim() && !o.querySelector('.mo, [role=dialog], dialog')) { o.innerHTML = ''; return true; } return false; }
  W.__lvStrayOv = strayOv;
  function dialogOpen() { strayOv(); var o = document.getElementById('ov'); return !!(o && o.innerHTML.trim()); }
  /* 1.11.58: a load that ends while a window is open (e.g. after Send a copy) redraws when the window closes; before, the page kept "Loading…" until a reload */
  var drawWaiting = false;
  function redraw() { if (!dialogOpen()) { draw(); return; } if (drawWaiting) return; drawWaiting = true;
    (function wait() { setTimeout(function () { if (dialogOpen()) return wait(); drawWaiting = false; draw(); }, 300); })(); }
  var RID = 0;
  function load(key, path, maxAgeMs) {
    var s = store[key];
    if (s && s.path === path && (s.data || s.error || s.loading) && !(maxAgeMs && s.at && Date.now() - s.at > maxAgeMs && !s.loading)) return s;
    s = store[key] = { path: path, data: s && s.path === path ? s.data : null, error: null, loading: true, at: 0, rid: ++RID, since: Date.now() };
    var rid = s.rid;
    /* 1.11.59: an answer for an older request (by request id) is ignored, but every finished load still redraws (once, when no window is open),
       so a page can't be left on "Loading…" because its redraw was dropped */
    ready().then(function () { return api('GET', path); }).then(function (d) { if (store[key] === s && s.rid === rid) { s.data = d; s.at = Date.now(); } })
      .catch(function (e) { if (store[key] === s && s.rid === rid) s.error = errText(e); })
      .then(function () { s.loading = false; redraw(); });
    return s;
  }
  function anyLoading() { return Object.keys(store).some(function (k) { return store[k] && store[k].loading; }); }
  /* 1.11.59 safety net: "Loading…" on the page (no window open) for 3 s with nothing loading -> redraw; still there after 10 s -> "Couldn't load. Retry" */
  var LOADING_SINCE = 0, LOADING_REDRAWN = false;
  setInterval(function () { try {
    strayOv(); var m = document.getElementById('m'); var ld = m ? m.querySelectorAll('.lv-loading') : [];
    if (!ld.length || dialogOpen()) { LOADING_SINCE = 0; LOADING_REDRAWN = false; return; }
    if (!LOADING_SINCE) { LOADING_SINCE = Date.now(); LOADING_REDRAWN = false; return; }
    var age = Date.now() - LOADING_SINCE;
    if (age > 10000) { [].forEach.call(ld, function (x) { x.outerHTML = '<div class="err" role="alert">Couldn’t load. <button class="btn o s" onclick="lvRetry()">Retry</button></div>'; }); LOADING_SINCE = 0; LOADING_REDRAWN = false; }
    else if (age > 3000 && !LOADING_REDRAWN && !anyLoading() && !drawWaiting) { LOADING_REDRAWN = true; draw(); }
  } catch (x) { } }, 1000);
  function drop() { for (var i = 0; i < arguments.length; i++) delete store[arguments[i]]; } W.__lvDropStore = drop; /* 1.11.55 */ W.__lvDropPrefix = function (p) { Object.keys(store).forEach(function (k) { if (k.indexOf(p) === 0) delete store[k]; }); }; /* 1.11.57 */
  function view(s, fn) {
    if (s.error && !s.data) return '<div class="err" role="alert">' + esc(s.error) + ' <button class="btn o s" onclick="lvRetry()">Retry</button></div>';
    if (!s.data) return '<div class="lv-loading" role="status"><span></span>Loading…</div>';
    return fn(s.data);
  }
  W.lvRetry = function () { store = {}; draw(); };

  /* -------------------------------------------------------------- helpers */
  S.lv = S.lv || {};
  var L = S.lv;
  L.per = L.per || 'ytd'; L.chart = L.chart || 'sales'; L.side = L.side || 'mix'; L.pg = L.pg || {};
  L.itFolder = L.itFolder === undefined ? null : L.itFolder; L.phFolder = L.phFolder === undefined ? null : L.phFolder;
  L.phView = L.phView || 'gal'; L.sel = {};
  var e = function (v) { return esc(v == null ? '' : v); };
  var CCY = 'USD';
  function money(n, compact) {
    n = Number(n) || 0;
    var opts = { style: 'currency', currency: CCY, maximumFractionDigits: 0 };
    if (compact && Math.abs(n) >= 10000) { opts.notation = 'compact'; opts.maximumFractionDigits = 1; }
    try { return new Intl.NumberFormat('en-US', opts).format(n); } catch (x) { return '$' + Math.round(n).toLocaleString('en-US'); }
  }
  function fdate(d) { if (!d) return '—'; var t = new Date(String(d).slice(0, 10) + 'T00:00:00'); return isNaN(t) ? e(d) : t.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }); }
  function fshort(d) { if (!d) return ''; var t = new Date(String(d).slice(0, 10) + 'T00:00:00'); return isNaN(t) ? '' : t.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }); }
  function fdue(d) { if (!d) return ''; var t = new Date(String(d).slice(0, 10) + 'T00:00:00'); if (isNaN(t)) return String(d); var o = { month: 'short', day: 'numeric' }; if (t.getFullYear() !== new Date().getFullYear()) o.year = 'numeric'; return t.toLocaleDateString('en-US', o); }
  function fph(s) { var raw = String(s || '').trim(); if (!raw) return ''; var d = raw.replace(/\D/g, ''); var x = ''; var m = raw.match(/\s*(?:x|ext\.?)\s*(\d+)$/i); if (m) { x = ' ext. ' + m[1]; d = raw.slice(0, m.index).replace(/\D/g, ''); }
    if (d.length === 11 && d.charAt(0) === '1') d = d.slice(1); else if (d.length === 10 && raw.charAt(0) === '+') return raw;
    if (d.length === 10 && (raw.charAt(0) !== '+' || /^\+1/.test(raw))) return '(' + d.slice(0, 3) + ') ' + d.slice(3, 6) + '-' + d.slice(6) + x;
    return raw.replace(/\s+/g, ' '); }
  try { window.lvFd = fdue; window.lvPh = fph; } catch (x) { }
  var RC_LABEL = { ConfNumber: 'Conf #', StartDate: 'Start date', DaysOverdue: 'Days overdue', OpenInvoices: 'Open invoices', SupplierInvoice: 'Supplier invoice', AgencyExpected: 'Agency expected', AgencyReceived: 'Agency received', AdvisorShare: 'Advisor share', AdvisorPaid: 'Advisor paid', AdvisorPayable: 'Advisor payable', BookedSales: 'Booked sales', SupplierCost: 'Supplier cost', SupplierCosts: 'Supplier costs', SupplierUnpaid: 'Supplier unpaid', CommissionExpected: 'Commission expected', AcceptedValue: 'Accepted value', AcceptanceRate: 'Acceptance rate' };
  var RC_MONEY = /^(Amount|Invoiced|Paid|Balance|Refunded|SupplierCosts?|SupplierUnpaid|CommissionExpected|AgencyExpected|AgencyReceived|AdvisorShare|AdvisorPaid|AdvisorPayable|BookedSales|AcceptedValue)$/;
  function rcLabel(c) { return RC_LABEL[c] || String(c || '').replace(/_/g, ' ').replace(/([a-z])([A-Z])/g, '$1 $2').replace(/^./, function (t) { return t.toUpperCase(); }); }
  function rcMoney(v, cur) { var n = Number(v); if (v === null || v === '' || isNaN(n)) return '—'; var s = n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); return (!cur || cur === 'USD') ? (n < 0 ? '−$' + s.slice(1) : '$' + s) : s + ' ' + cur; }
  window.lvRcL = rcLabel;
  window.lvRcH = function (c) { return RC_MONEY.test(c) || /^(Bookings|Quotes|Draft|Sent|Accepted|Rejected|Expired|Converted|OpenInvoices|DaysOverdue)$/.test(c) ? ' class="lv-num"' : ''; };
  window.lvRc = function (c, v, row) {
    if (RC_MONEY.test(c)) return '<td class="lv-num">' + e(rcMoney(v, row && row.Currency)) + '</td>';
    if (v === null || v === undefined || v === '') return '<td><span class="mu">—</span></td>';
    if (/^\d{4}-\d{2}-\d{2}( |T|$)/.test(String(v))) return '<td class="lv-nw">' + e(fdate(v)) + '</td>';
    if (c === 'Status' || c === 'Category' || c === 'Method' || c === 'Verification') return '<td class="lv-nw">' + e(String(v).replace(/_/g, ' ').replace(/^./, function (t) { return t.toUpperCase(); })) + '</td>';
    if (window.lvRcH(c)) return '<td class="lv-num">' + e(v) + '</td>';
    return '<td>' + e(v) + '</td>';
  };
  function frange(a, b) {
    if (!a) return '—';
    var y = String(a).slice(0, 4), yNow = String(new Date().getFullYear()), sameMonth = b && String(a).slice(0, 7) === String(b).slice(0, 7);
    var end = b ? (sameMonth ? ' – ' + Number(String(b).slice(8, 10)) : ' – ' + fshort(b)) : '';
    return fshort(a) + end + (y !== yNow || (b && String(b).slice(0, 4) !== y) ? ', ' + (b ? String(b).slice(0, 4) : y) : '');
  }
  function delta(cur, prev) {
    if (!prev) return cur ? '<span class="lv-up">New this period</span>' : '<span class="mu">No bookings yet</span>';
    var p = Math.round((cur - prev) / prev * 100);
    return '<span class="' + (p >= 0 ? 'lv-up' : 'lv-down') + '">' + (p >= 0 ? '▲ ' : '▼ ') + Math.abs(p) + '%</span> vs previous period';
  }
  /* How many rows fit in a box of the given height (keeps pages free of scrolling). */
  function fit(boxPx, rowPx, min, max) { return Math.max(min, Math.min(max, Math.floor(boxPx / rowPx))); }
  function availH() { var m = document.getElementById('m'); var top = m ? m.getBoundingClientRect().top : 64; return Math.max(420, W.innerHeight - top); }
  function pager(key, total, size) {
    var req = L.pg[key] || 1, n = Math.max(1, Math.ceil(total / size)), p = Math.min(Math.max(1, req), n); L.pg[key] = p;
    if (p !== req) setTimeout(function () { if (!dialogOpen()) draw(); }, 0); // the list shrank (e.g. after archiving): load the last page that exists
    return { page: p, pages: n, from: (p - 1) * size, to: Math.min(total, p * size),
      html: function (noun) {
        if (!total) return ''; // the list's own empty state says it (and folders may still be listed above)
        var nn = total === 1 && /s$/.test(noun) ? noun.slice(0, -1) : noun;
        return '<div class="lv-pgn"><span class="mu">' + (n === 1 ? total + ' ' + nn : 'Showing ' + ((p - 1) * size + 1) + '–' + Math.min(total, p * size) + ' of ' + total + ' ' + noun) + '</span>' +
          (n > 1 ? '<div class="row"><button class="btn o s" aria-label="Previous page" ' + (p <= 1 ? 'disabled' : '') + ' onclick="lvPage(\'' + key + '\',-1)">←</button><b class="pnum">' + p + ' / ' + n + '</b><button class="btn o s" aria-label="Next page" ' + (p >= n ? 'disabled' : '') + ' onclick="lvPage(\'' + key + '\',1)">→</button></div>' : '') + '</div>';
      } };
  }
  W.lvPage = function (key, d) { L.pg[key] = (L.pg[key] || 1) + d; draw(); };
  function statusPill(s) { var map = { Inquiry: 'Draft', Planning: 'Planning', Proposal: 'Planning', Approved: 'Confirmed', Booked: 'Confirmed', Traveling: 'Traveling', Traveled: 'Completed' }; return '<span class="pl ' + (map[s] || 'Draft') + '">' + e(s) + '</span>'; }

  /* Tooltip shared by charts: any element with data-tip. */
  var tipEl = null;
  document.addEventListener('mouseover', function (ev) { if (true) return; /* 1.11.48: one tooltip only (the plain-text one that follows the mouse, below) */
    var t = ev.target.closest && ev.target.closest('[data-tip]');
    if (!t) { if (tipEl) tipEl.hidden = true; return; }
    if (!tipEl) { tipEl = document.createElement('div'); tipEl.className = 'lv-tip'; tipEl.setAttribute('role', 'tooltip'); document.body.appendChild(tipEl); }
    tipEl.innerHTML = t.getAttribute('data-tip'); tipEl.hidden = false;
    var r = t.getBoundingClientRect(), w = tipEl.offsetWidth;
    tipEl.style.left = Math.max(8, Math.min(W.innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + 'px';
    tipEl.style.top = Math.max(8, r.top - tipEl.offsetHeight - 8) + 'px';
  });

  /* ============================================================ DASHBOARD */
  var PERIODS = [['mtd', 'Month to date', 'MTD'], ['qtd', 'Quarter to date', 'QTD'], ['ytd', 'Year to date', 'YTD'], ['12m', 'Last 12 months', '12 mo']];
  W.lvPer = function (p) { L.per = p; L.pg.up = 1; draw(); };
  W.lvChart = function (c) { L.chart = c; draw(); };
  W.lvSide = function (c) { L.side = c; draw(); };
  W.lvTaskDone = function (id) {
    api('POST', '/tasks/' + id + '/complete').then(function () { toast('Task completed'); drop('dash'); draw(); }).catch(function (x) { toast(errText(x)); });
  };

  function kpi(label, value, sub, onclick, tone) {
    return '<button class="k kx lv-k" type="button"' + (onclick ? ' onclick="' + onclick + '"' : ' disabled') + '><span>' + label + '</span><b' + (tone ? ' class="lv-' + tone + '"' : '') + '>' + value + '</b><small class="mu">' + sub + '</small></button>';
  }

  /* Dashboard (1.6.1), laid out like Tern's home page and sized to the window (no page scrolling):
   * greeting and quick actions · At a glance (period KPIs + 12-month chart) · This week · Upcoming departures · Payments due · Tasks. */
  function daysUntil(d) { if (!d) return null; var t = new Date(String(d).slice(0, 10) + 'T00:00:00'), n = new Date(); n.setHours(0, 0, 0, 0); return Math.round((t - n) / 86400000); }
  function whenText(n) { return n === null ? '' : n === 0 ? 'today' : n === 1 ? 'tomorrow' : n === -1 ? 'yesterday' : n > 0 ? 'in ' + n + ' days' : Math.abs(n) + ' days ago'; }
  function listCard(title, sub, link, rows, empty, key, noun, renderRow) {
    var size = L.fitRows || 5, p = pager(key, rows.length, size);
    return '<section class="cd lv-card lv-lcard"><header><h2>' + title + (sub ? ' <span class="mu lv-small">' + sub + '</span>' : '') + '</h2>' + (link || '') + '</header><div class="lv-list">' +
      (rows.length ? rows.slice(p.from, p.to).map(renderRow).join('') : '<div class="em2">' + empty + '</div>') + '</div>' + (rows.length > size ? p.html(noun) : '') + '</section>';
  }
  /* 1.11.55: "Payments recorded" (client payments in the finance period) on the Dashboard, linking to Payments › Client payments */
  function payRec() { if (!can('finance.view')) return ''; var f = load('fdash', '/finance/dashboard', 60000); if (!f.data || !f.data.metrics || !f.data.metrics.paymentsRecorded) return '';
    var m = f.data.metrics.paymentsRecorded, by = m.byCurrency || {}, ks = Object.keys(by), v = ks.length ? ks.map(function (c) { return money2(by[c], c); }).join(' · ') : money2(0, 'USD'), fl = f.data.filters || {};
    return '<p class="lv-small" style="margin:8px 0 0"><span class="mu">Payments recorded' + (fl.from ? ' (' + e(fshort(fl.from)) + ' – ' + e(fshort(fl.to)) + ')' : '') + ':</span> <b>' + e(v) + '</b> · <a class="lk" onclick="S.tab.pay=\'Client payments\';go(\'payments\')">Client payments</a></p>'; }
  function dashboard() {
    var s = load('dash', '/dashboard/analytics?period=' + L.per, 60000);
    var h = new Date().getHours(), first = String((W.__LTI_USER && (W.__LTI_USER.fullName || W.__LTI_USER.full_name)) || '').split(' ')[0];
    var today = new Date().toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' });
    var acts = (can('bookings.manage') ? '<button class="btn g1" onclick="go(\'stmt\')">' + ic('file', 14) + ' Import Viking statement</button>' : '') +
      (typeof W.addT === 'function' && can('trips.edit') ? '<button class="btn o" onclick="addT()">+ Trip</button>' : '') +
      (typeof W.bkEdit === 'function' && can('bookings.manage') ? '<button class="btn o" onclick="bkEdit(\'\')">+ Booking</button>' : '');
    var head = '<div class="hd lv-dhd"><div><h1>' + (h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening') + (first ? ', ' + e(first) : '') + '</h1><p>' + today + ' · Luxury Travel Institute</p></div><div class="row">' + acts + '</div></div>';
    return head + view(s, function (d) {
      CCY = d.currency || 'USD';
      var k = d.kpis, cm = d.commission;
      var stat = function (label, value, sub, click, tone) { return '<button class="lv-stat' + (tone ? ' ' + tone : '') + '"' + (click ? ' onclick="' + click + '"' : ' disabled') + '><span>' + label + '</span><b>' + value + '</b><small>' + sub + '</small></button>'; };
      var stats = stat('Sales volume', money(k.bookedSales), delta(k.bookedSales, k.bookedSalesPrev), "go('bookings')") +
        stat('Bookings', String(k.bookings), k.bookings ? 'Avg ' + money(k.avgBooking) : 'None in this period', "go('bookings')") +
        (cm ? stat('Commission', money(cm.expected), money(cm.received) + ' received', "go('commission')", 'gold') : stat('Commission on sales', money(k.commissionOnSales), 'Expected on these bookings', null, 'gold')) +
        stat('Active trips', String(k.openTrips), k.traveling + ' traveling · ' + k.departingIn30Days + ' leave in 30 days', "go('trips')");
      if (['sales', 'bookings', 'comm'].indexOf(L.chart) < 0) L.chart = 'sales';
      var chartTabs = [['sales', 'Sales'], ['bookings', 'Bookings']].concat(cm ? [['comm', 'Commission']] : []);
      L._chartData = d;
      var glance = '<section class="cd lv-card lv-glance"><header><h2>At a glance' + (d.otherCurrencyBookings ? ' <span class="mu lv-small" data-tip="' + d.otherCurrencyBookings + ' booking(s) in other currencies are not in these ' + e(d.currency) + ' totals">· ' + e(d.currency) + '</span>' : '') + '</h2>' +
        '<div class="seg lv-seg" role="group" aria-label="Period">' + PERIODS.map(function (p) { return '<button class="' + (L.per === p[0] ? 'on' : '') + '" title="' + p[1] + '" onclick="lvPer(\'' + p[0] + '\')">' + p[2] + '</button>'; }).join('') + '</div></header>' +
        '<div class="lv-stats">' + stats + '</div>' + payRec() + '<div class="lv-glance-chart"><div class="seg lv-seg lv-chart-tabs">' + chartTabs.map(function (c) { return '<button class="' + (L.chart === c[0] ? 'on' : '') + '" onclick="lvChart(\'' + c[0] + '\')">' + c[1] + '</button>'; }).join('') + '</div><div class="lv-chart" data-lv-chart="1"></div></div></section>';
      // This week
      var wk = d.week || [], todayIso = d.asOf;
      var week = '<section class="cd lv-card lv-week"><header><h2>This week</h2><span class="mu lv-small">' + (wk.length ? fshort(wk[0].date) + ' – ' + fshort(wk[6].date) : '') + '</span></header><div class="lv-wkdays">' +
        wk.map(function (x) { var t = new Date(x.date + 'T00:00:00'), lines = [];
          if (x.departures.length) lines.push('<span class="lv-ev dep" data-tip="Departing: ' + e(x.departures.join(', ')) + '">' + ic('plane', 11) + x.departures.length + '</span>');
          if (x.returns.length) lines.push('<span class="lv-ev ret" data-tip="Returning: ' + e(x.returns.join(', ')) + '">' + ic('home', 11) + x.returns.length + '</span>');
          if (x.tasks) lines.push('<span class="lv-ev tsk" data-tip="' + x.tasks + ' task' + (x.tasks === 1 ? '' : 's') + ' due">' + ic('check', 11) + x.tasks + '</span>');
          if (x.emails) lines.push('<span class="lv-ev eml" data-tip="' + x.emails + ' scheduled email' + (x.emails === 1 ? '' : 's') + '">' + ic('mail', 11) + x.emails + '</span>');
          return '<div class="lv-wkday' + (x.date === todayIso ? ' on' : '') + '"><small>' + t.toLocaleDateString('en-US', { weekday: 'short' }) + '</small><b>' + t.getDate() + '</b>' + (lines.join('') || '<span class="mu lv-small">—</span>') + '</div>'; }).join('') +
        '</div><p class="lv-legend mu">' + ic('plane', 11) + ' departures · ' + ic('home', 11) + ' returns · ' + ic('check', 11) + ' tasks · ' + ic('mail', 11) + ' emails</p></section>';
      // Lists
      var up = listCard('Upcoming departures', '', '<a class="lk" onclick="go(\'trips\')">All trips →</a>', d.upcoming || [], ic('plane', 18) + '<b>No upcoming departures</b><p>Trips with a start date appear here.</p>', 'up', 'trips', function (t) {
        var n = daysUntil(t.startDate);
        return '<div class="lv-li c" tabindex="0" onclick="S.cur=\'d' + t.id + '\';go(\'trip\')" onkeydown="if(event.key===\'Enter\')this.click()"><div class="lv-li-m"><b>' + e(t.name) + '</b><span>' + (e(t.client) || 'No client') + ' · ' + frange(t.startDate, t.endDate) + '</span></div><div class="lv-li-s">' + statusPill(t.status) + '<small>' + (t.status === 'Traveling' ? 'traveling now' : whenText(n)) + '</small></div></div>'; });
      var pd = d.paymentsDue || [];
      var pay = listCard('Payments due', pd.length ? pd.length + '' : '', '', pd, ic('dollar', 18) + '<b>No payments due</b><p>Final payment dates from imported Viking statements show here.</p>', 'pd', 'payments', function (x) {
        var n = daysUntil(x.dueDate), cls = x.overdue ? 'lv-down' : n <= 14 ? 'lv-warn' : '';
        return '<div class="lv-li c" tabindex="0" onclick="S.cur=\'d' + x.tripId + '\';go(\'trip\')" onkeydown="if(event.key===\'Enter\')this.click()"><div class="lv-li-m"><b>' + e(x.client || x.trip) + '</b><span>' + e(x.trip) + (x.confirmation ? ' · #' + e(x.confirmation) : '') + '</span></div><div class="lv-li-s"><b>' + (x.amount !== null ? money(x.amount) : '—') + '</b><small class="' + cls + '">' + fshort(x.dueDate) + ' · ' + whenText(n) + '</small></div></div>'; });
      var tk = (d.tasks && d.tasks.items) || [];
      var tasks = listCard('Tasks', d.tasks ? d.tasks.open + (d.tasks.overdue ? ' · <span class="lv-down">' + d.tasks.overdue + ' overdue</span>' : '') : '', '<a class="lk" onclick="go(\'tasks\')">All tasks →</a>', tk, ic('check', 18) + '<b>All caught up</b><p>No open tasks.</p>', 'tk', 'tasks', function (t) {
        return '<div class="lv-li"><div class="lv-li-m lv-li-task">' + (can('tasks.manage') ? '<button class="circ" aria-label="Mark complete: ' + e(t.title) + '" onclick="lvTaskDone(' + t.id + ')"></button>' : '') + '<div><b>' + e(t.title) + '</b><span>' + e(t.trip || t.assignee || '—') + '</span></div></div><div class="lv-li-s"><small class="' + (t.overdue ? 'lv-down' : '') + '">' + (t.dueDate ? fshort(t.dueDate) : 'No date') + '</small>' + (t.priority === 'urgent' || t.priority === 'high' ? '<span class="pl Planning">' + e(t.priority) + '</span>' : '') + '</div></div>'; });
      return '<div class="lv-dash2 lv-fill"><div class="lv-d2-top">' + glance + week + '</div><div class="lv-d2-bot">' + up + pay + tasks + '</div></div>';
    });
  }
  var BLUE = '#1E3A5F', GOLD = '#b8892d';
  function renderChart() {
    var box = document.querySelector('[data-lv-chart]'); var d = L._chartData; if (!box || !d) return;
    var cs = getComputedStyle(box), W0 = Math.max(260, box.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight)), H0 = Math.max(130, box.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom) - 2);
    if (L.chart === 'pipe') {
      var st = d.pipeline, mx = Math.max.apply(null, st.map(function (x) { return x.trips; }).concat([1]));
      box.innerHTML = '<div class="lv-pipe">' + st.map(function (x) {
        return '<div class="lv-stage" data-tip="' + e(x.stage) + ': ' + x.trips + ' trip' + (x.trips === 1 ? '' : 's') + '"><b>' + x.trips + '</b><div class="lv-stage-bar"><i style="height:' + Math.max(3, x.trips / mx * 100).toFixed(1) + '%"></i></div><span>' + e(x.stage) + '</span></div>';
      }).join('') + '</div>' + (d.kpis.conversion !== null ? '<p class="mu lv-small" style="margin:6px 0 0">' + d.kpis.tripsWon + ' of ' + d.kpis.tripsCreated + ' trips created this period are booked (' + d.kpis.conversion + '% conversion).</p>' : '');
      return;
    }
    var mode = L.chart, series;
    if (mode === 'comm') series = [{ key: 'commission', name: 'Expected (on bookings made)', color: GOLD }, { key: 'received', name: 'Received', color: BLUE }];
    else if (mode === 'bookings') series = [{ key: 'bookings', name: 'Bookings', color: BLUE, count: true }];
    else series = [{ key: 'sales', name: 'Booked sales', color: BLUE }];
    var data = d.trend, n = data.length;
    var vmax = 0; data.forEach(function (r) { series.forEach(function (s) { vmax = Math.max(vmax, Number(r[s.key]) || 0); }); });
    var empty = vmax === 0;
    // nice axis maximum
    if (empty) vmax = series[0].count ? 4 : 4000;
    var step = Math.pow(10, Math.floor(Math.log10(Math.max(vmax, 1)))); var top = Math.ceil(Math.max(vmax, 1) / step) * step; if (top / step > 5) step *= 2; top = Math.ceil(Math.max(vmax, 1) / step) * step;
    var legendH = series.length > 1 ? 18 : 0, padL = 52, padR = 8, padT = 10 + legendH, padB = 22;
    var cw = W0 - padL - padR, ch = H0 - padT - padB, slot = cw / n, gap = 2;
    var bw = Math.min(28, (slot * 0.62) / series.length);
    var fmt = function (v, s) { return s && s.count ? String(v) : money(v, true); };
    var svg = '<svg width="' + W0 + '" height="' + H0 + '" role="img" aria-label="' + e(series.map(function (s) { return s.name; }).join(' and ')) + ' by month for the last 12 months">';
    if (legendH) svg += series.map(function (s, i) { return '<g transform="translate(' + (padL + i * 190) + ',4)"><rect width="10" height="10" rx="2" fill="' + s.color + '"/><text x="16" y="9" class="lv-ax">' + e(s.name) + '</text></g>'; }).join('');
    for (var g = 0; g <= 4; g++) { var gy = padT + ch - ch * g / 4; svg += '<line x1="' + padL + '" x2="' + (W0 - padR) + '" y1="' + gy + '" y2="' + gy + '" class="lv-grid"/><text x="' + (padL - 6) + '" y="' + (gy + 4) + '" text-anchor="end" class="lv-ax">' + fmt(top * g / 4, series[0]) + '</text>'; }
    data.forEach(function (r, i) {
      var x0 = padL + i * slot + (slot - (bw * series.length + gap * (series.length - 1))) / 2;
      var lab = new Date(r.month + '-01T00:00:00').toLocaleDateString('en-US', { month: 'short' });
      var tip = new Date(r.month + '-01T00:00:00').toLocaleDateString('en-US', { month: 'long', year: 'numeric' }) + ' · ' + series.map(function (s) { return s.name + ': ' + fmt(r[s.key], s); }).join(' · '); // 1.11.48: plain text
      svg += '<g data-tip="' + e(tip) + '"><rect x="' + (padL + i * slot) + '" y="' + padT + '" width="' + slot + '" height="' + ch + '" fill="transparent"/>';
      series.forEach(function (s, j) {
        var v = Number(r[s.key]) || 0, bh = v ? Math.max(2, v / top * ch) : 0, x = x0 + j * (bw + gap), y = padT + ch - bh;
        if (bh) svg += '<path d="M' + x + ',' + (padT + ch) + 'V' + (y + Math.min(4, bh)) + 'Q' + x + ',' + y + ' ' + (x + Math.min(4, bw / 2)) + ',' + y + 'H' + (x + bw - Math.min(4, bw / 2)) + 'Q' + (x + bw) + ',' + y + ' ' + (x + bw) + ',' + (y + Math.min(4, bh)) + 'V' + (padT + ch) + 'Z" fill="' + s.color + '"/>';
      });
      svg += '<text x="' + (padL + i * slot + slot / 2) + '" y="' + (H0 - 6) + '" text-anchor="middle" class="lv-ax">' + lab + '</text></g>';
    });
    svg += '<line x1="' + padL + '" x2="' + (W0 - padR) + '" y1="' + (padT + ch) + '" y2="' + (padT + ch) + '" class="lv-base"/></svg>';
    box.innerHTML = svg + (empty ? '<p class="lv-empty-chart mu">No recorded ' + (mode === 'comm' ? 'commission' : 'bookings') + ' in the last 12 months.</p>' : '');
  }

  /* ============================================================ LIBRARY (shared) */
  function folderTree(items) {
    var byId = {}; items.forEach(function (f) { byId[f.id] = f; });
    function path(id) { var out = [], g = 0; while (id && byId[id] && g++ < 50) { out.unshift(byId[id]); id = byId[id].parentId; } return out; }
    function descendants(id) { var out = [id], again = true; while (again) { again = false; items.forEach(function (f) { if (f.parentId && out.indexOf(f.parentId) >= 0 && out.indexOf(f.id) < 0) { out.push(f.id); again = true; } }); } return out; }
    return { byId: byId, path: path, descendants: descendants, label: function (id) { return path(id).map(function (f) { return f.name; }).join(' › '); } };
  }
  function folderOptions(items, tree, current, exclude) {
    exclude = exclude || [];
    var opts = [['', 'Top level (no folder)']].concat(items.filter(function (f) { return exclude.indexOf(f.id) < 0; })
      .map(function (f) { return [String(f.id), tree.label(f.id)]; }).sort(function (a, b) { return a[1].localeCompare(b[1]); }));
    return '<select id="lvf" aria-label="Folder">' + opts.map(function (o) { return '<option value="' + o[0] + '"' + (String(current == null ? '' : current) === o[0] ? ' selected' : '') + '>' + e(o[1]) + '</option>'; }).join('') + '</select>';
  }
  function crumbs(rootLabel, tree, cur, fn) {
    return '<nav class="lv-crumbs" aria-label="Folder path"><a class="lk" onclick="' + fn + '(null)">' + e(rootLabel) + '</a>' +
      tree.path(cur).map(function (f) { return ' <span class="mu">›</span> <a class="lk" onclick="' + fn + '(' + f.id + ')">' + e(f.name) + '</a>'; }).join('') + '</nav>';
  }
  function menu(key, items) {
    var open = S.menu === key;
    return '<div class="rel" onclick="event.stopPropagation()"><button class="ib lv-dots" aria-label="More actions" aria-expanded="' + open + '" onclick="mn(\'' + key + '\')">' + ic('dots', 16) + '</button>' +
      (open ? '<div class="dd lv-dd">' + items.map(function (i) { return '<a onclick="S.menu=null;' + i[1] + '"' + (i[2] ? ' class="lv-danger"' : '') + '>' + i[0] + '</a>'; }).join('') + '</div>' : '') + '</div>';
  }
  function libFolderCrud(section, key) {
    return {
      create: function (parent) {
        dlg('New folder', '<label for="lvn">Folder name</label><input id="lvn" maxlength="120" autofocus>', 'Create', function () {
          var name = val('lvn'); if (!name) return err('Enter a folder name.');
          return api('POST', '/library/folders', { name: name, parentId: parent, section: section }).then(function () { cl(); toast('Folder created'); drop(key); draw(); }).catch(function (x) { err(errText(x)); });
        });
      },
      rename: function (f) {
        dlg('Rename folder', '<label for="lvn">Folder name</label><input id="lvn" maxlength="120" value="' + e(f.name) + '">', 'Save', function () {
          var name = val('lvn'); if (!name) return err('Enter a folder name.');
          return api('PUT', '/library/folders/' + f.id, { name: name }).then(function () { cl(); toast('Folder renamed'); drop(key); draw(); }).catch(function (x) { err(errText(x)); });
        });
      },
      remove: function (f) {
        dlg('Delete folder', '<p>Delete the empty folder <b>' + e(f.name) + '</b>? Folders that still contain items cannot be deleted.</p>', 'Delete', function () {
          return api('DELETE', '/library/folders/' + f.id).then(function () { cl(); toast('Folder deleted'); drop(key); draw(); }).catch(function (x) { err(errText(x)); });
        });
      }
    };
  }
  function moveDialog(title, folders, tree, current, exclude, onMove) {
    dlg(title, '<label for="lvf">Move to</label>' + folderOptions(folders, tree, current, exclude), 'Move', function () {
      var v = val('lvf'); return onMove(v === '' ? null : Number(v));
    });
  }

  /* ============================================================ ITINERARIES */
  W.lvItCd = function (id) { L.itFolder = id; L.pg.it = 1; L.sel = {}; S.menu = null; draw(); };
  W.lvItQ = function (v) { clearTimeout(W.__lvq); W.__lvq = setTimeout(function () { L.itQ = v; L.pg.it = 1; draw(); var i = document.getElementById('lvq'); if (i) { i.focus(); i.setSelectionRange(v.length, v.length); } }, 200); };
  /* Templates load one page at a time as light summaries (the full body is fetched only when an item is opened or edited). */
  function libPath(kind, extra, folder, q, page, size) {
    var shared = L.libTab === 'shared';
    return '/library/templates?kind=' + kind + (extra || '') + '&summary=1&perPage=' + size + '&page=' + page + '&scope=' + (shared ? 'shared' : 'mine') + (q ? '&q=' + encodeURIComponent(q) : shared ? '' : '&folderId=' + (folder == null ? 'none' : folder));
  }
  function itData(size) {
    var f = load('itf', '/library/folders?section=itinerary'), q = (L.itQ || '').trim();
    var t = load('itt', libPath('itinerary', '', L.itFolder, q, L.pg.it || 1, size));
    return { f: f, t: t, ready: f.data && t.data, error: f.error || t.error };
  }
  function full(id) { return api('GET', '/library/templates/' + id).then(function (r) { return r.template; }); }
  function findIt(id) { var s = store.itt; return s && s.data ? s.data.items.find(function (x) { return x.id === id; }) : null; }
  function findFolder(key, id) { var s = store[key]; return s && s.data ? s.data.items.find(function (x) { return x.id === id; }) : null; }

  W.lvItNew = function () { itEditor(null); };
  W.lvItEdit = function (id) { full(id).then(itEditor).catch(function (x) { toast(errText(x)); }); };
  function itEditor(t) {
    var folders = store.itf.data.items, tree = folderTree(folders), b = (t && t.body) || {};
    var locs = (b.locations || []).join('\n'), days = (b.days || []).map(function (d) { return typeof d === 'string' ? d : (d.title || d.t || ''); }).join('\n');
    dlgW(t ? 'Edit itinerary template' : 'New itinerary template',
      '<label for="lvt">Name</label><input id="lvt" maxlength="190" value="' + e(t ? t.title : '') + '" placeholder="e.g. Lisbon & Douro Valley, 9 days">' +
      '<label for="lvf">Folder</label>' + folderOptions(folders, tree, t ? t.folderId : L.itFolder) +
      '<label for="lvs">Summary</label><input id="lvs" maxlength="500" value="' + e(t ? (t.summary || '') : '') + '" placeholder="Short description shown in the library">' +
      '<div class="lv-2col"><div><label for="lvl">Locations / ports (one per line, in order)</label><textarea id="lvl" rows="7" placeholder="Lisbon, Portugal&#10;Porto, Portugal">' + e(locs) + '</textarea></div>' +
      '<div><label for="lvd">Day plan (one line per day)</label><textarea id="lvd" rows="7" placeholder="Arrive in Lisbon&#10;Sintra full-day tour">' + e(days) + '</textarea></div></div>',
      t ? 'Save changes' : 'Create template', function () {
        var title = val('lvt'); if (!title) return err('Enter a name.');
        var lines = function (id) { return val(id).split('\n').map(function (x) { return x.trim(); }).filter(Boolean).slice(0, 200); };
        var body = Object.assign({}, b, { locations: lines('lvl') });
        // keep imported day details unless the day list itself was edited
        if (lines('lvd').join('\n') !== days.split('\n').map(function (x) { return x.trim(); }).filter(Boolean).join('\n')) body.days = lines('lvd').map(function (x, i) { var old = (b.days || [])[i]; return old && typeof old === 'object' ? Object.assign({}, old, { title: x }) : { title: x }; });
        if (!t) body.source = 'LTI';
        var fv = val('lvf'), payload = { kind: 'itinerary', title: title, summary: val('lvs') || null, folderId: fv === '' ? null : Number(fv), body: body };
        if (t) payload.version = t.version;
        return (t ? api('PUT', '/library/templates/' + t.id, payload) : api('POST', '/library/templates', payload))
          .then(function (r) { cl(); toast(t ? 'Template saved' : 'Template created'); drop('itt', 'itf'); if (!t && r && r.template) lvItOpen(r.template.id); else draw(); }).catch(function (x) { err(errText(x)); });
      }, 760);
  }
  W.lvItDup = function (id) { api('POST', '/library/templates/' + id + '/duplicate').then(function () { toast('Duplicated'); drop('itt'); draw(); }).catch(function (x) { toast(errText(x)); }); };
  W.lvItArchive = function (ids) {
    ids = [].concat(ids);
    dlg('Archive ' + (ids.length > 1 ? ids.length + ' templates' : 'template'), '<p>Archived templates are hidden from the library and can be restored by an administrator.</p>', 'Archive', function () {
      return Promise.all(ids.map(function (id) { return api('POST', '/library/templates/' + id + '/archive'); })).then(function () { cl(); L.sel = {}; toast('Archived'); drop('itt', 'itf'); draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvItMove = function (ids) {
    ids = [].concat(ids); var folders = store.itf.data.items, tree = folderTree(folders), first = findIt(ids[0]);
    moveDialog('Move ' + (ids.length > 1 ? ids.length + ' templates' : 'template'), folders, tree, first ? first.folderId : null, [], function (to) {
      return Promise.all(ids.map(function (id) { var t = findIt(id); return api('PUT', '/library/templates/' + id, { folderId: to, version: t ? t.version : undefined }); }))
        .then(function () { cl(); L.sel = {}; toast('Moved'); drop('itt', 'itf'); draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvItFolder = function (op, id) {
    var crud = libFolderCrud('itinerary', 'itf'), f = findFolder('itf', id);
    if (op === 'new') return crud.create(L.itFolder);
    if (!f) return;
    if (op === 'rename') return crud.rename(f);
    if (op === 'delete') return crud.remove(f);
    if (op === 'move') { var folders = store.itf.data.items, tree = folderTree(folders);
      moveDialog('Move folder', folders, tree, f.parentId, tree.descendants(f.id), function (to) {
        return api('PUT', '/library/folders/' + f.id, { parentId: to }).then(function () { cl(); toast('Folder moved'); drop('itf'); draw(); }).catch(function (x) { err(errText(x)); });
      }); }
  };
  W.lvSel = function (id, on) { if (on) L.sel[id] = 1; else delete L.sel[id]; draw(); };
  W.lvSelAll = function (ids, on) { ids.forEach(function (id) { if (on) L.sel[id] = 1; else delete L.sel[id]; }); draw(); };
  W.lvItOpen = function (id) { W.lvItEdit(id); };

  function itineraries() {
    var size = 30, D = itData(size), manage = can('library.manage');   // 1.11.0: 30 itineraries a page
    var right = '<div class="si2 lv-search"><span>' + ic('search') + '</span><input id="lvq" aria-label="Search itinerary templates" placeholder="Search" value="' + e(L.itQ || '') + '" oninput="lvItQ(this.value)"></div>' +
      (manage ? '<button class="btn o ic1" aria-label="New folder" title="New folder" onclick="lvItFolder(\'new\')">' + ic('folder', 16) + '</button><button class="btn" onclick="lvItNew()">' + ic('plus', 14) + ' New</button>' : '');
    if (!D.ready) return hd('Itinerary templates', right) + (D.error ? view({ error: D.error }, null) : view({}, null));
    var folders = D.f.data.items, tree = folderTree(folders), cur = L.itFolder;
    if (cur && !tree.byId[cur]) { L.itFolder = null; drop('itt'); return itineraries(); }
    var q = (L.itQ || '').trim();
    var subs = q || L.libTab === 'shared' ? [] : folders.filter(function (f) { return (f.parentId || null) === cur; }).sort(function (a, b) { return a.name.localeCompare(b.name); });
    var tpls = D.t.data.items, total = D.t.data.total != null ? D.t.data.total : tpls.length;
    var p = pager('it', total, size), slice = (p.page === 1 ? subs.map(function (f) { return { f: f }; }) : []).concat(tpls.map(function (t) { return { t: t }; }));
    var rows = slice.length ? slice : [];
    var pageIds = slice.filter(function (r) { return r.t; }).map(function (r) { return r.t.id; });
    var selIds = Object.keys(L.sel).map(Number).filter(function (id) { return findIt(id); });
    var allOn = pageIds.length && pageIds.every(function (id) { return L.sel[id]; });
    var body = rows.length ? '<div class="cd lv-card lv-fill"><div class="tw"><table class="t2 lv-lib" data-nopaging="1"><thead><tr>' +
      (manage ? '<th class="ck1"><input type="checkbox" aria-label="Select all on this page" ' + (allOn ? 'checked' : '') + ' onchange="lvSelAll([' + pageIds.join(',') + '],this.checked)"></th>' : '') +
      '<th>Name</th><th>Details</th>' + (q ? '<th>Folder</th>' : '') + '<th>Last updated</th><th><span class="lv-vh">Actions</span></th></tr></thead><tbody>' +
      slice.map(function (r) {
        if (r.f) { var f = r.f;
          return '<tr class="c" tabindex="0" onclick="lvItCd(' + f.id + ')" onkeydown="if(event.key===\'Enter\')lvItCd(' + f.id + ')">' + (manage ? '<td class="ck1"></td>' : '') +
            '<td><span class="lv-name">' + ic('folder', 17) + '<b>' + e(f.name) + '</b></span></td><td class="mu">' + f.templateCount + ' template' + (f.templateCount === 1 ? '' : 's') + '</td>' + (q ? '<td></td>' : '') + '<td class="mu">—</td><td>' +
            (manage ? menu('itf' + f.id, [['Open', 'lvItCd(' + f.id + ')'], ['Rename', "lvItFolder('rename'," + f.id + ')'], ['Move', "lvItFolder('move'," + f.id + ')'], ['Delete', "lvItFolder('delete'," + f.id + ')', 1]]) : '') + '</td></tr>'; }
        var t = r.t, b = t.body || {}, l0 = b.locations || [], l = l0.filter(function (x) { return x && x !== 'null'; }), lc = Math.max(0, (b.locationCount != null ? b.locationCount : l0.length) - (l0.length - l.length));
        return '<tr class="c" tabindex="0" onclick="lvItOpen(' + t.id + ')" onkeydown="if(event.key===\'Enter\')lvItOpen(' + t.id + ')">' +
          (manage ? '<td class="ck1" onclick="event.stopPropagation()"><input type="checkbox" aria-label="Select ' + e(t.title) + '" ' + (L.sel[t.id] ? 'checked' : '') + ' onchange="lvSel(' + t.id + ',this.checked)"></td>' : '') +
          '<td><span class="lv-name">' + ic('map', 15) + '<b class="lv-ell2">' + e(t.title) + '</b></span></td>' +
          '<td class="lv-ell" title="' + e(l[0] ? l[0] + (b.lastLocation && lc > 1 ? ' → … → ' + b.lastLocation : '') : '') + '">' + (l.length ? e(l[0]) + (lc > 1 ? ' <span class="tg">+' + (lc - 1) + '</span>' : '') : '<span class="mu">—</span>') + '</td>' +
          (q ? '<td class="mu lv-ell">' + e(t.folderId ? tree.label(t.folderId) : 'Top level') + '</td>' : '') +
          '<td>' + e((t.body && t.body.ternUpdated) || fdate(t.updatedAt)) + '</td><td>' +
          menu('itt' + t.id, [['Open', 'lvItOpen(' + t.id + ')']].concat(manage ? [['Edit details', 'lvItEdit(' + t.id + ')'], ['Move to folder', 'lvItMove(' + t.id + ')'], ['Duplicate', 'lvItDup(' + t.id + ')']] : [])
            .concat(typeof W.lbShare === 'function' ? [['Share', "lbShare('templates'," + t.id + ')']] : []).concat(manage ? [['Archive', 'lvItArchive(' + t.id + ')', 1]] : [])) + '</td></tr>';
      }).join('') + '</tbody></table></div></div>'
      : '<div class="cd lv-fill">' + emp('folder', q ? 'No templates match “' + e(q) + '”' : 'This folder is empty', q ? 'Try another name or location.' : (manage ? 'Create an itinerary template or a subfolder here.' : ''), manage && !q ? '<div class="row" style="justify-content:center;margin-top:10px"><button class="btn" onclick="lvItNew()">New itinerary</button><button class="btn o" onclick="lvItFolder(\'new\')">New folder</button></div>' : '') + '</div>';
    var bulk = selIds.length ? '<div class="lv-bulk" role="region" aria-label="Selection"><b>' + selIds.length + ' selected</b><button class="btn o s" onclick="lvItMove([' + selIds.join(',') + '])">Move</button><button class="btn o s" onclick="lvItArchive([' + selIds.join(',') + '])">Archive</button><button class="ib" aria-label="Clear selection" onclick="L_clear()">' + ic('x', 14) + '</button></div>' : '';
    return hd('Itinerary templates', right) + libTabs() + '<div class="lv-page lv-fill">' + '<div class="row sp lv-sub">' + (L.libTab === 'shared' ? '<span class="mu lv-small">Templates other people shared with you</span>' : crumbs('My templates', tree, q ? null : cur, 'lvItCd')) + bulk + '</div>' + body + p.html('templates') + '</div>';
  }
  W.L_clear = function () { L.sel = {}; draw(); };

  /* ============================================================ PHOTOS */
  var IMG_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], MAX_MB = 10;
  W.lvPhCd = function (id) { L.phFolder = id; L.pg.ph = 1; S.menu = null; draw(); };
  W.lvPhView = function (v) { L.phView = v; L.pg.ph = 1; draw(); };
  W.lvPhQ = function (v) { clearTimeout(W.__lvq); W.__lvq = setTimeout(function () { L.phQ = v; L.pg.ph = 1; draw(); var i = document.getElementById('lvq'); if (i) { i.focus(); i.setSelectionRange(v.length, v.length); } }, 200); };
  function phData(size) {
    var f = load('phf', '/library/folders?section=photos'), q = (L.phQ || '').trim();
    var t = load('pht', libPath('document', '&tag=photo', L.phFolder, q, L.pg.ph || 1, size));
    return { f: f, t: t, ready: f.data && t.data, error: f.error || t.error };
  }
  function photos() { return store.pht && store.pht.data ? store.pht.data.items.filter(function (x) { return x.body && x.body.type === 'photo'; }) : []; }
  function findPh(id) { return photos().find(function (x) { return x.id === id; }); }
  var imgSrc = function (p, w) { return './api/library/photos/' + Number(p.body.documentId) + '/image' + (w ? '?w=' + w : ''); };

  /* 1.7.0: put a new image file behind a photo whose file is missing (same title, folder and location). */
  W.lvPhReplace = function (id) { var inp = document.createElement('input'); inp.type = 'file'; inp.accept = IMG_TYPES.join(',');
    inp.onchange = function () { var f = inp.files && inp.files[0]; if (!f) return; if (IMG_TYPES.indexOf(f.type) < 0 || f.size > MAX_MB * 1048576) { toast('Only JPG, PNG, GIF or WebP up to ' + MAX_MB + ' MB'); return; }
      toast('Uploading…'); var fd = new FormData(); fd.append('file', f); fd.append('category', 'library'); fd.append('title', f.name);
      api('POST', '/documents', fd, true).then(function (r) { return api('PUT', '/library/photos/' + id + '/document', { documentId: r.document.id }); })
        .then(function () { toast('Photo replaced'); drop('pht', 'phmiss'); draw(); }).catch(function (x) { toast(errText(x)); }); };
    inp.click(); };
  W.lvPhMissingCsv = function () { var d = store.phmiss && store.phmiss.data; if (!d) return; var q = function (v) { return '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"'; };
    var csv = ['Photo ID,Document ID,Folder,Location,Title,Created'].concat(d.items.map(function (x) { return [x.id, x.documentId, q(x.folder), q(x.location), q(x.title), q(x.createdAt)].join(','); })).join('\r\n');
    var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' })); a.download = 'LTI-missing-photos.csv'; document.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500); };
  W.lvPhUpload = function () {
    dlg('Upload photos', '<label for="lvup">Choose images (JPG, PNG, GIF or WebP, up to ' + MAX_MB + ' MB each)</label><input type="file" id="lvup" accept="image/jpeg,image/png,image/gif,image/webp" multiple>' +
      '<p class="mu lv-small">Photos are saved to <b>' + e(L.phFolder ? folderTree(store.phf.data.items).label(L.phFolder) : 'My templates (top level)') + '</b> and shared with everyone who uses the library.</p><div id="lvprog" class="mu lv-small"></div>', 'Upload', function () {
      var files = Array.prototype.slice.call((document.getElementById('lvup') || {}).files || []);
      if (!files.length) return err('Choose at least one image.');
      var bad = files.filter(function (f) { return IMG_TYPES.indexOf(f.type) < 0 || f.size > MAX_MB * 1048576; });
      if (bad.length) return err(bad[0].name + ': only JPG, PNG, GIF or WebP images up to ' + MAX_MB + ' MB.');
      var done = 0, failed = [], prog = document.getElementById('lvprog'), folder = L.phFolder;
      var okBtn = document.querySelector('#ov .btn.g1'); if (okBtn) okBtn.disabled = true;
      var next = function (i) {
        if (i >= files.length) {
          drop('pht', 'phf');
          if (failed.length) { if (okBtn) okBtn.disabled = false; err(failed.length + ' of ' + files.length + ' failed: ' + failed[0]); draw(); return; }
          cl(); toast(done + ' photo' + (done === 1 ? '' : 's') + ' uploaded'); draw(); return;
        }
        var f = files[i]; if (prog) prog.textContent = 'Uploading ' + (i + 1) + ' of ' + files.length + ': ' + f.name;
        var fd = new FormData(); fd.append('file', f); fd.append('category', 'library'); fd.append('title', f.name);
        api('POST', '/documents', fd, true).then(function (r) {
          var doc = r.document;
          return api('POST', '/library/templates', { kind: 'document', title: f.name.slice(0, 190), folderId: folder, tags: ['photo'], body: { type: 'photo', documentId: doc.id, mime: doc.mimeType, size: doc.size, location: '', supplier: '' } });
        }).then(function () { done++; }).catch(function (x) { failed.push(f.name + ' (' + errText(x) + ')'); }).then(function () { next(i + 1); });
      };
      next(0);
    });
  };
  W.lvPhOpen = function (id) { full(id).then(phDetail).catch(function (x) { toast(errText(x)); }); };
  function phDetail(p) {
    var manage = can('library.manage'), b = p.body || {};
    dlgW(e(p.title), '<div class="lv-ph-detail"><div class="lv-ph-big"><img src="' + imgSrc(p, 1600) + '" alt="' + e(p.title) + '"></div><div class="fm">' +
      '<label for="lvt">Name</label><input id="lvt" maxlength="190" value="' + e(p.title) + '"' + (manage ? '' : ' disabled') + '>' +
      '<label for="lvloc">Location</label><input id="lvloc" maxlength="190" value="' + e(b.location || '') + '"' + (manage ? '' : ' disabled') + '>' +
      '<label for="lvsup">Supplier</label><input id="lvsup" maxlength="190" value="' + e(b.supplier || '') + '"' + (manage ? '' : ' disabled') + '>' +
      '<p class="mu lv-small">' + (b.size ? Math.round(b.size / 1024) + ' KB · ' : '') + 'Updated ' + fdate(p.updatedAt) + (p.updatedBy ? ' by ' + e(p.updatedBy) : '') + '</p>' +
      '<div class="row"><a class="btn o s" href="./api/documents/' + Number(b.documentId) + '/download">Download</a>' + (manage ? '<button class="btn o s" onclick="lvPhMove([' + p.id + '])">Move</button><button class="btn o s lv-danger" onclick="lvPhArchive([' + p.id + '])">Archive</button>' : '') + '</div></div></div>',
      manage ? 'Save' : null, function () {
        var title = val('lvt'); if (!title) return err('Enter a name.');
        return api('PUT', '/library/templates/' + p.id, { title: title, version: p.version, body: Object.assign({}, b, { location: val('lvloc'), supplier: val('lvsup') }) })
          .then(function () { cl(); toast('Photo saved'); drop('pht'); draw(); }).catch(function (x) { err(errText(x)); });
      }, 880);
  }
  W.lvPhMove = function (ids) {
    var folders = store.phf.data.items, tree = folderTree(folders), first = findPh(ids[0]);
    moveDialog('Move ' + (ids.length > 1 ? ids.length + ' photos' : 'photo'), folders, tree, first ? first.folderId : null, [], function (to) {
      return Promise.all(ids.map(function (id) { var p = findPh(id); return api('PUT', '/library/templates/' + id, { folderId: to, version: p ? p.version : undefined }); }))
        .then(function () { cl(); toast('Moved'); drop('pht', 'phf'); draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvPhArchive = function (ids) {
    dlg('Archive ' + (ids.length > 1 ? ids.length + ' photos' : 'photo'), '<p>The photo is removed from the library. The file is kept on the server for recovery.</p>', 'Archive', function () {
      return Promise.all(ids.map(function (id) { return api('POST', '/library/templates/' + id + '/archive'); })).then(function () { cl(); toast('Archived'); drop('pht', 'phf'); draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvPhFolder = function (op, id) {
    var crud = libFolderCrud('photos', 'phf'), f = findFolder('phf', id);
    if (op === 'new') return crud.create(L.phFolder);
    if (!f) return;
    if (op === 'rename') return crud.rename(f);
    if (op === 'delete') return crud.remove(f);
    if (op === 'move') { var folders = store.phf.data.items, tree = folderTree(folders);
      moveDialog('Move folder', folders, tree, f.parentId, tree.descendants(f.id), function (to) {
        return api('PUT', '/library/folders/' + f.id, { parentId: to }).then(function () { cl(); toast('Folder moved'); drop('phf'); draw(); }).catch(function (x) { err(errText(x)); });
      }); }
  };

  function photosPage() {
    var m = document.getElementById('m'), gal = L.phView === 'gal', cols = Math.max(2, Math.floor(((m ? m.clientWidth : 1200) - 44) / 232));
    var D0 = store.phf && store.phf.data ? store.phf.data.items : [], subsN = (L.phQ || '').trim() ? 0 : D0.filter(function (f) { return (f.parentId || null) === L.phFolder; }).length;
    var size = gal ? Math.max(cols, Math.floor(50 / cols) * cols) : 50;   // 1.11.0: about 50 photos a page
    var D = phData(size), manage = can('library.manage') && can('documents.manage');
    var right = '<div class="seg" role="group" aria-label="View"><button class="' + (gal ? 'on' : '') + '" aria-label="Gallery view" title="Gallery view" onclick="lvPhView(\'gal\')">' + ic('grid', 15) + '</button><button class="' + (!gal ? 'on' : '') + '" aria-label="Table view" title="Table view" onclick="lvPhView(\'tbl\')">' + ic('list', 15) + '</button></div>' +
      '<div class="si2 lv-search"><span>' + ic('search') + '</span><input id="lvq" aria-label="Search photos" placeholder="Search" value="' + e(L.phQ || '') + '" oninput="lvPhQ(this.value)"></div>' +
      (manage ? '<button class="btn o ic1" aria-label="New folder" title="New folder" onclick="lvPhFolder(\'new\')">' + ic('folder', 16) + '</button><button class="btn" onclick="lvPhUpload()">' + ic('plus', 14) + ' Upload photos</button>' : '');
    if (!D.ready) return hd('Photos', right) + (D.error ? view({ error: D.error }, null) : view({}, null));
    var folders = D.f.data.items, tree = folderTree(folders), cur = L.phFolder;
    if (cur && !tree.byId[cur]) { L.phFolder = null; drop('pht'); return photosPage(); }
    var q = (L.phQ || '').trim(), pics = photos(), total = D.t.data.total != null ? D.t.data.total : pics.length;
    var subs = q || L.libTab === 'shared' ? [] : folders.filter(function (f) { return (f.parentId || null) === cur; }).sort(function (a, b) { return a.name.localeCompare(b.name); });
    var count = function (fid) { var f = tree.byId[fid]; return f ? f.templateCount : 0; };
    var p = pager('ph', total, size), fmenu = function (f) { return manage ? menu('phf' + f.id, [['Open', 'lvPhCd(' + f.id + ')'], ['Rename', "lvPhFolder('rename'," + f.id + ')'], ['Move', "lvPhFolder('move'," + f.id + ')'], ['Delete', "lvPhFolder('delete'," + f.id + ')', 1]]) : ''; };
    var pmenu = function (x) { return manage ? menu('ph' + x.id, (x.fileMissing ? [['Upload again', 'lvPhReplace(' + x.id + ')']] : []).concat([['Open', 'lvPhOpen(' + x.id + ')'], ['Move', 'lvPhMove([' + x.id + '])'], ['Archive', 'lvPhArchive([' + x.id + '])', 1]])) : ''; };
    var ms = manage ? load('phmiss', '/library/photos/missing', 600000) : null, miss = ms && ms.data && ms.data.missing ? ms.data.missing : 0;
    var missBar = miss ? '<div class="lv-missbar" role="status">' + ic('warn', 14) + '<span><b>' + miss + (miss === 1 ? ' photo has' : ' photos have') + ' no file on the server</b> (most from the Nov 11 copy). They show a placeholder. Use ⋯ › Upload again, or copy them again from Tern with the list.</span><button class="btn o s" onclick="lvPhMissingCsv()">Download list</button></div>' : '';
    var body;
    if (!subs.length && !pics.length) body = '<div class="cd lv-fill">' + emp('image', q ? 'No photos match “' + e(q) + '”' : 'No photos here yet', manage && !q ? 'Upload images or create a folder to organise them.' : '', manage && !q ? '<div class="row" style="justify-content:center;margin-top:10px"><button class="btn" onclick="lvPhUpload()">Upload photos</button><button class="btn o" onclick="lvPhFolder(\'new\')">New folder</button></div>' : '') + '</div>';
    else if (gal) body = (subs.length ? '<div class="lv-fstrip">' + subs.map(function (f) {
        return '<div class="lv-ftile" tabindex="0" onclick="lvPhCd(' + f.id + ')" onkeydown="if(event.key===\'Enter\')lvPhCd(' + f.id + ')">' + ic('folder', 18) + '<b>' + e(f.name) + '</b><span class="mu">' + count(f.id) + '</span>' + fmenu(f) + '</div>';
      }).join('') + '</div>' : '') +
      (pics.length ? '<div class="lv-gal" style="grid-template-columns:repeat(' + cols + ',minmax(0,1fr))">' + pics.map(function (x) {
        return '<figure class="lv-ph' + (x.fileMissing ? ' lv-missing' : '') + '" tabindex="0" onclick="lvPhOpen(' + x.id + ')" onkeydown="if(event.key===\'Enter\')lvPhOpen(' + x.id + ')"><div class="lv-ph-img"><img loading="lazy" decoding="async" src="' + imgSrc(x, 400) + '" alt="' + e(x.title) + '">' + (x.fileMissing ? '<span class="lv-missbadge">File missing</span>' : '') + '</div><figcaption><span class="lv-ell">' + e(x.title) + '</span>' + pmenu(x) + '</figcaption></figure>';
      }).join('') + '</div>' : '');
    else body = '<div class="cd lv-card lv-fill"><div class="tw"><table class="t2 lv-lib" data-nopaging="1"><thead><tr><th>Name</th><th>Location</th><th>Supplier</th>' + (q ? '<th>Folder</th>' : '') + '<th>Last updated</th><th><span class="lv-vh">Actions</span></th></tr></thead><tbody>' +
      (p.page === 1 ? subs : []).map(function (f) { return '<tr class="c" tabindex="0" onclick="lvPhCd(' + f.id + ')" onkeydown="if(event.key===\'Enter\')lvPhCd(' + f.id + ')"><td><span class="lv-name">' + ic('folder', 17) + '<b>' + e(f.name) + '</b></span></td><td class="mu">—</td><td class="mu">—</td>' + (q ? '<td></td>' : '') + '<td class="mu">' + count(f.id) + ' items</td><td>' + fmenu(f) + '</td></tr>'; }).join('') +
      pics.map(function (x) {
        return '<tr class="c" tabindex="0" onclick="lvPhOpen(' + x.id + ')" onkeydown="if(event.key===\'Enter\')lvPhOpen(' + x.id + ')"><td><span class="lv-name"><img class="lv-thumb" loading="lazy" src="' + imgSrc(x, 400) + '" alt=""><b class="lv-ell2">' + e(x.title) + '</b></span></td><td>' + (e(x.body.location) || '<span class="mu">—</span>') + '</td><td>' + (e(x.body.supplier) || '<span class="mu">—</span>') + '</td>' +
          (q ? '<td class="mu">' + e(x.folderId ? tree.label(x.folderId) : 'Top level') + '</td>' : '') + '<td>' + fdate(x.updatedAt) + '</td><td>' + pmenu(x) + '</td></tr>';
      }).join('') + '</tbody></table></div></div>';
    return hd('Photos', right) + libTabs() + missBar + '<div class="lv-page lv-fill"><div class="row sp lv-sub">' + (L.libTab === 'shared' ? '<span class="mu lv-small">Photos other people shared with you</span>' : crumbs('My photos', tree, q ? null : cur, 'lvPhCd')) + '</div>' + body + p.html('photos') + '</div>';
  }

  /* ============================================================ LIBRARY TABS (1.4.0) */
  /* My templates = items I own or the agency shares; Shared with me = items another person owns and shared with me. */
  L.libTab = L.libTab || 'mine';
  W.lvLibTab = function (t) { L.libTab = t; L.pg.it = 1; L.pg.ph = 1; L.sel = {}; draw(); };
  function libTabs() {
    return '<nav class="lv-tabs" aria-label="Template sources">' + [['mine', 'My templates'], ['shared', 'Shared with me']].map(function (t) {
      return '<button class="' + (L.libTab === t[0] ? 'on' : '') + '" aria-pressed="' + (L.libTab === t[0]) + '" onclick="lvLibTab(\'' + t[0] + '\')">' + t[1] + '</button>';
    }).join('') + '</nav>';
  }

  /* ============================================================ ITINERARY BUILDER (1.4.0) */
  /* Days on the left (drag to reorder), the chosen day in the middle (items drag to reorder, or onto another day),
   * library activities and photos on the right (drag into a day; a photo onto an item or the day cover). */
  var TPL = null; // the open template (full body); kept out of S so large bodies are never written to browser storage
  var ITEM_TYPES = [['port', 'Port of call'], ['activity', 'Activity'], ['dining', 'Dining'], ['lodging', 'Lodging'], ['transfer', 'Transfer'], ['flight', 'Flight'], ['cruise', 'Cruise'], ['note', 'Note']];
  var typeLabel = function (t) { var f = ITEM_TYPES.find(function (x) { return x[0] === String(t || '').toLowerCase(); }); return f ? f[1] : (t ? String(t).charAt(0).toUpperCase() + String(t).slice(1) : 'Item'); };
  ALIAS.lvtpl = 'libit';
  function normDays(days) {
    return (Array.isArray(days) ? days : []).map(function (d, i) {
      if (typeof d === 'string') return { day: i + 1, title: d, items: [] };
      var o = Object.assign({}, d); o.items = Array.isArray(d.items) ? d.items.map(function (x) { return Object.assign({}, x); }) : []; return o;
    });
  }
  function dayLabel(d, i) { return d.title || (d.items[0] && (d.items[0].place || d.items[0].title)) || 'Day ' + (i + 1); }
  function photoUrl(id, w) { return './api/library/photos/' + Number(id) + '/image?w=' + (w || 800); }
  W.lvItOpen = function (id) {
    TPL = { id: id, loading: true }; L.tplDay = 0; S.pg = 'lvtpl'; S.menu = null; draw();
    full(id).then(function (t) { TPL = { id: t.id, t: t, body: Object.assign({}, t.body || {}), days: normDays((t.body || {}).days), dirty: false, tab: 'Itinerary' }; draw(); })
      .catch(function (x) { TPL = { id: id, error: errText(x) }; draw(); });
  };
  W.lvTplBack = function () {
    if (TPL && TPL.dirty) { dlg('Leave without saving?', '<p>Your changes to this template have not been saved.</p>', 'Leave', function () { TPL = null; cl(); S.pg = 'libit'; draw(); }); return; }
    if (TPL && TPL.t && TPL.t.folderId) { L.itFolder = TPL.t.folderId; L.pg.it = 1; } TPL = null; S.pg = 'libit'; draw();
  };
  function touch() { TPL.dirty = true; draw(); }
  function markDirty() { TPL.dirty = true; var s = document.getElementById('lvsave'); if (s) s.textContent = 'Unsaved changes'; var b = document.getElementById('lvtplsave'); if (b) b.disabled = false; }
  W.lvTplTab = function (t) { TPL.tab = t; draw(); };
  W.lvTplDay = function (i) { L.tplDay = i; S.menu = null; draw(); };
  W.lvTplTitle = function (v) { TPL.t.title = v; markDirty(); };
  W.lvTplDayTitle = function (v) { var d = TPL.days[L.tplDay]; if (d) { d.title = v; markDirty(); } };
  W.lvTplAddDay = function () { TPL.days.push({ day: TPL.days.length + 1, title: '', items: [] }); L.tplDay = TPL.days.length - 1; touch(); };
  W.lvTplDayOp = function (op, i) {
    var D = TPL.days; S.menu = null;
    if (op === 'up' && i > 0) { D.splice(i - 1, 0, D.splice(i, 1)[0]); L.tplDay = i - 1; }
    if (op === 'down' && i < D.length - 1) { D.splice(i + 1, 0, D.splice(i, 1)[0]); L.tplDay = i + 1; }
    if (op === 'dup') { D.splice(i + 1, 0, JSON.parse(JSON.stringify(D[i]))); L.tplDay = i + 1; }
    if (op === 'del') { dlg('Delete day ' + (i + 1) + '?', '<p>The day and its ' + D[i].items.length + ' item(s) are removed from this template when you save.</p>', 'Delete', function () { D.splice(i, 1); L.tplDay = Math.max(0, Math.min(L.tplDay, D.length - 1)); cl(); touch(); }); return; }
    touch();
  };
  W.lvTplItemOp = function (op, j, arg) {
    var items = TPL.days[L.tplDay].items; S.menu = null;
    if (op === 'up' && j > 0) items.splice(j - 1, 0, items.splice(j, 1)[0]);
    if (op === 'down' && j < items.length - 1) items.splice(j + 1, 0, items.splice(j, 1)[0]);
    if (op === 'dup') items.splice(j + 1, 0, Object.assign({}, items[j]));
    if (op === 'del') items.splice(j, 1);
    if (op === 'move') { TPL.days[arg].items.push(items.splice(j, 1)[0]); }
    if (op === 'nophoto') delete items[j].photoDocumentId;
    touch();
  };
  W.lvTplMoveTo = function (j) {
    dlg('Move to another day', '<label for="lvmd">Day</label><select id="lvmd">' + TPL.days.map(function (d, i) { return '<option value="' + i + '"' + (i === L.tplDay ? ' disabled' : '') + '>Day ' + (i + 1) + ' · ' + e(dayLabel(d, i)) + '</option>'; }).join('') + '</select>', 'Move', function () { var to = Number(val('lvmd')); cl(); lvTplItemOp('move', j, to); });
  };
  /* Add or edit one item */
  W.lvTplItem = function (j, type) {
    var items = TPL.days[L.tplDay].items, it = j == null ? { type: type || 'activity', title: '' } : items[j];
    dlgW(j == null ? 'Add ' + typeLabel(it.type).toLowerCase() : 'Edit item',
      '<div class="lv-2col"><div><label for="li1">Type</label><select id="li1">' + ITEM_TYPES.map(function (t) { return '<option value="' + t[0] + '"' + (String(it.type || '').toLowerCase() === t[0] ? ' selected' : '') + '>' + t[1] + '</option>'; }).join('') + '</select></div>' +
      '<div><label for="li4">Time</label><input id="li4" value="' + e(it.time || '') + '" placeholder="e.g. 8:00 AM"></div></div>' +
      '<label for="li2">Title</label><input id="li2" maxlength="190" value="' + e(it.title || '') + '">' +
      '<label for="li3">Place</label><input id="li3" maxlength="190" value="' + e(it.place || '') + '" placeholder="City, country">' +
      '<label for="li5">Description (shown to clients)</label><textarea id="li5" rows="5">' + e(it.description || '') + '</textarea>' +
      '<div class="lv-2col"><div><label for="li6">Supplier</label><input id="li6" maxlength="190" value="' + e(it.supplier || '') + '"></div><div><label for="li7">Price</label><input id="li7" maxlength="40" value="' + e(it.price || '') + '" placeholder="e.g. $129 pp or Included"></div></div>' +
      '<label for="li8">Internal notes</label><textarea id="li8" rows="2">' + e(it.notes || '') + '</textarea>' +
      '<label>Photo</label><div class="row" style="align-items:center;gap:10px">' + (it.photoDocumentId ? '<img class="lv-thumb lv-thumb-l" src="' + photoUrl(it.photoDocumentId) + '" alt="">' : '<span class="mu lv-small">No photo. Drag one from the Photos panel onto the item, or choose one.</span>') +
      '<button class="btn o s" type="button" onclick="lvPickPhoto(\'item\',' + (j == null ? -1 : j) + ')">Choose photo</button></div>',
      j == null ? 'Add to day' : 'Save item', function () {
        var title = val('li2'); if (!title) return err('Enter a title.'); if (PASTED.doc) { it = Object.assign({}, it, { photoDocumentId: PASTED.doc }); PASTED.doc = null; }
        var o = Object.assign({}, it, { type: val('li1'), time: val('li4'), title: title, place: val('li3'), description: val('li5'), supplier: val('li6'), price: val('li7'), notes: val('li8') });
        if (j == null) items.push(o); else items[j] = o; cl(); touch();
      }, 720);
  };
  /* Photo picker (library photos) for an item or the day cover */
  W.lvPickPhoto = function (target, j) {
    var keepDialog = target === 'item' && j === -1;
    if (keepDialog) { toast('Add the item first, then choose its photo.'); return; }
    api('GET', '/library/templates?kind=document&tag=photo&summary=1&perPage=60').then(function (r) {
      var ph = r.items.filter(function (x) { return x.body && x.body.documentId; });
      dlgW('Choose a photo', ph.length ? '<div class="lv-pick">' + ph.map(function (p) {
        return '<button type="button" class="lv-pick-i" onclick="lvSetPhoto(\'' + target + '\',' + j + ',' + Number(p.body.documentId) + ')"><img loading="lazy" src="' + photoUrl(p.body.documentId) + '" alt=""><span class="lv-ell">' + e(p.title) + '</span></button>';
      }).join('') + '</div>' : emp('image', 'No photos in the library yet', 'Upload photos in Library › Photos first.'), null, null, 820);
    }).catch(function (x) { toast(errText(x)); });
  };
  W.lvSetPhoto = function (target, j, docId) {
    if (target === 'cover') TPL.days[L.tplDay].coverDocumentId = docId; else TPL.days[L.tplDay].items[j].photoDocumentId = docId;
    cl(); touch();
  };
  /* Drag and drop */
  var DRAG = null;
  W.lvDragStart = function (ev, kind, a, b) { DRAG = { kind: kind, a: a, b: b }; try { ev.dataTransfer.effectAllowed = 'move'; ev.dataTransfer.setData('text/plain', kind); } catch (x) { } ev.currentTarget.classList.add('lv-dragging'); };
  W.lvDragEnd = function (ev) { ev.currentTarget.classList.remove('lv-dragging'); document.querySelectorAll('.lv-over').forEach(function (n) { n.classList.remove('lv-over'); }); };
  W.lvDragOver = function (ev, accepts) { if (!DRAG || accepts.split(',').indexOf(DRAG.kind) < 0) return; ev.preventDefault(); ev.currentTarget.classList.add('lv-over'); };
  W.lvDragLeave = function (ev) { ev.currentTarget.classList.remove('lv-over'); };
  W.lvDrop = function (ev, target, i) {
    ev.preventDefault(); ev.currentTarget.classList.remove('lv-over'); var d = DRAG; DRAG = null; if (!d || !TPL || !TPL.days) return;
    var D = TPL.days, items = D[L.tplDay] ? D[L.tplDay].items : null;
    if (target === 'day' && d.kind === 'day') { if (d.a === i) return; var moved = D.splice(d.a, 1)[0]; D.splice(i, 0, moved); L.tplDay = i; return touch(); }
    if (target === 'day' && d.kind === 'item') { if (i === L.tplDay) return; D[i].items.push(items.splice(d.a, 1)[0]); toast('Moved to day ' + (i + 1)); return touch(); }
    if (target === 'item' && d.kind === 'item') { if (d.a === i) return; var it = items.splice(d.a, 1)[0]; items.splice(i, 0, it); return touch(); }
    if (target === 'item' && d.kind === 'photo') { items[i].photoDocumentId = d.a; return touch(); }
    if (target === 'cover' && d.kind === 'photo') { D[L.tplDay].coverDocumentId = d.a; return touch(); }
    if ((target === 'dayend' || target === 'item') && d.kind === 'lib') { addFromLibrary(d.a, target === 'item' ? i : items.length); return; }
    if (target === 'day' && d.kind === 'lib') { L.tplDay = i; addFromLibrary(d.a, D[i].items.length); return; }
    if (target === 'dayend' && d.kind === 'item') { items.push(items.splice(d.a, 1)[0]); return touch(); }
  };
  function addFromLibrary(id, at) {
    var day = L.tplDay;
    full(id).then(function (t) {
      var b = t.body || {}, it = { type: String(b.type || 'activity').toLowerCase(), title: b.title || t.title, time: b.time || '', place: b.location || b.loc || '', description: b.description || b.desc || '', supplier: b.supplier || '', price: b.price != null && b.price !== '' ? String(b.price) : '', notes: b.inote || '', libraryTemplateId: t.id };
      TPL.days[day].items.splice(at, 0, it); toast('Added “' + it.title + '” to day ' + (day + 1)); touch();
    }).catch(function (x) { toast(errText(x)); });
  }
  W.lvTplSave = function () {
    if (!TPL || !TPL.t || TPL.saving) return; TPL.saving = true; draw();
    var places = []; TPL.days.forEach(function (d) { d.items.forEach(function (x) { if (x.type === 'port' && x.place && places.indexOf(x.place) < 0) places.push(x.place); }); if (!d.items.some(function (x) { return x.type === 'port'; })) { var p = d.items[0] && d.items[0].place; if (p && places.indexOf(p) < 0) places.push(p); } });
    var days = TPL.days.map(function (d, i) { return Object.assign({}, d, { day: i + 1 }); });
    var body = Object.assign({}, TPL.body, { days: days, locations: places.length ? places : (TPL.body.locations || []) });
    api('PUT', '/library/templates/' + TPL.id, { title: TPL.t.title, summary: TPL.t.summary, version: TPL.t.version, body: body }).then(function (r) {
      TPL.t = r.template; TPL.body = Object.assign({}, r.template.body || {}); TPL.dirty = false; TPL.saving = false; drop('itt'); toast('Template saved'); draw();
    }).catch(function (x) { TPL.saving = false; draw(); toast(x.status === 409 ? 'Someone else changed this template. Reload it, then make your change again.' : errText(x)); });
  };
  W.lvTplSummary = function (v) { TPL.t.summary = v; markDirty(); };
  W.lvLibPanel = function (k) { L.tplLib = k; draw(); };
  W.lvLibQ = function (v) { clearTimeout(W.__lvq2); W.__lvq2 = setTimeout(function () { L.tplLibQ = v; draw(); var i = document.getElementById('lvlq'); if (i) { i.focus(); i.setSelectionRange(v.length, v.length); } }, 250); };

  /* 1.11.33: 3 photos for each itinerary (rivers, oceans and expeditions): shown on its shared page and in Next Voyage Ideas. */
  function tplPhotos(manage) { var ph = (TPL.body.photos || []).slice(0, 3);
    return '<label>Itinerary photos (3)</label><div class="lv-tplph" style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:4px 0 12px">' + [0, 1, 2].map(function (i) { var id = ph[i];
      return '<div style="position:relative;aspect-ratio:4/3;border:1px dashed #c9d3e0;border-radius:8px;overflow:hidden;display:flex;align-items:center;justify-content:center;background:#f6f8fb"' + (manage ? ' ondragover="event.preventDefault()" ondrop="lvTplPhotoDrop(event,' + i + ')"' : '') + '>' +
        (id ? '<img src="' + photoUrl(id, 600) + '" alt="Itinerary photo ' + (i + 1) + '" style="width:100%;height:100%;object-fit:cover">' : '<span class="mu lv-small" style="text-align:center">' + ic('image', 20) + '<br>Photo ' + (i + 1) + '</span>') +
        (manage ? '<div style="position:absolute;bottom:6px;right:6px;display:flex;gap:4px"><button type="button" class="btn o s" onclick="lvTplPhoto(' + i + ')">' + (id ? 'Change' : 'Choose') + '</button>' + (id ? '<button type="button" class="btn o s" aria-label="Remove photo ' + (i + 1) + '" onclick="lvTplPhotoSet(' + i + ',null)">×</button>' : '') + '</div>' : '') + '</div>'; }).join('') + '</div>' +
      '<p class="mu lv-small">Upload Andy’s photos under Library › Photos, then choose them here.</p>'; }
  W.lvTplPhotoSet = function (i, id) { var ph = (TPL.body.photos || []).slice(0, 3); ph[i] = id ? Number(id) : null; TPL.body.photos = ph.filter(function (x) { return x; }); markDirty(); draw(); };
  W.lvTplPhoto = function (i) { if (typeof W.lvPickPhoto !== 'function') { toast('Photo picker unavailable'); return; } W.lvPickPhoto(function (p) { W.lvTplPhotoSet(i, (p && (p.documentId || p.docId)) || p); }); };
  W.lvTplPhotoDrop = function (ev, i) { ev.preventDefault(); if (DRAG && DRAG.kind === 'photo' && DRAG.a) W.lvTplPhotoSet(i, DRAG.a); };
  function builder() {
    if (!TPL) return hd('Itinerary template') + emp('map', 'No template open', 'Open one from Library › Itineraries.');
    if (TPL.error) return hd('Itinerary template') + '<div class="err" role="alert">' + e(TPL.error) + ' <button class="btn o s" onclick="lvItOpen(' + Number(TPL.id) + ')">Retry</button></div>';
    if (TPL.loading) return hd('Itinerary template') + '<div class="lv-loading" role="status"><span></span>Loading…</div>';
    var t = TPL.t, D = TPL.days, di = Math.max(0, Math.min(L.tplDay || 0, D.length - 1)), day = D[di], manage = can('library.manage');
    L.tplLib = L.tplLib || 'activity';
    var crumbsHtml = '<nav class="lv-crumbs" aria-label="Folder path"><a class="lk" onclick="lvTplBack()">Itinerary templates</a>' + (store.itf && store.itf.data && t.folderId ? folderTree(store.itf.data.items).path(t.folderId).map(function (f) { return ' <span class="mu">›</span> ' + e(f.name); }).join('') : '') + '</nav>';
    var head = '<div class="lv-bhead"><div class="lv-bhead-l">' + crumbsHtml +
      '<input class="lv-title-in" aria-label="Template name" value="' + e(t.title) + '" oninput="lvTplTitle(this.value)"' + (manage ? '' : ' disabled') + '></div>' +
      '<div class="row" style="gap:10px;align-items:center"><span id="lvsave" class="mu lv-small" role="status">' + (TPL.saving ? 'Saving…' : TPL.dirty ? 'Unsaved changes' : 'All changes saved') + '</span>' +
      (typeof W.lbShare === 'function' ? '<button class="btn o" onclick="lbShare(\'templates\',' + t.id + ')">Share</button>' : '') +
      (typeof W.itView === 'function' ? '<button class="btn o" onclick="itView(' + t.id + ')">Preview</button>' : '') +
      (manage ? '<button id="lvtplsave" class="btn" onclick="lvTplSave()"' + (TPL.dirty && !TPL.saving ? '' : ' disabled') + '>Save</button>' : '') + '</div></div>' +
      '<nav class="lv-tabs" aria-label="Template sections">' + ['Itinerary', 'Overview'].map(function (x) { return '<button class="' + (TPL.tab === x ? 'on' : '') + '" onclick="lvTplTab(\'' + x + '\')">' + x + '</button>'; }).join('') + '</nav>';
    if (TPL.tab === 'Overview') {
      return head + '<div class="lv-page lv-fill"><section class="cd lv-card" style="max-width:820px"><header><h2>Overview</h2></header><div class="bd fm">' +
        '<label for="lvos">Summary</label><textarea id="lvos" rows="3" oninput="lvTplSummary(this.value)"' + (manage ? '' : ' disabled') + '>' + e(t.summary || '') + '</textarea>' +
        tplPhotos(manage) +
        '<p class="mu lv-small">' + D.length + ' days · ' + D.reduce(function (n, d) { return n + d.items.length; }, 0) + ' items · last updated ' + fdate(t.updatedAt) + (t.updatedBy ? ' by ' + e(t.updatedBy) : '') + '</p>' +
        '<p class="mu lv-small">Locations are taken from the ports and places of each day when you save.</p></div></section></div>';
    }
    // left: days
    var daysCol = '<section class="cd lv-col" aria-label="Days"><header><h2>' + D.length + ' day' + (D.length === 1 ? '' : 's') + '</h2>' + (manage ? '<button class="btn o s" onclick="lvTplAddDay()">+ Day</button>' : '') + '</header><ol class="lv-days">' +
      D.map(function (d, i) {
        return '<li class="lv-day' + (i === di ? ' on' : '') + '"' + (manage ? ' draggable="true" ondragstart="lvDragStart(event,\'day\',' + i + ')" ondragend="lvDragEnd(event)" ondragover="lvDragOver(event,\'day,item,lib\')" ondragleave="lvDragLeave(event)" ondrop="lvDrop(event,\'day\',' + i + ')"' : '') + '>' +
          (manage ? '<span class="lv-grip" aria-hidden="true">⋮⋮</span>' : '') + '<button class="lv-day-b" onclick="lvTplDay(' + i + ')" aria-current="' + (i === di) + '"><span class="lv-dayn">' + (i + 1) + '</span><span class="lv-ell">' + e(dayLabel(d, i)) + '</span><span class="mu lv-small">' + d.items.length + '</span></button>' +
          (manage ? menu('tday' + i, [['Move up', "lvTplDayOp('up'," + i + ')'], ['Move down', "lvTplDayOp('down'," + i + ')'], ['Duplicate', "lvTplDayOp('dup'," + i + ')'], ['Delete', "lvTplDayOp('del'," + i + ')', 1]]) : '') + '</li>';
      }).join('') + '</ol></section>';
    // middle: the chosen day
    var dayCol = !day ? '<section class="cd lv-col">' + emp('list', 'No days yet', manage ? 'Add the first day.' : '', manage ? '<button class="btn" onclick="lvTplAddDay()">+ Add day</button>' : '') + '</section>' :
      '<section class="lv-col lv-daycol" aria-label="Day ' + (di + 1) + '">' +
      '<div class="cd lv-dayhead"' + (manage ? ' ondragover="lvDragOver(event,\'photo\')" ondragleave="lvDragLeave(event)" ondrop="lvDrop(event,\'cover\')"' : '') + '>' +
        '<div class="lv-cover">' + (day.coverDocumentId ? '<img src="' + photoUrl(day.coverDocumentId) + '" alt="Day ' + (di + 1) + ' cover">' : '<span>' + ic('image', 22) + '<small>Drop a photo here</small></span>') + (manage ? '<button class="btn o s lv-cover-b" onclick="lvPickPhoto(\'cover\',0)">' + (day.coverDocumentId ? 'Change' : 'Choose') + ' photo</button>' : '') + '</div>' +
        '<div class="lv-dayinfo"><span class="lv-eyebrow">Day ' + (di + 1) + '</span><input class="lv-daytitle" aria-label="Day title" placeholder="' + e(dayLabel(day, di)) + '" value="' + e(day.title || '') + '" oninput="lvTplDayTitle(this.value)"' + (manage ? '' : ' disabled') + '>' +
        '<span class="mu lv-small">' + day.items.length + ' item' + (day.items.length === 1 ? '' : 's') + '</span>' +
        (manage ? '<div class="rel" style="margin-top:6px"><button class="btn o s" onclick="mn(\'tadd\')">+ Add item ' + ic('chev', 12) + '</button>' + (S.menu === 'tadd' ? '<div class="dd lv-dd" style="left:0;right:auto">' + ITEM_TYPES.map(function (x) { return '<a onclick="S.menu=null;lvTplItem(null,\'' + x[0] + '\')">' + x[1] + '</a>'; }).join('') + '</div>' : '') + '</div>' : '') + '</div></div>' +
      '<div class="lv-items">' + day.items.map(function (it, j) {
        return '<article class="cd lv-item"' + (manage ? ' draggable="true" ondragstart="lvDragStart(event,\'item\',' + j + ')" ondragend="lvDragEnd(event)" ondragover="lvDragOver(event,\'item,photo,lib\')" ondragleave="lvDragLeave(event)" ondrop="lvDrop(event,\'item\',' + j + ')"' : '') + '>' +
          (manage ? '<span class="lv-grip" aria-hidden="true">⋮⋮</span>' : '') +
          '<div class="lv-item-img">' + (it.photoDocumentId ? '<img loading="lazy" src="' + photoUrl(it.photoDocumentId) + '" alt="">' : it.imageUrl && /^https:\/\//.test(it.imageUrl) ? '<img loading="lazy" src="' + e(it.imageUrl) + '" alt="">' : ic(it.type === 'port' ? 'map' : 'image', 18)) + '</div>' +
          '<button class="lv-item-b" onclick="lvTplItem(' + j + ')"><span class="mu lv-small">' + e(typeLabel(it.type)) + (it.time ? ' · ' + e(it.time) : '') + (it.place && it.type !== 'port' ? ' · ' + e(it.place) : '') + '</span><b>' + e(it.title || it.place || 'Untitled') + '</b>' +
          (it.description ? '<span class="lv-desc">' + e(String(it.description).slice(0, 180)) + (String(it.description).length > 180 ? '…' : '') + '</span>' : '') + '</button>' +
          '<span class="lv-price">' + e(it.price || '') + '</span>' +
          (manage ? menu('titm' + j, [['Edit', 'lvTplItem(' + j + ')'], ['Move up', "lvTplItemOp('up'," + j + ')'], ['Move down', "lvTplItemOp('down'," + j + ')'], ['Move to another day', 'lvTplMoveTo(' + j + ')'], ['Duplicate', "lvTplItemOp('dup'," + j + ')']].concat(it.photoDocumentId ? [['Remove photo', "lvTplItemOp('nophoto'," + j + ')']] : []).concat([['Remove', "lvTplItemOp('del'," + j + ')', 1]])) : '') + '</article>';
      }).join('') +
      (manage ? '<div class="lv-dropzone" ondragover="lvDragOver(event,\'lib,item\')" ondragleave="lvDragLeave(event)" ondrop="lvDrop(event,\'dayend\')">' + ic('plus', 16) + ' Drag activities here, or use “+ Add item”</div>' : '') + '</div></section>';
    // right: library panel
    var q = (L.tplLibQ || '').trim(), lib = L.tplLib === 'photo' ? load('tlp', '/library/templates?kind=document&tag=photo&summary=1&perPage=40' + (q ? '&q=' + encodeURIComponent(q) : ''))
      : load('tla', '/library/templates?kind=activity&summary=1&perPage=40' + (q ? '&q=' + encodeURIComponent(q) : ''));
    var libCol = !manage ? '' : '<aside class="cd lv-col" aria-label="Library items"><header style="flex-direction:column;align-items:stretch;gap:8px"><h2>Library items</h2>' +
      '<div class="si2 lv-search"><span>' + ic('search') + '</span><input id="lvlq" aria-label="Search the library" placeholder="Search" value="' + e(q) + '" oninput="lvLibQ(this.value)"></div>' +
      '<div class="seg lv-seg">' + [['activity', 'Activities'], ['photo', 'Photos']].map(function (k) { return '<button class="' + (L.tplLib === k[0] ? 'on' : '') + '" onclick="lvLibPanel(\'' + k[0] + '\')">' + k[1] + '</button>'; }).join('') + '</div></header>' +
      '<div class="lv-libl">' + view(lib, function (r) {
        if (!r.items.length) return '<p class="mu lv-small" style="padding:8px">' + (L.tplLib === 'photo' ? 'No photos yet. Upload them in Library › Photos.' : 'No activities yet. Create them in Library › Content hub › Activities.') + '</p>';
        return r.items.map(function (x) {
          if (L.tplLib === 'photo') return x.body && x.body.documentId ? '<div class="lv-libi" draggable="true" ondragstart="lvDragStart(event,\'photo\',' + Number(x.body.documentId) + ')" ondragend="lvDragEnd(event)" title="Drag onto an item or the day cover"><img loading="lazy" src="' + photoUrl(x.body.documentId) + '" alt=""><span class="lv-ell">' + e(x.title) + '</span></div>' : '';
          return '<div class="lv-libi" draggable="true" ondragstart="lvDragStart(event,\'lib\',' + x.id + ')" ondragend="lvDragEnd(event)" title="Drag into the day"><span class="lv-libic">' + ic('map', 15) + '</span><span class="lv-ell"><b>' + e(x.title) + '</b><br><span class="mu lv-small">' + e(typeLabel(x.body && x.body.type) + (x.body && x.body.location ? ' · ' + x.body.location : '')) + '</span></span>' +
            '<button class="ib" aria-label="Add ' + e(x.title) + ' to day ' + (di + 1) + '" onclick="lvAddLib(' + x.id + ')">' + ic('plus', 14) + '</button></div>';
        }).join('');
      }) + '</div></aside>';
    return head + '<div class="lv-builder lv-fill' + (manage ? '' : ' lv-ro') + '">' + daysCol + dayCol + libCol + '</div>';
  }
  W.lvAddLib = function (id) { if (TPL && TPL.days && TPL.days[L.tplDay]) addFromLibrary(id, TPL.days[L.tplDay].items.length); };

  /* ============================================================ AUTOMATIONS IN FOLDERS (1.4.0) */
  L.au = L.au || { folder: null, sel: null, q: '' };
  var AU = L.au, AUED = null; // AUED = the automation open in the editor (full record, edited in place)
  var TRIG = { 'trip.created': 'Trip created', 'trip.status_changed': 'Trip status changed', 'trip.departure_approaching': 'Days before departure', 'trip.return_passed': 'Days after return',
    'booking.created': 'Booking created', 'booking.status_changed': 'Booking status changed', 'contact.created': 'Contact created', 'contact.updated': 'Contact updated', 'invoice.issued': 'Invoice issued',
    'invoice.due_approaching': 'Days before an invoice is due', 'payment.recorded': 'Payment recorded', 'task.completed': 'Task completed', 'call.logged': 'Call logged', 'schedule.date': 'On a date',
    'passport.expiring': 'Passport expiring', 'contact.birthday': 'Birthday', 'contact.anniversary': 'Anniversary', 'portal.approved': 'Client approved the trip', 'portal.changes_requested': 'Client requested changes',
    'document.uploaded': 'Document uploaded', 'group.registration': 'Group registration', 'form.submitted': 'Form submitted' };
  var ACT = { create_task: 'Create task', queue_email: 'Send email', notify: 'Notify staff', schedule_followup: 'Schedule follow-up', update_status: 'Change status', timeline: 'Add to history' };
  function trigText(w) { var c = w.triggerConfig || {}, t = TRIG[w.triggerType] || w.triggerType;
    if (c.daysBefore != null) return c.daysBefore + ' day' + (c.daysBefore == 1 ? '' : 's') + ' before ' + (w.triggerType === 'invoice.due_approaching' ? 'invoice due date' : w.triggerType === 'trip.departure_approaching' ? 'departure' : TRIG[w.triggerType].toLowerCase());
    if (c.daysAfter != null) return c.daysAfter + ' day' + (c.daysAfter == 1 ? '' : 's') + ' after return';
    if (c.date) return 'On ' + fdate(c.date);
    var to = (w.conditions || []).find(function (x) { return x.field === 'event.to'; }); return to ? t + ' to ' + to.value : t; }
  function actText(w) { var n = {}; (w.actions || []).forEach(function (a) { n[a.type] = (n[a.type] || 0) + 1; });
    return Object.keys(n).map(function (k) { return (k === 'create_task' ? n[k] + ' task' + (n[k] > 1 ? 's' : '') : k === 'queue_email' ? (n[k] > 1 ? n[k] + ' emails' : 'Email') : ACT[k]); }).join(' · ') || '—'; }
  function statusPillAu(s) { var m = { active: ['On', 'lv-st-on'], draft: ['Draft', 'lv-st-draft'], disabled: ['Off', 'lv-st-off'], archived: ['Archived', 'lv-st-off'] }[s] || [s, 'lv-st-draft']; return '<span class="lv-st ' + m[1] + '">' + m[0] + '</span>'; }
  W.lvAuCd = function (f) { AU.folder = f; AU.sel = null; AUED = null; AU.q = ''; S.menu = null; L.pg.au = 1; draw(); };
  W.lvAuQ = function (v) { clearTimeout(W.__lvq3); W.__lvq3 = setTimeout(function () { AU.q = v; L.pg.au = 1; draw(); var i = document.getElementById('lvaq'); if (i) { i.focus(); i.setSelectionRange(v.length, v.length); } }, 250); };
  W.lvAuSel = function (id) {
    AU.sel = id; AUED = { loading: true, id: id }; S.menu = null; draw();
    api('GET', '/workflows/' + id).then(function (r) { if (AU.sel !== id) return; AUED = JSON.parse(JSON.stringify(r.workflow)); AUED.dirty = false; draw(); })
      .catch(function (x) { AUED = { id: id, error: errText(x) }; draw(); });
  };
  function auRefresh() { drop('auf', 'aul'); }
  W.lvAuNewFolder = function () {
    dlg('New folder', '<label for="lvn">Folder name</label><input id="lvn" maxlength="80" placeholder="e.g. EXPEDITIONS">', 'Create', function () {
      var n = val('lvn'); if (!n) return err('Enter a folder name.');
      AU.extra = (AU.extra || []).filter(function (x) { return x !== n; }).concat([n]); cl(); AU.folder = n; AU.sel = null; AUED = null; toast('Folder created. Move automations into it, or create one here.'); draw();
    });
  };
  W.lvAuNew = function () {
    return api('POST', '/workflows', { name: 'New automation', folder: AU.folder && AU.folder !== 'none' ? AU.folder : '', triggerType: 'trip.status_changed', conditions: [{ field: 'event.to', op: 'eq', value: 'Booked' }], actions: [{ type: 'create_task', params: { title: 'Follow up with the client', dueInDays: 1, priority: 'normal', assignTo: 'entity_owner' } }] })
      .then(function (r) { auRefresh(); toast('Draft automation created'); lvAuSel(r.workflow.id); }).catch(function (x) { toast(errText(x)); });
  };
  W.lvAuMove = function (id) {
    var fl = (store.auf && store.auf.data ? store.auf.data.items.map(function (f) { return f.name; }) : []).concat(AU.extra || []);
    dlg('Move to folder', '<label for="lvmf">Folder</label><select id="lvmf"><option value="">No folder</option>' + fl.filter(function (x, i) { return fl.indexOf(x) === i; }).map(function (f) { return '<option>' + e(f) + '</option>'; }).join('') + '</select><label for="lvmn">…or a new folder</label><input id="lvmn" maxlength="80">', 'Move', function () {
      var to = val('lvmn') || val('lvmf');
      return api('PUT', '/workflows/' + id, { folder: to }).then(function () { cl(); toast('Moved'); auRefresh(); if (AUED && AUED.id === id) AUED.folder = to || null; draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvAuFolderRename = function (name) {
    dlg('Rename folder', '<label for="lvn">Folder name</label><input id="lvn" maxlength="80" value="' + e(name) + '">', 'Save', function () {
      var to = val('lvn'); if (!to) return err('Enter a folder name.');
      return api('PUT', '/workflows/folders', { from: name, to: to }).then(function () { cl(); if (AU.folder === name) AU.folder = to; auRefresh(); toast('Folder renamed'); draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvAuFolderEmpty = function (name) {
    dlg('Remove folder', '<p>The automations in <b>' + e(name) + '</b> are kept and moved out of the folder.</p>', 'Remove folder', function () {
      return api('PUT', '/workflows/folders', { from: name, to: '' }).then(function () { cl(); AU.folder = null; auRefresh(); toast('Folder removed'); draw(); }).catch(function (x) { err(errText(x)); });
    });
  };
  W.lvAuStatus = function (id, to) {
    var go2 = function () { return api('POST', '/workflows/' + id + '/' + to).then(function (r) { cl(); auRefresh(); if (AUED && AUED.id === id) { AUED.status = r.workflow.status; AUED.version = r.workflow.version; } toast(to === 'enable' ? 'Automation switched on' : to === 'disable' ? 'Automation switched off' : 'Archived'); if (to === 'archive') { AU.sel = null; AUED = null; } draw(); }).catch(function (x) { err(errText(x)); toast(errText(x)); }); };
    if (to === 'enable') dlg('Switch on this automation?', '<p>From now on it runs for real events: emails go to clients and tasks are created. It does not run for past events.</p>', 'Switch on', go2);
    else if (to === 'archive') dlg('Archive this automation?', '<p>It stops running and is hidden from the list.</p>', 'Archive', go2);
    else go2();
  };
  W.lvAuDup = function (id) { api('POST', '/workflows/' + id + '/duplicate').then(function (r) { auRefresh(); toast('Duplicated'); lvAuSel(r.workflow.id); }).catch(function (x) { toast(errText(x)); }); };
  /* drag automations onto a folder tile */
  W.lvAuDrag = function (ev, id) { DRAG = { kind: 'au', a: id }; try { ev.dataTransfer.setData('text/plain', 'au'); } catch (x) { } };
  W.lvAuDropFolder = function (ev, name) {
    ev.preventDefault(); ev.currentTarget.classList.remove('lv-over'); var d = DRAG; DRAG = null; if (!d || d.kind !== 'au') return;
    api('PUT', '/workflows/' + d.a, { folder: name }).then(function () { toast('Moved to ' + (name || 'no folder')); auRefresh(); draw(); }).catch(function (x) { toast(errText(x)); });
  };
  /* editor changes */
  W.lvAuSet = function (path, v) {
    if (!AUED) return; var o = AUED, k = path.split('.'); for (var i = 0; i < k.length - 1; i++) { if (o[k[i]] == null || typeof o[k[i]] !== 'object') o[k[i]] = {}; o = o[k[i]]; }
    o[k[k.length - 1]] = v; AUED.dirty = true; var s = document.getElementById('lvausave'); if (s) s.disabled = false;
  };
  W.lvAuTrig = function (v) {
    AUED.triggerType = v; AUED.triggerConfig = {};
    if (v === 'trip.departure_approaching' || v === 'invoice.due_approaching' || v === 'passport.expiring') AUED.triggerConfig.daysBefore = 30;
    if (v === 'contact.birthday' || v === 'contact.anniversary') AUED.triggerConfig.daysBefore = 0;
    if (v === 'trip.return_passed') AUED.triggerConfig.daysAfter = 1;
    if (v === 'schedule.date') AUED.triggerConfig.date = new Date().toISOString().slice(0, 10);
    AUED.conditions = (AUED.conditions || []).filter(function (c) { return c.field.indexOf('event.') !== 0 || v === 'trip.status_changed' || v === 'booking.status_changed'; });
    AUED.dirty = true; draw();
  };
  W.lvAuAddAct = function (t) {
    var def = { create_task: { title: 'Follow up', dueInDays: 1, priority: 'normal', assignTo: 'entity_owner' }, queue_email: { templateId: 0 }, notify: { to: 'entity_owner', message: 'Check {{trip.name}}' },
      schedule_followup: { inDays: 3, atTime: '09:00', action: 'create_task', text: 'Follow up', assignTo: 'entity_owner' }, update_status: { target: 'trip.status', value: 'Planning' }, timeline: { text: 'Automation ran' } }[t];
    AUED.actions.push({ type: t, params: def }); AUED.dirty = true; S.menu = null; draw();
  };
  W.lvAuActOp = function (op, i) { var A = AUED.actions; if (op === 'up' && i > 0) A.splice(i - 1, 0, A.splice(i, 1)[0]); if (op === 'down' && i < A.length - 1) A.splice(i + 1, 0, A.splice(i, 1)[0]); if (op === 'del') A.splice(i, 1); AUED.dirty = true; draw(); };
  W.lvAuActDrag = function (ev, i) { DRAG = { kind: 'act', a: i }; try { ev.dataTransfer.setData('text/plain', 'act'); } catch (x) { } };
  W.lvAuActDrop = function (ev, i) { ev.preventDefault(); ev.currentTarget.classList.remove('lv-over'); var d = DRAG; DRAG = null; if (!d || d.kind !== 'act' || d.a === i) return; var A = AUED.actions; A.splice(i, 0, A.splice(d.a, 1)[0]); AUED.dirty = true; draw(); };
  W.lvAuCond = function (op, i) { AUED.conditions = AUED.conditions || []; if (op === 'add') AUED.conditions.push({ field: '', op: 'eq', value: '' }); if (op === 'del') AUED.conditions.splice(i, 1); AUED.dirty = true; draw(); };
  /* Merge fields go where the cursor last was: the field's path and caret are remembered when it loses focus. */
  var lastField = null;
  W.lvAuFocus = function (el) { lastField = { path: el.getAttribute('data-path'), pos: el.selectionStart == null ? el.value.length : el.selectionStart }; };
  W.lvAuVar = function (v) {
    S.menu = null; if (!lastField || !AUED) { toast('Click in a text box first.'); draw(); return; }
    var o = AUED, k = lastField.path.split('.'); for (var i = 0; i < k.length - 1; i++) o = o[k[i]];
    var cur = String(o[k[k.length - 1]] || ''), at = Math.min(lastField.pos, cur.length), tok = '{{' + v + '}}';
    lvAuSet(lastField.path, cur.slice(0, at) + tok + cur.slice(at)); lastField.pos = at + tok.length; draw();
    var el = document.querySelector('[data-path="' + lastField.path + '"]'); if (el) { el.focus(); el.setSelectionRange(lastField.pos, lastField.pos); }
  };
  W.lvAuSave = function () {
    var w = AUED; if (!w || w.saving) return; w.saving = true; draw();
    return api('PUT', '/workflows/' + w.id, { name: w.name, folder: w.folder || '', description: w.description, triggerType: w.triggerType, triggerConfig: w.triggerConfig, conditions: (w.conditions || []).filter(function (c) { return c.field; }), actions: w.actions, delayMinutes: w.delayMinutes || 0, version: w.version })
      .then(function (r) { AUED = JSON.parse(JSON.stringify(r.workflow)); AUED.dirty = false; auRefresh(); toast('Automation saved'); draw(); })
      .catch(function (x) { w.saving = false; w.err = errText(x); draw(); });
  };
  W.lvAuTest = function () {
    var w = AUED; dlg('Test with a real record', '<p class="mu lv-small">Nothing is sent or created: this shows what would happen.</p><label for="lvte">' + e((w.triggerType || '').split('.')[0]) + ' number (ID)</label><input id="lvte" inputmode="numeric" placeholder="e.g. 12"><div id="lvtres"></div>', 'Run test', function () {
      var id = Number(val('lvte')); if (!id) return err('Enter a record ID.');
      return api('POST', '/workflows/' + w.id + '/test', { entityId: id }).then(function (r) {
        var p = r.preview || {}, o = document.getElementById('lvtres');
        if (o) o.innerHTML = '<div class="lv-testres"><b>' + (p.wouldRun === false || p.conditionsMet === false ? 'Would NOT run' : 'Would run') + '</b><pre>' + e(JSON.stringify(p, null, 2)) + '</pre></div>';
      }).catch(function (x) { err(errText(x)); });
    }, 640);
  };

  function auEditor(meta, staff, tpls) {
    var w = AUED; if (!w) return '<section class="cd lv-card lv-auempty"><div class="em2">' + ic('bolt', 20) + '<b>Select an automation</b><p>Its trigger, timing and actions open here.</p></div></section>';
    if (w.loading) return '<section class="cd lv-card"><div class="lv-loading"><span></span>Loading…</div></section>';
    if (w.error) return '<section class="cd lv-card"><div class="err" role="alert">' + e(w.error) + ' <button class="btn o s" onclick="lvAuSel(' + w.id + ')">Retry</button></div></section>';
    var c = w.triggerConfig || {}, ent = (meta.triggers.find(function (t) { return t.code === w.triggerType; }) || {}).entity;
    var vars = Object.keys(meta.variables || {});
    var sel = function (path, opts, cur, extra) { return '<select onchange="lvAuSet(\'' + path + '\',this.value);draw()"' + (extra || '') + '>' + opts.map(function (o) { return '<option value="' + e(o[0]) + '"' + (String(cur) === String(o[0]) ? ' selected' : '') + '>' + e(o[1]) + '</option>'; }).join('') + '</select>'; };
    var txt = function (path, cur, ph, area) { return area ? '<textarea rows="3" data-path="' + path + '" onblur="lvAuFocus(this)" oninput="lvAuSet(\'' + path + '\',this.value)" placeholder="' + e(ph || '') + '">' + e(cur || '') + '</textarea>' : '<input value="' + e(cur == null ? '' : cur) + '" data-path="' + path + '" onblur="lvAuFocus(this)" oninput="lvAuSet(\'' + path + '\',this.value)" placeholder="' + e(ph || '') + '">'; };
    var num = function (path, cur, min, max) { return '<input type="number" min="' + min + '" max="' + max + '" value="' + e(cur) + '" oninput="lvAuSet(\'' + path + '\',Number(this.value))" style="width:90px">'; };
    var who = [['entity_owner', 'Trip/contact owner'], ['workflow_owner', 'Automation owner']].concat(staff.map(function (s) { return [s.id, s.fullName]; }));
    var fields = []; if (w.triggerType === 'trip.status_changed' || w.triggerType === 'booking.status_changed') fields.push(['event.to', 'New status'], ['event.from', 'Previous status']);
    if (ent && meta.fields[ent]) Object.keys(meta.fields[ent]).forEach(function (k) { fields.push([ent + '.' + k, typeLabel(ent) + ' ' + k.replace('_', ' ')]); });
    var ops = [['eq', 'is'], ['neq', 'is not'], ['contains', 'contains'], ['in', 'is one of'], ['gt', '>'], ['lt', '<'], ['empty', 'is empty'], ['not_empty', 'is not empty']];
    var timing = c.daysBefore != null ? '<label>Days before</label>' + num('triggerConfig.daysBefore', c.daysBefore, 0, 365) : c.daysAfter != null ? '<label>Days after</label>' + num('triggerConfig.daysAfter', c.daysAfter, 0, 365) : c.date ? '<label>Date</label><input type="date" value="' + e(c.date) + '" oninput="lvAuSet(\'triggerConfig.date\',this.value)">' : '<label>Timing</label><p class="mu lv-small" style="margin:6px 0">Immediately when it happens</p>';
    var actForm = function (a, i) {
      var p = a.params || {}, b = 'actions.' + i + '.params.';
      if (a.type === 'create_task') return '<label>Task title</label>' + txt(b + 'title', p.title) + '<div class="lv-3col"><div><label>Due in (days)</label>' + num(b + 'dueInDays', p.dueInDays, 0, 365) + '</div><div><label>Priority</label>' + sel(b + 'priority', [['low', 'Low'], ['normal', 'Normal'], ['high', 'High'], ['urgent', 'Urgent']], p.priority) + '</div><div><label>Assign to</label>' + sel(b + 'assignTo', who, p.assignTo) + '</div></div><label>Description</label>' + txt(b + 'description', p.description, '', true);
      if (a.type === 'queue_email') { var tp = tpls.find(function (t) { return t.id === Number(p.templateId); });
        return '<label>Email template</label>' + sel(b + 'templateId', [[0, 'Choose a template…']].concat(tpls.map(function (t) { return [t.id, t.name]; })), p.templateId) + (tp ? '<p class="mu lv-small" style="margin:6px 0 0">Subject: ' + e(tp.subject || '') + ' · <a class="lk" onclick="go(\'emt\')">Edit template</a></p>' : '') + '<p class="mu lv-small" style="margin:4px 0 0">Sent to the primary contact.</p>'; }
      if (a.type === 'notify') return '<label>Notify</label>' + sel(b + 'to', who.concat([['role:admin', 'All admins'], ['role:advisor', 'All advisors'], ['role:operations', 'Operations team']]), p.to) + '<label>Message</label>' + txt(b + 'message', p.message);
      if (a.type === 'schedule_followup') return '<div class="lv-3col"><div><label>In (days)</label>' + num(b + 'inDays', p.inDays, 0, 365) + '</div><div><label>At</label><input type="time" value="' + e(p.atTime || '09:00') + '" oninput="lvAuSet(\'' + b + 'atTime\',this.value)"></div><div><label>Then</label>' + sel(b + 'action', [['create_task', 'Create task'], ['notify', 'Notify']], p.action) + '</div></div><label>Text</label>' + txt(b + 'text', p.text) + '<label>For</label>' + sel(b + 'assignTo', who, p.assignTo);
      if (a.type === 'update_status') { var tg = meta.statusTargets[p.target] || []; return '<label>Change</label>' + sel(b + 'target', [['trip.status', 'Trip status'], ['contact.lead_status', 'Lead status']], p.target) + '<label>To</label>' + sel(b + 'value', tg.map(function (x) { return [x, x]; }), p.value); }
      return '<label>Text</label>' + txt(b + 'text', p.text);
    };
    return '<section class="cd lv-card lv-aued" aria-label="Automation editor">' +
      '<header><div style="min-width:0;flex:1"><span class="lv-eyebrow">' + e(w.folder || 'No folder') + ' · ' + statusPillAu(w.status) + '</span><input class="lv-auname" aria-label="Automation name" value="' + e(w.name) + '" oninput="lvAuSet(\'name\',this.value)"></div>' +
      menu('aued', [['Duplicate', 'lvAuDup(' + w.id + ')'], ['Move to folder', 'lvAuMove(' + w.id + ')'], ['Run history', "S.tab.au='Execution history';draw()"], ['Archive', "lvAuStatus(" + w.id + ",'archive')", 1]]) + '</header>' +
      '<div class="bd fm lv-aubody">' +
      (w.err ? '<div class="err" role="alert">' + e(w.err) + '</div>' : '') +
      '<div class="lv-2col"><div><label>When</label><select onchange="lvAuTrig(this.value)">' + meta.triggers.map(function (t) { return '<option value="' + t.code + '"' + (t.code === w.triggerType ? ' selected' : '') + '>' + e(TRIG[t.code] || t.code) + '</option>'; }).join('') + '</select></div><div>' + timing + '</div></div>' +
      '<div class="lv-sect"><span>Only if</span>' + (w.conditions || []).map(function (cd, i) {
        var b = 'conditions.' + i + '.';
        return '<div class="lv-cond">' + sel(b + 'field', [['', 'Choose a field…']].concat(fields), cd.field) + sel(b + 'op', ops, cd.op) + (cd.op === 'empty' || cd.op === 'not_empty' ? '' : (cd.field === 'event.to' || cd.field === 'event.from' || cd.field === 'trip.status' ? sel(b + 'value', [['', '…']].concat(meta.statusTargets['trip.status'].map(function (x) { return [x, x]; })), cd.value) : txt(b + 'value', cd.value))) + '<button class="ib" aria-label="Remove condition" onclick="lvAuCond(\'del\',' + i + ')">' + ic('x', 14) + '</button></div>';
      }).join('') + '<button class="btn o s" onclick="lvAuCond(\'add\')">+ Condition</button></div>' +
      '<div class="lv-sect"><span>Then</span>' + w.actions.map(function (a, i) {
        return '<div class="lv-act" draggable="true" ondragstart="lvAuActDrag(event,' + i + ')" ondragover="lvDragOver(event,\'act\')" ondragleave="lvDragLeave(event)" ondrop="lvAuActDrop(event,' + i + ')"><div class="lv-acth"><span class="lv-grip" aria-hidden="true">⋮⋮</span><b>' + (i + 1) + ' · ' + e(ACT[a.type] || a.type) + '</b>' +
          '<span class="row" style="margin-left:auto;gap:2px"><button class="ib" aria-label="Move up" onclick="lvAuActOp(\'up\',' + i + ')">↑</button><button class="ib" aria-label="Move down" onclick="lvAuActOp(\'down\',' + i + ')">↓</button><button class="ib" aria-label="Remove action" onclick="lvAuActOp(\'del\',' + i + ')">' + ic('x', 14) + '</button></span></div>' + actForm(a, i) + '</div>';
      }).join('') +
      '<div class="row" style="gap:8px"><div class="rel"><button class="btn o s" onclick="mn(\'auadd\')">+ Add action ' + ic('chev', 12) + '</button>' + (S.menu === 'auadd' ? '<div class="dd lv-dd" style="left:0;right:auto">' + Object.keys(ACT).map(function (k) { return '<a onclick="lvAuAddAct(\'' + k + '\')">' + ACT[k] + '</a>'; }).join('') + '</div>' : '') + '</div>' +
      '<div class="rel"><button class="btn o s" onclick="mn(\'auvar\')">Insert merge field ' + ic('chev', 12) + '</button>' + (S.menu === 'auvar' ? '<div class="dd lv-dd lv-dd-scroll" style="left:0;right:auto">' + vars.map(function (v) { return '<a onmousedown="event.preventDefault()" onclick="lvAuVar(\'' + v + '\')">' + e(meta.variables[v]) + ' <span class="mu">{{' + v + '}}</span></a>'; }).join('') + '</div>' : '') + '</div></div></div></div>' +
      '<footer class="lv-aufoot">' + (w.status === 'active' ? '<button class="btn o" onclick="lvAuStatus(' + w.id + ',\'disable\')">Switch off</button>' : '<button class="btn o" onclick="lvAuStatus(' + w.id + ',\'enable\')"' + (w.dirty ? ' disabled title="Save first"' : '') + '>Switch on</button>') +
      '<button class="btn o" onclick="lvAuTest()">Test with a record</button><button id="lvausave" class="btn" onclick="lvAuSave()"' + (w.dirty && !w.saving ? '' : ' disabled') + '>' + (w.saving ? 'Saving…' : 'Save') + '</button></footer></section>';
  }

  function automations() {
    if (!can('workflows.manage')) return hd('Automations') + emp('lock', 'You don’t have access to automations', 'Ask an administrator.');
    var F = load('auf', '/workflows/folders'), q = (AU.q || '').trim();
    var Lst = load('aul', '/workflows?' + (q ? 'q=' + encodeURIComponent(q) : 'folder=' + encodeURIComponent(AU.folder == null ? 'none' : AU.folder)));
    var meta = load('aum', '/workflows/meta'), staff = load('aus', '/contacts/staff-options'), tpls = load('aut', '/email-templates');
    var right = '<div class="si2 lv-search"><span>' + ic('search') + '</span><input id="lvaq" aria-label="Search automations" placeholder="Search" value="' + e(AU.q || '') + '" oninput="lvAuQ(this.value)"></div>' +
      '<button class="btn o ic1" aria-label="New folder" title="New folder" onclick="lvAuNewFolder()">' + ic('folder', 16) + '</button><button class="btn" onclick="lvAuNew()">+ New automation</button>';
    var tabsBar = tabs('au', ['Automations', 'Upcoming runs', 'Execution history', 'Templates']);
    if (!F.data || !Lst.data || !meta.data) return hd('Automations', right) + tabsBar + view({ error: F.error || Lst.error || meta.error }, null);
    var folders = F.data.items.map(function (f) { return f.name; }), extra = (AU.extra || []).filter(function (x) { return folders.indexOf(x) < 0; });
    var cur = AU.folder, items = Lst.data.items;
    var crumb = '<nav class="lv-crumbs" aria-label="Folder path"><a class="lk" onclick="lvAuCd(null)">All automations</a>' + (q ? ' <span class="mu">›</span> Search results' : cur ? ' <span class="mu">›</span> <b>' + e(cur) + '</b>' : '') + '</nav>';
    var tiles = (cur || q) ? '' : '<div class="lv-fstrip">' + F.data.items.map(function (f) {
      return '<div class="lv-ftile" tabindex="0" onclick="lvAuCd(\'' + e(f.name).replace(/'/g, '&#39;') + '\')" onkeydown="if(event.key===\'Enter\')this.click()" ondragover="lvDragOver(event,\'au\')" ondragleave="lvDragLeave(event)" ondrop="lvAuDropFolder(event,\'' + e(f.name).replace(/'/g, '&#39;') + '\')">' + ic('folder', 18) + '<b>' + e(f.name) + '</b><span class="mu">' + f.count + (f.active ? ' · ' + f.active + ' on' : '') + '</span>' +
        menu('auf' + folders.indexOf(f.name), [['Open', "lvAuCd('" + e(f.name).replace(/'/g, '&#39;') + "')"], ['Rename', "lvAuFolderRename('" + e(f.name).replace(/'/g, '&#39;') + "')"], ['Remove folder', "lvAuFolderEmpty('" + e(f.name).replace(/'/g, '&#39;') + "')", 1]]) + '</div>';
    }).join('') + extra.map(function (n) { return '<div class="lv-ftile" tabindex="0" onclick="lvAuCd(\'' + e(n).replace(/'/g, '&#39;') + '\')" ondragover="lvDragOver(event,\'au\')" ondragleave="lvDragLeave(event)" ondrop="lvAuDropFolder(event,\'' + e(n).replace(/'/g, '&#39;') + '\')">' + ic('folder', 18) + '<b>' + e(n) + '</b><span class="mu">0</span></div>'; }).join('') + '</div>';
    var size = fit(availH() - 300 - (tiles ? 64 : 0), 41, 5, 30), p = pager('au', items.length, size);
    var list = '<section class="cd lv-card lv-aulist">' + (items.length ? '<div class="tw"><table class="t2 lv-lib" data-nopaging="1"><colgroup><col style="width:38%"><col style="width:28%"><col style="width:18%"><col style="width:10%"><col style="width:6%"></colgroup><thead><tr><th>Name</th><th>Trigger</th><th>Actions</th><th>Status</th><th><span class="lv-vh">More</span></th></tr></thead><tbody>' +
      items.slice(p.from, p.to).map(function (w) {
        return '<tr class="c' + (AU.sel === w.id ? ' lv-rowsel' : '') + '" tabindex="0" draggable="true" ondragstart="lvAuDrag(event,' + w.id + ')" onclick="lvAuSel(' + w.id + ')" onkeydown="if(event.key===\'Enter\')lvAuSel(' + w.id + ')">' +
          '<td class="lv-ell"><b>' + e(w.name) + '</b>' + (q && w.folder ? ' <span class="mu lv-small">· ' + e(w.folder) + '</span>' : '') + '</td><td class="lv-ell">' + e(trigText(w)) + '</td><td class="lv-ell mu">' + e(actText(w)) + '</td><td>' + statusPillAu(w.status) + '</td><td>' +
          menu('aur' + w.id, [['Open', 'lvAuSel(' + w.id + ')'], ['Duplicate', 'lvAuDup(' + w.id + ')'], ['Move to folder', 'lvAuMove(' + w.id + ')'], w.status === 'active' ? ['Switch off', 'lvAuStatus(' + w.id + ",'disable')"] : ['Switch on', 'lvAuStatus(' + w.id + ",'enable')"], ['Archive', 'lvAuStatus(' + w.id + ",'archive')", 1]]) + '</td></tr>';
      }).join('') + '</tbody></table></div>' : emp('bolt', q ? 'No automations match “' + e(q) + '”' : cur ? 'This folder is empty' : (F.data.items.length ? 'Every automation is in a folder' : 'No automations yet'), cur ? 'Drag automations onto a folder, or create one here.' : '')) + p.html('automations') + '</section>';
    var editor = (staff.data && tpls.data) ? auEditor(meta.data, staff.data.items || [], (tpls.data.items || []).filter(function (t) { return t.status !== 'archived'; })) : '<section class="cd lv-card"><div class="lv-loading"><span></span>Loading…</div></section>';
    var offc = ''; if (!cur && !q && can('bookings.manage')) { var OF = load('auoff', '/statements/step-off'), oi = (OF.data && OF.data.items) || []; /* 1.11.55 */
      if (oi.length) offc = '<section class="cd lv-card" style="margin-bottom:12px"><details' + (oi.length ? ' open' : '') + '><summary><b>Turned off for every booking (' + oi.length + ')</b> <span class="mu lv-small">steps set to “Never send this step”. They are skipped on every trip until turned back on.</span></summary>' +
        tbl(['Email set', 'Step', ''], oi.map(function (x) { return '<tr><td>' + e(x.folder || '—') + '</td><td>' + e(x.name) + (x.exists ? '' : ' <span class="mu lv-small">(no longer in the library)</span>') + '</td><td style="text-align:right"><button class="btn o s" onclick="lvStepOn(\'' + e(x.key) + '\')">Turn back on</button></td></tr>'; })) +
        '<div class="row" style="justify-content:flex-end;margin-top:8px"><button class="btn s" onclick=\'lvStepsAllOn(' + JSON.stringify(oi.map(function (x) { return x.key; })).replace(/'/g, '') + ')\'>Turn all back on</button></div></details></section>'; }
    return hd('Automations', right) + tabsBar + '<div class="lv-page lv-fill">' + offc + '<div class="row sp lv-sub">' + crumb + '<span class="mu lv-small">' + (cur || q ? items.length + ' automation' + (items.length === 1 ? '' : 's') : F.data.unfiled + ' not in a folder') + '</span></div>' + tiles + '<div class="lv-aurow">' + list + editor + '</div></div>';
  }
  var adapterAutomations = Pg.automations;
  Pg.automations = function () { var t = tb('au', ['Automations', 'Upcoming runs', 'Execution history', 'Templates']); return t === 'Automations' || !adapterAutomations ? automations() : adapterAutomations(); };
  Pg.libau = function () { S.tab.au = 'Automations'; setTimeout(function () { go('automations'); }, 0); return '<p class="mu">Opening…</p>'; };
  Pg.lvtpl = builder;

  /* ======================================================= EMAIL SETUP */
  /* Back office › Email setup: the agency's own hosting mailbox over SMTP (free). The password is stored encrypted and never sent back. */
  function mailSetup() {
    if (!can('staff.manage')) return hd('Email setup') + '<div class="lv-page"><section class="cd lv-card">' + emp('mail', 'Only owners and admins can change email settings', '') + '</section></div>';
    var tabs = '<div class="seg" role="tablist" aria-label="Email setup">' + [['out', 'Outgoing (SMTP)'], ['in', 'Inbound (IMAP)']].map(function (t) { return '<button role="tab" aria-selected="' + ((L.mailTab || 'out') === t[0]) + '" class="' + ((L.mailTab || 'out') === t[0] ? 'on' : '') + '" onclick="S.lv.mailTab=\'' + t[0] + '\';draw()">' + t[1] + '</button>'; }).join('') + '</div>';
    if (L.mailTab === 'in') return hd('Email setup', tabs, 'Bring client replies into LTI from your own mailbox') + imapSetup();
    var s = load('mail', '/settings/mail');
    return hd('Email setup', tabs, 'Send automation, client and password emails from your own mailbox') + view(s, function (m) {
      var st = m.configured ? '<span class="pl Confirmed">Set up</span>' : '<span class="pl Cancelled">Not set up</span>';
      var t = m.lastTest, last = t ? '<p class="lv-small ' + (t.ok ? 'lv-up' : 'lv-down') + '">' + (t.ok ? '✓ Last test accepted by the mail server' : '✗ Last test failed: ' + e(t.message)) + ' · ' + e(t.to) + ' · ' + e(t.at) + '</p>' : '<p class="lv-small mu">No test sent yet.</p>';
      var f = function (id, label, v, extra, hint) { return '<div><label for="' + id + '">' + label + '</label><input id="' + id + '" value="' + e(v) + '" ' + (extra || '') + '>' + (hint ? '<p class="lv-small mu">' + hint + '</p>' : '') + '</div>'; };
      var form = '<section class="cd lv-card lv-mail"><div class="row sp"><h2 class="lv-h2">Outgoing mail (SMTP)</h2>' + st + '</div>' +
        (m.source === 'config' ? '<p class="lv-small mu">Currently read from the server configuration file. Saving here takes over from it.</p>' : '') +
        (m.passwordUnreadable ? '<div class="err" role="alert">The saved password can no longer be read (the server configuration changed). Enter it again and save.</div>' : '') +
        '<div class="lv-preset"><span class="lv-small mu">Quick setup:</span><button type="button" class="btn o s" onclick="lvMailPreset(\'brevo\')">Brevo (recommended)</button><button type="button" class="btn o s" onclick="lvMailPreset(\'netsol\')">Network Solutions mailbox</button></div><p class="lv-small mu" id="msPresetHint">' + (/brevo/i.test(m.host || '') ? 'Sending through Brevo.' : 'Brevo is free for up to 300 emails a day and is built for automated email, so messages reach the inbox more reliably.') + '</p>' +
        '<label class="lv-check"><input type="checkbox" id="msOn"' + (m.enabled || !m.host ? ' checked' : '') + '> Send emails from this mailbox</label>' +
        '<div class="lv-2col">' + f('msHost', 'Mail server (SMTP host)', m.host, 'placeholder="smtp-relay.brevo.com" autocomplete="off" spellcheck="false"', 'In your hosting panel under Email › mailbox settings.') +
        '<div class="lv-2col"><div><label for="msPort">Port</label><input id="msPort" inputmode="numeric" value="' + e(m.port || 587) + '"></div><div><label for="msEnc">Security</label><select id="msEnc">' +
        [['tls', 'TLS (587)'], ['ssl', 'SSL (465)'], ['none', 'None']].map(function (o) { return '<option value="' + o[0] + '"' + (m.encryption === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></div></div></div>' +
        '<div class="lv-2col">' + f('msUser', 'Username', m.username, 'placeholder="chloe@traveladvisor.pro" autocomplete="off" spellcheck="false"', 'Usually the full mailbox address.') +
        f('msPass', 'Password', '', 'type="password" autocomplete="new-password" placeholder="' + (m.passwordSet ? '•••••••• saved — leave empty to keep' : 'Mailbox password') + '"', 'Stored encrypted. Never shown again.') + '</div>' +
        '<div class="lv-2col">' + f('msFrom', 'Send from (address)', m.fromEmail, 'placeholder="chloe@traveladvisor.pro" spellcheck="false"') + f('msName', 'Sender name', m.fromName, 'maxlength="120"') + '</div>' +
        f('msReply', 'Replies go to (optional)', m.replyTo, 'placeholder="Leave empty to use the send-from address" spellcheck="false"') +
        '<div class="err" id="msErr" role="alert"></div><div class="row" style="justify-content:flex-end;margin-top:10px"><button class="btn g1" onclick="lvMailSave(this)">Save settings</button></div></section>';
      var side = '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">Send a test email</h2><label for="msTo">Send to</label><input id="msTo" value="' + e((W.__LTI_USER && W.__LTI_USER.email) || '') + '" spellcheck="false">' +
        '<div class="row" style="justify-content:flex-end;margin-top:8px"><button class="btn o" onclick="lvMailTest(this)"' + (m.configured ? '' : ' disabled title="Save the settings first"') + '>Send test</button></div>' + last + '</section>' +
        '<section class="cd lv-card"><h2 class="lv-h2">So emails reach the inbox</h2><p class="lv-small">Add these in your domain’s DNS settings (all free):</p><ol class="lv-small lv-dns">' +
        '<li><b>SPF</b>: a TXT record on your domain that includes your host’s mail servers. Your host’s help page gives the exact value.</li>' +
        '<li><b>DKIM</b>: switch it on in the hosting email panel and publish the TXT record it shows.</li>' +
        '<li><b>DMARC</b>: TXT record on <code>_dmarc</code> with <code>v=DMARC1; p=none</code> to start.</li></ol>' +
        '<p class="lv-small mu">Then send a test and check it arrived in the inbox, not spam. Keep automations switched off until email templates are reviewed.</p></section></div>';
      return '<div class="lv-page lv-fill"><div class="lv-mailrow">' + form + side + '</div></div>';
    });
  }
  /* Inbound email (IMAP, 1.6.0 backend): replies from clients are logged on their contact and trip. Free with the hosting mailbox. */
  function imapSetup() {
    var s = load('imap', '/settings/imap');
    return view(s, function (m) { var last = m.lastRun;
      var f = function (id, label, v, extra, hint) { return '<div><label for="' + id + '">' + label + '</label><input id="' + id + '" value="' + e(v) + '" ' + (extra || '') + '>' + (hint ? '<p class="lv-small mu">' + hint + '</p>' : '') + '</div>'; };
      return '<div class="lv-page lv-fill"><div class="lv-mailrow"><section class="cd lv-card lv-mail"><div class="row sp"><h2 class="lv-h2">Inbound email (IMAP)</h2>' + (m.enabled ? '<span class="pl Confirmed">On</span>' : '<span class="pl Draft">Off</span>') + '</div>' +
        '<label class="lv-check"><input type="checkbox" id="imOn"' + (m.enabled || !m.host ? ' checked' : '') + '> Check this mailbox for client replies every 5 minutes</label>' +
        '<div class="lv-2col">' + f('imHost', 'Mail server (IMAP host)', m.host, 'placeholder="netsol-imap-oxcs.hostingplatform.com" spellcheck="false"', 'Same mailbox as outgoing email, usually.') +
        '<div class="lv-2col"><div><label for="imPort">Port</label><input id="imPort" inputmode="numeric" value="' + e(m.port || 993) + '"></div><div><label for="imEnc">Security</label><select id="imEnc">' + [['ssl', 'SSL (993)'], ['starttls', 'STARTTLS (143)'], ['none', 'None']].map(function (o) { return '<option value="' + o[0] + '"' + (m.encryption === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></div></div></div>' +
        '<div class="lv-2col">' + f('imUser', 'Username', m.username, 'placeholder="chloe@traveladvisor.pro" spellcheck="false"') + f('imPass', 'Password', '', 'type="password" autocomplete="new-password" placeholder="' + (m.passwordSet ? '•••••••• saved — leave empty to keep' : 'Mailbox password') + '"', 'Stored encrypted.') + '</div>' +
        '<div class="err" id="imErr" role="alert"></div><div class="row" style="justify-content:flex-end;margin-top:10px;gap:8px"><button class="btn o" onclick="lvImapTest(this)"' + (m.host ? '' : ' disabled') + '>Test connection</button><button class="btn g1" onclick="lvImapSave(this)">Save settings</button></div></section>' +
        '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">How it works</h2><ol class="lv-small lv-dns"><li>Every 5 minutes LTI looks at new messages in the inbox. It never deletes, moves or marks them as read.</li><li>It keeps only mail for LTI: planningourcruise.com inquiries, mail from or to a traveladvisor.pro address, and Viking mail. Everything else, including personal mail and newsletters, is left alone and not saved.</li><li><b>planningourcruise.com inquiries</b> (Send an Inquiry and Talk to a Cruise Expert) become a new lead contact with the inquiry in their notes, a reply task for you and a bell alert, even if you already opened the email.</li><li>Needs IMAP on your hosting plan (most include it). Uses the same cron job as the scheduler.</li></ol>' +
        '<p class="lv-small ' + (last && last.error ? 'lv-down' : 'mu') + '">' + (last ? 'Last check: ' + e(last.at || '') + (last.error ? ' · ' + e(last.error) : ' · ' + e(last.fetched || 0) + ' new message(s), ' + e(last.matched || 0) + ' matched to contacts' + (last.inquiries ? ', ' + e(last.inquiries) + ' planningourcruise inquir' + (last.inquiries === 1 ? 'y' : 'ies') : '')) : 'Not checked yet.') + '</p></section></div></div></div>'; });
  }
  W.lvImapSave = function (b) { var er = document.getElementById('imErr'); er.textContent = ''; b.disabled = true; b.classList.add('busy');
    var body = { enabled: document.getElementById('imOn').checked, host: mval('imHost'), port: Number(mval('imPort')) || 0, encryption: mval('imEnc'), username: mval('imUser') }; var pw = document.getElementById('imPass').value; if (pw) body.password = pw;
    api('PUT', '/settings/imap', body).then(function (d) { store.imap = { path: '/settings/imap', data: d, at: Date.now() }; toast(body.enabled ? 'Inbound email saved' : 'Inbound email switched off'); draw(); }).catch(function (x) { er.textContent = errText(x); }).then(function () { b.disabled = false; b.classList.remove('busy'); }); };
  W.lvImapTest = function (b) { b.disabled = true; b.classList.add('busy'); api('POST', '/settings/imap/test', {}).then(function (r) { toast(r.ok ? r.message : 'Could not connect: ' + r.message); }).catch(function (x) { toast(errText(x)); }).then(function () { b.disabled = false; b.classList.remove('busy'); }); };

  /* Calendar sync (Google / Outlook, 1.6.0 backend): trip dates and task due dates appear in one agency calendar.
   * Free: the agency creates its own OAuth app (Google Cloud Console or Microsoft Entra), pastes its Client ID and secret here, then clicks Connect. */
  function calSetup() {
    if (!can('staff.manage')) return hd('Calendar sync') + '<div class="lv-page"><section class="cd lv-card">' + emp('cal', 'Only owners and admins can connect a calendar', '') + '</section></div>';
    var s = load('cal', '/settings/calendar', 30000);
    return hd('Calendar sync', '', 'Trip dates and task due dates in your Google or Outlook calendar') + view(s, function (c) { var prov = L.calProv || c.provider || 'google', ls = c.lastSync;
      var steps = prov === 'outlook'
        ? ['Go to entra.microsoft.com › App registrations › New registration (any name, “Accounts in any organizational directory and personal Microsoft accounts”).', 'Under Redirect URI choose Web and paste the address shown on the right.', 'Certificates & secrets › New client secret: copy the Value. Overview: copy the Application (client) ID.', 'Paste both here, Save, then Connect and sign in with the calendar account.']
        : ['Go to console.cloud.google.com › create a project › APIs & Services › enable “Google Calendar API”.', 'OAuth consent screen: External, add your own email as a test user (no review needed for your own account).', 'Credentials › Create credentials › OAuth client ID › Web application. Add the redirect address shown on the right.', 'Copy the Client ID and Client secret, paste them here, Save, then Connect and sign in with the calendar account.'];
      return '<div class="lv-page lv-fill"><div class="lv-mailrow"><section class="cd lv-card lv-mail"><div class="row sp"><h2 class="lv-h2">Connection</h2>' + (c.connected ? '<span class="pl Confirmed">Connected' + (c.accountEmail ? ' · ' + e(c.accountEmail) : '') + '</span>' : '<span class="pl Draft">Not connected</span>') + '</div>' +
        '<label for="cpProv">Calendar</label><select id="cpProv" onchange="S.lv.calProv=this.value;draw()">' + [['google', 'Google Calendar'], ['outlook', 'Outlook / Microsoft 365']].map(function (o) { return '<option value="' + o[0] + '"' + ((L.calProv || prov) === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>' +
        '<div class="lv-2col"><div><label for="cpId">Client ID</label><input id="cpId" spellcheck="false" placeholder="' + (c.clientIdSet ? 'saved — leave empty to keep' : 'From your OAuth app') + '"></div><div><label for="cpSec">Client secret</label><input id="cpSec" type="password" autocomplete="new-password" placeholder="' + (c.clientSecretSet ? '•••••••• saved — leave empty to keep' : 'From your OAuth app') + '"></div></div>' +
        '<div class="err" id="cpErr" role="alert"></div><div class="row" style="justify-content:flex-end;gap:8px;margin-top:10px">' + (c.connected ? '<button class="btn o" onclick="lvCalDisconnect(this)">Disconnect</button>' : '') + '<button class="btn o" onclick="lvCalSave(this)">Save</button>' +
        '<a class="btn g1' + (c.clientIdSet && c.clientSecretSet ? '' : ' disabled') + '" ' + (c.clientIdSet && c.clientSecretSet ? 'href="./api/integrations/calendar/connect"' : 'aria-disabled="true" title="Save the Client ID and secret first"') + '>' + (c.connected ? 'Reconnect' : 'Connect') + '</a></div>' +
        '<p class="lv-small ' + (ls && ls.error ? 'lv-down' : 'mu') + '">' + (ls ? 'Last sync: ' + e(ls.at || '') + (ls.error ? ' · ' + e(ls.error) : ls.calls !== undefined ? ' · ' + e(ls.calls) + ' calendar update(s)' : '') : c.connected ? 'First sync runs within 5 minutes (cron job).' : '') + '</p></section>' +
        '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">Set it up (free, about 10 minutes)</h2><ol class="lv-small lv-dns">' + steps.map(function (t) { return '<li>' + e(t) + '</li>'; }).join('') + '</ol><label>Redirect address</label><input readonly value="' + e(c.redirectUri) + '" onclick="this.select()"></section></div></div></div>'; });
  }
  W.lvCalSave = function (b) { var er = document.getElementById('cpErr'); er.textContent = ''; b.disabled = true; var body = { provider: mval('cpProv'), clientId: mval('cpId') || undefined, clientSecret: mval('cpSec') };
    if (!body.clientId) { var cur = store.cal && store.cal.data; if (cur && cur.clientIdSet && cur.provider === body.provider) { er.textContent = 'Enter the Client ID again to change settings.'; b.disabled = false; return; } }
    api('PUT', '/settings/calendar/app', body).then(function (d) { store.cal = { path: '/settings/calendar', data: d, at: Date.now() }; toast('Saved. Now click Connect.'); draw(); }).catch(function (x) { er.textContent = errText(x); }).then(function () { b.disabled = false; }); };
  W.lvCalDisconnect = function (b) { b.disabled = true; api('POST', '/settings/calendar/disconnect', {}).then(function (d) { store.cal = { path: '/settings/calendar', data: d, at: Date.now() }; toast('Calendar disconnected'); draw(); }).catch(function (x) { toast(errText(x)); b.disabled = false; }); };
  Pg.calsync = calSetup;
  function mval(id) { var x = document.getElementById(id); return x ? x.value.trim() : ''; }
  W.lvMailSave = function (b) {
    var er = document.getElementById('msErr'); er.textContent = ''; b.disabled = true; b.classList.add('busy');
    var on = document.getElementById('msOn').checked;
    var body = { enabled: on, host: mval('msHost'), port: Number(mval('msPort')) || 0, encryption: mval('msEnc'), username: mval('msUser'), fromEmail: mval('msFrom'), fromName: mval('msName'), replyTo: mval('msReply') };
    var pw = document.getElementById('msPass').value; if (pw) body.password = pw;
    api('PUT', '/settings/mail', body).then(function (d) { store.mail = { path: '/settings/mail', data: d, at: Date.now() }; toast(on ? 'Email settings saved' : 'Email sending switched off'); draw(); })
      .catch(function (x) { er.textContent = errText(x); }).then(function () { b.disabled = false; b.classList.remove('busy'); });
  };
  W.lvMailTest = function (b) {
    b.disabled = true; b.classList.add('busy');
    api('POST', '/settings/mail/test', { to: mval('msTo') }).then(function (r) { toast(r.ok ? 'Test accepted by the mail server — check the inbox' : 'Test failed: ' + r.message); drop('mail'); draw(); })
      .catch(function (x) { toast(errText(x)); b.disabled = false; b.classList.remove('busy'); });
  };
  Pg.mailsetup = mailSetup;
  (function () { var bo = N.find(function (n) { return n[0] === 'bo'; }); if (!bo) return; var g = bo[3].find(function (x) { return x[0] === 'Settings'; }); if (!g) return;
    if (!g[1].some(function (i) { return i[0] === 'mailsetup'; })) { var at = g[1].findIndex(function (i) { return i[0] === 'integ'; }); g[1].splice(at < 0 ? g[1].length : at + 1, 0, ['mailsetup', 'Email setup']); }
    if (!g[1].some(function (i) { return i[0] === 'calsync'; })) { var at2 = g[1].findIndex(function (i) { return i[0] === 'mailsetup'; }); g[1].splice(at2 + 1, 0, ['calsync', 'Calendar sync']); }
    if (typeof ICN !== 'undefined') { if (!ICN.mailsetup) ICN.mailsetup = 'mail'; ICN.calsync = 'cal'; } })();

  var VikingParse = (function () {
  'use strict';
  var MON = { JAN: 1, FEB: 2, MAR: 3, APR: 4, MAY: 5, JUN: 6, JUL: 7, AUG: 8, SEP: 9, OCT: 10, NOV: 11, DEC: 12 };
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  /* 24-Nov-28 · 10OCT2026 · NOV 24, 2028 → 2028-11-24 */
  function date(s) {
    s = String(s || '').trim().toUpperCase().replace(/\s*-\s*/g, '-').replace(/\s+/g, ' '); var m;
    if ((m = /^(\d{1,2})-([A-Z]{3})-(\d{2,4})$/.exec(s))) return (m[3].length === 2 ? '20' + m[3] : m[3]) + '-' + pad(MON[m[2]]) + '-' + pad(+m[1]);
    if ((m = /^(\d{1,2})([A-Z]{3})(\d{4})$/.exec(s))) return m[3] + '-' + pad(MON[m[2]]) + '-' + pad(+m[1]);
    if ((m = /^([A-Z]{3})\s+(\d{1,2}),\s*(\d{4})$/.exec(s))) return m[3] + '-' + pad(MON[m[1]]) + '-' + pad(+m[2]);
    return null;
  }
  function parseMoney(s) { s = String(s || '').replace(/[$,\s]/g, ''); var neg = /^\(.*\)$/.test(s); s = s.replace(/[()]/g, ''); if (!/^-?\d+(\.\d+)?$/.test(s)) return null; var n = parseFloat(s); return neg ? -n : n; }
  function masked(s) { return !s || /data on file|\*\*\*/i.test(s); }
  function title(s) { return String(s || '').toLowerCase().replace(/(^|[\s'’-])([a-z])/g, function (a, b, c) { return b + c.toUpperCase(); }).replace(/\bMc([a-z])/g, function (a, c) { return 'Mc' + c.toUpperCase(); }); }
  function phone(s) { var d = String(s || '').replace(/[^\d+]/g, ''); if (!d) return ''; if (d.charAt(0) !== '+') { d = d.replace(/\D/g, ''); if (d.length === 10) d = '+1' + d; else if (d.length === 11 && d.charAt(0) === '1') d = '+' + d; } return d; }

  /* Items on one page, near a point. */
  function onPage(items, p) { return items.filter(function (i) { return i.p === p; }); }
  function find(items, re, from) { for (var k = 0; k < items.length; k++) if (re.test(items[k].s.trim()) && (!from || items[k].p >= from)) return items[k]; return null; }
  /* The value printed to the right of a label on the same line (stops at the next label). */
  function right(items, lab, maxGap) {
    if (!lab) return null; var best = null;
    items.forEach(function (i) {
      if (i === lab || i.p !== lab.p || Math.abs(i.y - lab.y) > 4 || i.x < lab.x + lab.w - 1 || i.x - (lab.x + lab.w) > (maxGap || 240)) return;
      if (/:\s*$/.test(i.s.trim()) && i.s.trim().length > 2) return; // another label
      if (!best || i.x < best.x) best = i;
    });
    return best;
  }
  /* 1.11.22: a label split into two words by a PDF editor ("Booking" + "Number:") is matched as one label. */
  function findLabel(items, re) { var hit = find(items, re); if (hit) return hit;
    for (var k = 0; k < items.length; k++) { var i = items[k], t = i.s.trim(); if (!t || /:\s*$/.test(t)) continue;
      for (var m = 0; m < items.length; m++) { var j = items[m]; if (j === i || j.p !== i.p || Math.abs(j.y - i.y) > 1.5) continue; var gap = j.x - (i.x + i.w); if (gap < -1 || gap > 12) continue;
        var two = t + ' ' + j.s.trim(); if (re.test(two)) return { s: two, x: i.x, y: i.y, w: j.x + j.w - i.x, p: i.p, h: i.h }; } }
    return null; }
  function labelled(items, re, maxGap) { var v = right(items, findLabel(items, re), maxGap); return v ? v.s.trim() : ''; }
  /* Lines: items grouped by page and y. */
  function lines(items) {
    var sorted = items.slice().sort(function (a, b) { return a.p - b.p || b.y - a.y || a.x - b.x; }), out = [];
    sorted.forEach(function (i) { var l = out[out.length - 1]; if (l && l.p === i.p && Math.abs(l.y - i.y) <= 3) l.items.push(i); else out.push({ p: i.p, y: i.y, items: [i] }); });
    out.forEach(function (l) { l.items.sort(function (a, b) { return a.x - b.x; }); l.text = l.items.map(function (i) { return i.s.trim(); }).join(' '); });
    return out;
  }
  var TITLE = /^(MR|MRS|MS|MISS|DR|MSTR|REV|PROF)\.?\s+[A-Z0-9][A-Z0-9'’ .-]*[A-Z][A-Z0-9'’ .-]*$/;
  function nameCase(s) { return title(s).replace(/^(\d+)([a-z])/, function (a, d, c) { return d + c.toUpperCase(); }); }
  function splitName(full) {
    var w = full.trim().split(/\s+/), t = TITLE.test(full.trim()) ? title(w.shift().replace('.', '')) : '';
    var last = w.length > 1 ? w.pop() : ''; return { title: t, first: nameCase(w.shift() || ''), middle: nameCase(w.join(' ')), last: nameCase(last) };
  }

  function statement(items) {
    var p1 = onPage(items, 1), r = { type: 'statement', warnings: [] };
    r.bookingNumber = labelled(p1, /^Booking Number:?$/);
    r.issueDate = date(labelled(p1, /^Invoice Issue Date:?$/));
    r.ship = labelled(p1, /^Ship:?$/);
    r.cruiseId = labelled(p1, /^Cruise ID:?$/);
    r.cruiseName = labelled(p1, /^Cruise Name:?$/);
    var em = find(p1, /^Embarkation Date:?$/), dm = find(p1, /^Disembarkation Date:?$/), ev = right(p1, em), dv = right(p1, dm);
    r.embarkDate = ev ? date(ev.s) : null; r.embarkPort = ev ? ((right(p1, ev, 120) || {}).s || '').trim() : '';
    r.disembarkDate = dv ? date(dv.s) : null; r.disembarkPort = dv ? ((right(p1, dv, 120) || {}).s || '').trim() : '';
    r.nights = parseInt(labelled(p1, /^Cruise Nights:?$/), 10) || null;
    r.category = labelled(p1, /^Category:?$/);
    r.stateroom = labelled(p1, /^Suite\/Stateroom:?$/);
    r.guestCount = parseInt(labelled(p1, /^Number of Guests:?$/), 10) || null;
    r.status = labelled(p1, /^Status:?$/);
    r.bookingDate = date(labelled(p1, /^Booking Date:?$/));
    r.deposit = parseMoney(labelled(p1, /^Deposit Amount:?$/));
    r.finalPaymentDate = date(labelled(p1, /^Final Payment Date:?$/));
    r.currency = labelled(p1, /^Currency$/, 80) || 'USD';
    var to = find(p1, /^To:?$/); r.to = to ? ((right(p1, to) || {}).s || '').trim() : '';
    r.attention = labelled(p1, /^Attention:?$/); r.attentionEmail = labelled(p1, /^Email:?$/).toLowerCase(); r.attentionPhone = labelled(p1, /^Phone:?$/);
    // Guests: name lines in capitals with a title, one column per guest; money in the same column below the name.
    var names = p1.filter(function (i) { return TITLE.test(i.s.trim()); }).sort(function (a, b) { return b.y - a.y || a.x - b.x; });
    r.guests = names.map(function (n) { var g = splitName(n.s); g.full = n.s.trim(); g._x = n.x; g._y = n.y; return g; });
    /* 1.11.57: two guests who would look the same ("Mr Test Anna Testrosa", "Mrs Test Maria Testrosa" → both "Test Testrosa") keep their middle name in the first name */
    r.guests.forEach(function (g) { var same = r.guests.filter(function (h) { return h !== g && (h.first || '').toLowerCase() === (g.first || '').toLowerCase() && (h.last || '').toLowerCase() === (g.last || '').toLowerCase(); });
      if (same.length && g.middle) g.firstShown = g.first + ' ' + g.middle; });
    r.guests.forEach(function (g) { if (g.firstShown) { g.first = g.firstShown; delete g.firstShown; } });
    function inColumn(i, g) { var mine = null; r.guests.forEach(function (h) { if (i.x >= h._x - 8 && i.y < h._y && (!mine || h._y < mine._y || (h._y === mine._y && h._x > mine._x))) if (i.x >= h._x - 8) mine = h; }); return mine === g; }
    r.guests.forEach(function (g) {
      /* 1.11.17: amounts on the label's line, in this guest's column, left to right. Client copies show one amount; agency copies show
       * amount · rate % · commission, so the first amount is the fare and the last one (when there are two) the commission. */
      function row(re) { var lab = p1.filter(function (i) { return re.test(i.s.trim()) && inColumn(i, g); })[0]; if (!lab) return null;
        var on = p1.filter(function (i) { return i !== lab && Math.abs(i.y - lab.y) <= 4 && i.x > lab.x + lab.w - 1 && inColumn(i, g); }).sort(function (a, b) { return a.x - b.x; });
        return { y: lab.y, money: on.filter(function (i) { return parseMoney(i.s) !== null && /\d/.test(i.s); }).map(function (i) { return parseMoney(i.s); }), pct: on.map(function (i) { var m = /^(\d{1,2}(?:\.\d+)?)\s*%$/.exec(i.s.trim()); return m ? parseFloat(m[1]) : null; }).filter(function (x) { return x !== null; }) }; }
      function amt(re) { var x = row(re); return x && x.money.length ? x.money[0] : null; }
      g.cruiseFare = amt(/^Cruise Fare(\s+[A-Z]{2,5}\d{4,8})?(\s+[A-Z]{3})?$/);
      var ct = row(/^(Adjusted\s+|[A-Z]{2,5}\d{4,8}\s+)?Cruise Fare Total$/), at = row(/^Adjusted Air Total$/), gt = row(/^Grand Total$/);
      g.cruiseTotal = ct && ct.money.length ? ct.money[0] : null; g.airTotal = at && at.money.length ? at.money[0] : null; g.total = gt && gt.money.length ? gt.money[0] : null;
      g.commission = gt && gt.money.length > 1 ? gt.money[gt.money.length - 1] : null;
      g.rates = {}; if (ct && ct.pct.length) g.rates.cruise = ct.pct[0]; if (at && at.pct.length) g.rates.air = at.pct[0];
      var addPct = p1.filter(function (i) { return inColumn(i, g) && /^\d{1,2}(\.\d+)?\s*%$/.test(i.s.trim()) && (!ct || Math.abs(i.y - ct.y) > 4) && (!at || Math.abs(i.y - at.y) > 4); }).map(function (i) { return parseFloat(i.s); });
      if (addPct.length) g.rates['add-ons'] = Math.max.apply(null, addPct); // extensions and other add-ons (Prague Extension 12%)
      var tx = row(/^(Government\s+)?(Taxes|Port Charges|Taxes,? Fees|Taxes (&|and) (Fees|Port Charges)|Port Charges (&|and) Taxes)\b/i); g.taxes = tx && tx.money.length ? tx.money[0] : null;
      var gif = p1.filter(function (i) { return /^Guest Information Form received:?$/.test(i.s.trim()) && inColumn(i, g); })[0]; g.gifReceived = gif ? /^Y/i.test(((right(p1, gif, 60) || {}).s || '').trim()) : null;
    });
    // 1.11.27: hotel stays and extensions listed under Additional Items (the 124-day recap shows the hotel line only when there is one)
    r.addOns = p1.map(function (i) { return i.s.trim(); }).filter(function (t, k, all) { return /\b(hotel|extension|stay)\b/i.test(t) && !/^Additional|Total$|^Reservations/i.test(t) && t.length <= 80 && all.indexOf(t) === k; }).slice(0, 6);
    // 1.11.45: travel protection per guest, in the guest's column ("Travel Protection has been declined." or a TripMate / insurance charge)
    r.guests.forEach(function (g) {
      var dec = p1.filter(function (i) { return /Travel Protection has been declined|declined (Viking )?(TripMate|travel protection)/i.test(i.s) && inColumn(i, g); })[0];
      var buy = p1.filter(function (i) { return /TripMate|Travel Protection|Travel Insurance/i.test(i.s) && !/declin|not (yet )?protected|by purchasing|^Your Travel Protection Plan/i.test(i.s) && i.s.length < 80 && inColumn(i, g); })
        .map(function (i) { var m = p1.filter(function (j) { return j !== i && Math.abs(j.y - i.y) <= 4 && j.x > i.x && inColumn(j, g) && parseMoney(j.s) !== null && /\d/.test(j.s); }).sort(function (a, b) { return a.x - b.x; })[0]; return m ? parseMoney(m.s) : null; })
        .filter(function (v) { return v !== null && v > 0; });
      g.protection = buy.length ? { status: 'bought', amount: buy[0] } : dec ? { status: 'declined', amount: null } : null;
      g.fareCodes = p1.filter(function (i) { return inColumn(i, g) && /^([A-Z]{2,5}\d{2,4}|Booking)\s+Discount$/.test(i.s.trim()); }).map(function (i) { return i.s.trim(); });
    });
    r.guests.forEach(function (g) { delete g._x; delete g._y; });
    // Totals (page 1 or 2).
    var all = lines(items), tot = null, paid = null, comm = null, hdr = null, gross = null, disc = null;
    all.forEach(function (l) {
      var money = l.items.filter(function (i) { return parseMoney(i.s) !== null && /\d/.test(i.s); });
      if (/\bAmount\b/.test(l.text) && /\bCommission\b/.test(l.text) && !/%/.test(l.text)) hdr = l; // "Amount  Commission  Gift Commission"
      if (tot === null && /^Total\b/.test(l.text) && !/Payments|Grand/i.test(l.text) && money.length) {
        tot = parseMoney(money[0].s);
        var hc = hdr && hdr.p === l.p ? hdr.items.filter(function (i) { return /^Commission$/i.test(i.s.trim()); })[0] : null;
        if (hc && money.length > 1) { var mid = hc.x + hc.w / 2; comm = parseMoney(money.slice(1).sort(function (a, b) { return Math.abs(a.x + a.w / 2 - mid) - Math.abs(b.x + b.w / 2 - mid); })[0].s); }
      }
      if (paid === null && /^Total Payments\b/i.test(l.text) && money.length) paid = parseMoney(money[money.length - 1].s);
      // 1.11.41: "Gross Total" (before the eCheck/ACH discount) and the discount line itself ("E-Check Discount $ (233.92)")
      if (gross === null && /^Gross Total\b/i.test(l.text) && money.length) gross = parseMoney(money[0].s);
      if (disc === null && /\b(e-?check|ACH)\b.*\bdiscount\b/i.test(l.text) && !/%/.test(l.text)) { var dm = /\(?\s*\$?\s*\(?\s*([\d,]+\.\d{2})\s*\)?\s*$/.exec(l.text); if (dm) disc = parseFloat(dm[1].replace(/,/g, '')); }
    });
    function gsum(k) { var s = 0, ok = r.guests.length > 0; r.guests.forEach(function (g) { if (g[k] === null || g[k] === undefined) ok = false; else s += g[k]; }); return ok ? Math.round(s * 100) / 100 : null; }
    var gTot = gsum('total'), gCom = gsum('commission'); r.uncertain = [];
    // 1.11.41: the guests' grand totals add up to the GROSS total; the statement's Total is after Viking's eCheck/ACH discount, so both match
    var gOk = gTot !== null && ((gross !== null && Math.abs(gross - gTot) <= 0.05) || (disc !== null && tot !== null && Math.abs(tot + disc - gTot) <= 0.05));
    if (tot === null) tot = gTot; else if (gTot !== null && Math.abs(tot - gTot) > 0.05 && !gOk) r.uncertain.push('total');
    r.grossTotal = gross; r.achDiscount = disc;
    if (comm === null) comm = gCom; else if (gCom !== null && Math.abs(comm - gCom) > 0.05) r.uncertain.push('commission');
    r.total = tot; r.paid = paid; r.balance = tot !== null && paid !== null ? Math.round((tot - paid) * 100) / 100 : null; r.commission = comm;
    r.taxes = r.guests.some(function (g) { return g.taxes !== null; }) ? gsum('taxes') : null;
    var rates = {}; r.guests.forEach(function (g) { for (var k in g.rates) rates[k] = g.rates[k]; }); r.commissionRates = rates;
    // Day-by-day itinerary: "FRI  NOV 24, 2028  Embark In Basel on Viking Eir".
    r.itinerary = []; var cur = null;
    all.forEach(function (l) {
      var m = /^(MON|TUE|WED|THU|FRI|SAT|SUN)\s+([A-Z]{3}\s+\d{1,2},\s*\d{4})\s+(.+)$/.exec(l.text);
      if (m) { cur = { date: date(m[2]), text: m[3].trim() }; r.itinerary.push(cur); return; }
      if (cur && l.items[0].x > 150 && l.items[0].x < 260 && !/^(Page|Embarkation Time|Promotions)/.test(l.text) && l.p === (r.itinerary._p || l.p) && l.items.length === 1 && /stateroom|suite|veranda|cabin/i.test(l.text)) cur.detail = l.text;
      /* 1.11.58: the hotel under an extension day ("Hotel Les Trois Rois - 2 Nights") is kept with that day */
      else if (cur && l.items[0].x > 150 && !/^(Page|Embarkation Time|Promotions)/.test(l.text) && /\bextension\b|\bhotel\b/i.test(cur.text + ' ' + l.text) && /^(.+?\s+[-–]\s+\d{1,2}\s+Nights?|\d{1,2}\s+Nights?\s+.+?\s+[-–]\s+.+)$/i.test(l.text) && l.text.length <= 120) cur.detail = cur.detail ? cur.detail + ' · ' + l.text : l.text;
    });
    /* 1.11.33: Viking travel protection (TripMate) per guest, the eCheck/ACH discount and a Viking shipboard credit with its promotion code. */
    r.protection = []; var inTp = false;
    all.forEach(function (l) { var t = l.text;
      // 1.11.36: the table ends at the vouchers header ("Guest  Insured Vouchers  Uninsured Vouchers"); voucher amounts are not purchases
      if (/Your Travel Protection Plan/i.test(t)) inTp = true; else if (/Insured Vouchers|Uninsured Vouchers|^Shipboard credits on this booking/i.test(t)) inTp = false;
      var g = /^Guest\s*(\d+):\s*(.+?)\s+(Declined|Purchased|Accepted|Added|Yes|No|\d{1,2}-[A-Z]{3}-\d{2,4})(\s|$)/i.exec(t);
      if (inTp && g) r.protection.push({ guest: +g[1], name: g[2].trim(), status: g[3] }); });
    r.tripMate = r.protection.length ? (r.protection.some(function (x) { return !/^(Declined|No)$/i.test(x.status); }) ? 'bought' : 'declined') : (all.some(function (l) { return /TripMate/i.test(l.text) && /(purchased|added|included|\$[\d,]+)/i.test(l.text) && !/declin|not (yet )?protected|by purchasing/i.test(l.text); }) ? 'bought' : null);
    var achL = all.filter(function (l) { return /\b(e-?check|ACH)\b/i.test(l.text) && /\d(\.\d+)?\s*%/.test(l.text); })[0]; r.achPct = achL ? parseFloat(/(\d{1,2}(?:\.\d+)?)\s*%/.exec(achL.text)[1]) : null;
    // 1.11.42: the % stays filled in ("Balance due if paid by E-Check/Check (2.0%)"); when only the amount is printed it is the discount over the Gross Total.
    // Viking already took the discount off the Total, so the server never takes it off a second time (achTaken).
    if (r.achPct === null && r.achDiscount && r.grossTotal) r.achPct = Math.round(r.achDiscount / r.grossTotal * 1000) / 10;
    var sbcL = all.filter(function (l) { return /shipboard credit/i.test(l.text) && /\$\s?[\d,]+/.test(l.text) && !/not included|if applicable/i.test(l.text); })[0];
    r.sbcViking = sbcL ? parseMoney((/\$\s?[\d,]+(?:\.\d{2})?/.exec(sbcL.text) || [''])[0]) : null;
    // 1.11.41: LTI FCV (Luxury Travel Institute Feature Cruise Venture) shipboard credit printed on the statement
    var fcvL = all.filter(function (l) { return /\bLTI\s*FCV\b|Feature Cruise Venture/i.test(l.text) && /\$?\s?[\d,]+(\.\d{2})?/.test(l.text.replace(/\bFCV\d*/gi, '')); })[0];
    r.sbcFcv = fcvL ? parseMoney(((/\$\s?[\d,]+(?:\.\d{2})?/.exec(fcvL.text) || /([\d,]+\.\d{2})/.exec(fcvL.text) || [''])[0])) : null;
    var codeL = all.filter(function (l) { return /promo(tion)?\s*code/i.test(l.text); })[0]; r.sbcCode = codeL ? ((/promo(?:tion)?\s*code:?\s*([A-Z0-9][A-Z0-9-]{2,})/i.exec(codeL.text) || [])[1] || '') : '';
    // 1.11.45: one scanner for every credit and promo line (also used for the Viking invoice), with where each value came from
    var cr = credits(items), docName = /Agency Statement/i.test(p1.map(function (i) { return i.s; }).join(' ')) ? 'agency statement' : 'guest statement'; r.src = {};
    ['sbcViking', 'sbcSilver', 'sbcLti', 'sbcOnboard', 'sbcFcv'].forEach(function (k) { if (cr[k] !== null) r[k] = cr[k]; if (r[k] !== null && r[k] !== undefined) r.src[k] = docName; });
    if (cr.sbcCode) { r.sbcCode = cr.sbcCode; r.sbcPromo = cr.sbcPromo; } if (r.sbcCode) r.src.sbcCode = docName;
    r.fareCodes = []; r.guests.forEach(function (g) { (g.fareCodes || []).forEach(function (c) { if (r.fareCodes.indexOf(c) < 0) r.fareCodes.push(c); }); });
    // the "Promotions" table (cruise · name · promotion code · description): e.g. "DN26-2  DN26- Promotion"
    var pi = all.findIndex(function (l) { return /^Promotions$/i.test(l.text.trim()); });
    if (pi >= 0) all.slice(pi + 1, pi + 6).forEach(function (l) { var c = l.items.map(function (i) { return i.s.trim(); }).filter(function (t) { return /^[A-Z]{2,5}\d{2,4}(-\d+)?$/.test(t) && t !== r.cruiseId; })[0];
      if (c) { var d = l.items.map(function (i) { return i.s.trim(); }).filter(function (t) { return /promotion|discount|offer|credit/i.test(t) && t !== c; })[0] || ''; var lab = c + (d ? ' (' + d.replace(/\s+USD$/, '') + ')' : ''); if (r.fareCodes.indexOf(lab) < 0) r.fareCodes.push(lab); } });
    var pg = r.guests.filter(function (g) { return g.protection; });
    r.tripMateGuests = r.guests.map(function (g) { return { name: g.full || (g.first + ' ' + g.last), status: g.protection ? g.protection.status : null, amount: g.protection ? g.protection.amount : null }; });
    if (pg.length) r.tripMate = pg.some(function (g) { return g.protection.status === 'bought'; }) ? 'bought' : 'declined';
    else if (!r.tripMate && r.protection.length) r.tripMateGuests = r.protection.map(function (x) { return { name: x.name, status: /^(Declined|No)$/i.test(x.status) ? 'declined' : 'bought', amount: null }; });
    if (r.tripMate) r.src.tripMate = docName; if (r.achPct !== null) r.src.achPct = docName;
    var et = all.filter(function (l) { return /^Embarkation Time:/.test(l.text); })[0]; r.embarkTime = et ? et.text.replace(/^Embarkation Time:\s*/, '') : '';
    var head = p1.map(function (i) { return i.s; }).join(' ');
    r.copy = /Agency Statement/i.test(head) ? 'agency' : /Guest Statement/i.test(head) ? 'client' : (/travel institute|travel advisor|travel/i.test(r.to) && r.attention ? 'agency' : 'client');
    r.missing = ['bookingNumber', 'ship', 'cruiseName', 'embarkDate', 'disembarkDate', 'stateroom', 'category', 'deposit', 'finalPaymentDate', 'total', 'paid'].filter(function (k) { return r[k] === null || r[k] === undefined || r[k] === ''; });
    if (r.copy === 'agency' && r.commission === null) r.missing.push('commission');
    r.cruiseType = cruiseType(r.ship, r.cruiseName);
    if (!r.bookingNumber) r.warnings.push('Booking number not found');
    if (!r.guests.length) r.warnings.push('No guest names found');
    if (!r.embarkDate) r.warnings.push('Embarkation date not found');
    return r;
  }
  /* Viking fleet → automation folder. Longships and the Mississippi / Nile / Mekong ships are river; Octantis and Polaris are expedition. */
  function cruiseType(ship, name) {
    var s = String(ship || '').toLowerCase().replace(/^viking\s+/, ''), n = String(name || '').toLowerCase();
    if (/octantis|polaris/.test(s) || /expedition|antarctic|arctic|great lakes|galapagos|kimberley/.test(n)) return 'EXPEDITIONS';
    var ocean = ['star', 'sea', 'sky', 'sun', 'orion', 'jupiter', 'venus', 'mars', 'neptune', 'saturn', 'vesta', 'polaris', 'octantis', 'sagittarius', 'capricorn', 'libra', 'aquarius', 'ocean'];
    if (ocean.indexOf(s) >= 0) return 'OCEANS';
    if (/rhine|danube|seine|douro|rh[oô]ne|elbe|moselle|main|mekong|nile|mississippi|river|longship|tulip|getaway|grand european|christmas markets|romantic danube|paris to the swiss/.test(n)) return 'RIVERS';
    if (s && ocean.indexOf(s) < 0) return 'RIVERS'; // every other Viking ship name (Eir, Gullveig, Hild …) is a longship
    return 'OCEANS';
  }

  function gif(items) {
    var r = { type: 'gif', warnings: [], guests: [] }, all = lines(items);
    var head = all.filter(function (l) { return /^Reservation\b/.test(l.text); })[0];
    if (head) {
      var t = head.text, m;
      if ((m = /Reservation\s+(\S+)/.exec(t))) r.bookingNumber = m[1];
      if ((m = /Suite\/Stateroom\s+(\S+)/.exec(t))) r.stateroom = m[1];
      if ((m = /Ship\s+(.+?)\s+Sail Date/.exec(t))) r.ship = title(m[1]);
      if ((m = /Sail Date\s+(\S+)/.exec(t))) r.embarkDate = date(m[1]);
    }
    var it = all.filter(function (l) { return /^Itinerary:/.test(l.text); })[0];
    if (it) { var parts = it.items.map(function (i) { return i.s.trim(); }), nm = parts.shift().replace(/^Itinerary:\s*/, ''); if (!nm) nm = parts.shift() || ''; r.cruiseName = nm;
      var rest = parts.join(' '), ports = rest.indexOf('/') >= 0 ? rest.split('/') : []; r.embarkPort = (ports[0] || '').trim(); r.disembarkPort = (ports.slice(1).join('/') || '').trim(); }
    // Guest columns start where the first-name values start (the GUEST 1 / GUEST 2 headings are centred, so they can't be used).
    var fr = all.filter(function (l) { return /^\*?First Name/i.test(l.text); })[0];
    if (!fr) { r.warnings.push('Guest columns not found'); return r; }
    var labEnd = fr.items[0].x + fr.items[0].w, cols = fr.items.filter(function (i) { return i.x > labEnd; }).map(function (i) { return i.x; });
    if (!cols.length) { r.warnings.push('Guest names not found'); return r; }
    var bound = cols.length > 1 ? cols[1] - 10 : 9999, labelMax = cols[0] - 3;
    var rows = [], emerg = false;
    all.forEach(function (l) {
      var lab = l.items.filter(function (i) { return i.x < labelMax; }).map(function (i) { return i.s.trim(); }).join(' ').replace(/^\*+/, '').trim(); if (!lab) return;
      var vals = [[], []]; l.items.forEach(function (i) { if (i.x >= labelMax) vals[i.x < bound ? 0 : 1].push(i.s.trim()); });
      if (/^EMERGENCY CONTACT NAME/i.test(lab)) emerg = true;
      rows.push({ lab: lab, v: vals.map(function (v) { return v.join(' ').trim(); }), emerg: emerg });
    });
    function val(re, k, inEmerg) { var row = rows.filter(function (x) { return re.test(x.lab) && !!x.emerg === !!inEmerg; })[0]; return row ? row.v[k] : ''; }
    for (var k = 0; k < cols.length; k++) {
      var tl = val(/^Title/, k), first = val(/^First Name/, k);
      if (!first) continue;
      var g = { title: title(tl.replace(/\s*\*?Gender.*$/i, '')), gender: (/(Male|Female)/i.exec(tl) || [])[1] || '', first: nameCase(first), middle: nameCase(val(/^Middle Name/, k)), last: nameCase(val(/^Last Name/, k)) };
      if (!g.gender) { var gr = rows.filter(function (x) { return /^Title/.test(x.lab); })[0]; if (gr) { var mm = gr.v[k].match(/Gender:?\s*(Male|Female)/i); if (mm) g.gender = title(mm[1]); } }
      g.title = title(String(g.title).split(' ')[0]);
      g.address = val(/^Street Address/, k); g.city = title(val(/^City/, k)); var sz = val(/^State\/Province/, k); var mz = /^([A-Z]{2}),?\s*([\w -]+?)\s+([A-Z]{2})$/.exec(sz);
      g.state = mz ? mz[1] : ''; g.zip = mz ? mz[2] : ''; g.country = mz ? mz[3] : ''; g.address = title(g.address);
      g.phone = phone(val(/^Primary Phone/, k)); g.mobile = phone(val(/^Mobile Phone/, k)); g.email = val(/^Email Address/, k).toLowerCase();
      var pc = val(/^Country of Passport Issue/, k), pe = val(/^Expiration Date/, k);
      g.passportCountry = masked(pc) ? '' : pc; g.passportExpiry = masked(pe) ? null : date(pe); var bd = val(/^(Birth ?Date|Date of Birth)/i, k); g.birthDate = !bd || masked(bd) ? null : date(bd);
      var en = val(/^EMERGENCY CONTACT NAME/i, k, true);
      g.emergency = en ? { name: title(en), relationship: title(val(/^Relationship/, k, true)), phone: phone(val(/^Primary Phone/, k, true)) } : null;
      var done = rows.filter(function (x) { return /^GIF data received and complete/i.test(x.lab); })[0]; g.gifComplete = done ? done.v[k] !== '' : null;
      r.guests.push(g);
    }
    r.cruiseType = cruiseType(r.ship, r.cruiseName);
    if (!r.bookingNumber) r.warnings.push('Reservation number not found');
    return r;
  }
  /* 1.11.45: credit and promo lines on any Viking PDF (statement, invoice). Each label is read with the amount printed to its right on the same
   * line, one per guest column, and the amounts are added up. Long sentences (terms and conditions) are ignored.
   * 1.11.62: sbcViking reads the amount PRINTED on the label line itself when there is one ("Shipboard Credit ($100.00)", "Shipboard Credit
   * $100.00"), so a row that also prints other columns (Eligible / Applied / Remaining, a balance) no longer takes the first amount to its
   * right; the amount to the right is used only when the label prints none. The "Silver beverage package and gratuities" line gets its own
   * field, sbcSilver, which stays null when the PDFs do not print that line (it is never filled from an LTI rule). */
  function credits(items) {
    var out = { sbcViking: null, sbcLti: null, sbcOnboard: null, sbcFcv: null, sbcSilver: null, sbcCode: '', sbcPromo: null };
    function amtRight(i) { var m = items.filter(function (j) { return j !== i && j.p === i.p && Math.abs(j.y - i.y) <= 4 && j.x >= i.x + i.w - 2 && j.x - (i.x + i.w) < 260 && parseMoney(j.s) !== null && /\d/.test(j.s); }).sort(function (a, b) { return a.x - b.x; })[0];
      if (m) return Math.abs(parseMoney(m.s)); var own = /\$\s?([\d,]+(?:\.\d{2})?)\s*$/.exec(i.s); return own ? parseMoney(own[1]) : null; }
    /* the amount printed inside the label text itself: "$500.00", "($100.00)", "$ 1,100.00", "Shipboard Credit $100.00" */
    function printed(i) { var m = /\$\s*\(?\s*([\d,]+(?:\.\d{2})?)/.exec(i.s); return m ? parseMoney(m[1]) : null; }
    /* 1.11.62: the printed amount wins; only a line that prints none falls back to the amount to its right */
    function amt(i) { var p = printed(i); return p !== null && p > 0 ? p : amtRight(i); }
    function add(k, v) { if (v === null || !(v > 0)) return; out[k] = Math.round(((out[k] || 0) + v) * 100) / 100; }
    items.forEach(function (i) { var t = i.s.trim(); if (!t || t.length > 90) return;
      if (/\bFCV\b|Feature Cruise Venture|future cruise voucher/i.test(t)) add('sbcFcv', amtRight(i));
      else if (/onboard booking credit|future cruise (credit|certificate)|booked on ?board/i.test(t)) add('sbcOnboard', amtRight(i));
      else if (/(Luxury Travel Institute|\bLTI\b|agency[- ]paid)/i.test(t) && /(shipboard|onboard|\bSBC\b|credit)/i.test(t)) add('sbcLti', amtRight(i));
      else if (/silver\s+(?:beverage|drink)\s+package/i.test(t)) add('sbcSilver', amt(i));
      else if (/(shipboard|onboard) credit|\bSBC\b/i.test(t) && !/not included|if applicable|may not|non-?refundable|converted|eligible for pre-sailing/i.test(t) && !/^Promo/i.test(t)) add('sbcViking', amt(i));
      var pm = /^Promo(?:tion)?\s+(?:code:?\s*)?([A-Z]{0,8}\d[A-Z0-9]{0,8})\b\s*-?\s*(.*)$/i.exec(t);
      if (pm && !out.sbcCode) { out.sbcCode = pm[1].toUpperCase(); out.sbcPromo = { code: out.sbcCode, description: pm[2].trim(), shared: null, complimentary: null }; }
      var pc = /promo(?:tion)?\s+code:?\s*([A-Z0-9][A-Z0-9-]{2,})/i.exec(t); if (pc && !out.sbcCode) out.sbcCode = pc[1].toUpperCase(); });
    return out;
  }
  /* 1.11.45: "SHIPBOARD CREDITS ELIGIBLE FOR PRE-SAILING USE" (Pre-Purchased Items). Per guest: each credit line (Promo SBT26- $500 SBC per
   * stateroom · Shared · Complimentary · Eligible · Applied · Remaining) and the Guest Total (Eligible · Applied · Remaining · Purchased Activities). */
  function prepurchased(items) {
    var r = { type: 'prepurchased', copy: 'client', warnings: [], guests: [], credits: [] };
    r.bookingNumber = labelled(items, /^Booking number:?$/i, 120).replace(/\D/g, ''); r.stateroom = labelled(items, /^Stateroom:?$/i, 80); r.currency = labelled(items, /^Curr:?$/i, 60) || 'USD';
    var st = items.filter(function (i) { return /Status on booking as of/i.test(i.s); })[0], sm = st && /as of\s+(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+at\s+([\d:]+\s*[AP]M))?/i.exec(st.s);
    r.statusAsOf = sm ? sm[3] + '-' + ('0' + sm[1]).slice(-2) + '-' + ('0' + sm[2]).slice(-2) : null; r.statusAsOfTime = sm && sm[4] ? sm[4] : '';
    function col(re, minX) { var h = items.filter(function (i) { return re.test(i.s.trim()) && i.x >= (minX || 0); })[0]; return h ? h.x + h.w / 2 : null; }
    var C = { eligible: col(/^Eligible$/), applied: col(/^Applied$/), remaining: col(/^Remaining$/), purchased: col(/^Total$/, 500), shared: col(/^Shared$/), comp: col(/^Complimentary$/) };
    function byCol(l) { var o = {}; l.items.forEach(function (i) { var v = parseMoney(i.s); if (v === null || !/\d/.test(i.s)) return; var c = i.x + i.w / 2, best = null, d = 1e9;
        ['eligible', 'applied', 'remaining', 'purchased'].forEach(function (k) { if (C[k] !== null && Math.abs(C[k] - c) < d) { d = Math.abs(C[k] - c); best = k; } }); if (best && d < 40) o[best] = v; }); return o; }
    function yn(l, cx) { var it = cx === null ? null : l.items.filter(function (i) { return /^(Yes|No)$/i.test(i.s.trim()) && Math.abs(i.x + i.w / 2 - cx) < 40; })[0]; return it ? /^Yes$/i.test(it.s.trim()) : null; }
    var cur = null;
    lines(items).forEach(function (l) { var t = l.text.trim();
      if (TITLE.test(t)) { var n = splitName(t); cur = { name: t, first: n.first, last: n.last, title: n.title, eligible: null, applied: null, remaining: null, purchased: null }; r.guests.push(cur); return; }
      if (!cur) return; var m = byCol(l); if (!Object.keys(m).length) return;
      if (/Guest Total/i.test(t)) { ['eligible', 'applied', 'remaining', 'purchased'].forEach(function (k) { if (m[k] !== undefined) cur[k] = m[k]; }); return; }
      var desc = l.items.filter(function (i) { return (C.shared === null || i.x + i.w < C.shared - 20) && parseMoney(i.s) === null; }).map(function (i) { return i.s.trim(); }).join(' ').trim();
      var c = { guest: cur.name, description: desc, shared: yn(l, C.shared), complimentary: yn(l, C.comp), eligible: m.eligible === undefined ? null : m.eligible, applied: m.applied === undefined ? null : m.applied, remaining: m.remaining === undefined ? null : m.remaining };
      var pm = /^Promo(?:tion)?\s+([A-Z]{0,8}\d[A-Z0-9]{0,8})\b\s*-?\s*(.*)$/i.exec(desc); if (pm) { c.code = pm[1].toUpperCase(); c.promo = pm[2].trim(); }
      r.credits.push(c); });
    r.guests.forEach(function (g) { var mine = r.credits.filter(function (c) { return c.guest === g.name; });
      ['eligible', 'applied', 'remaining'].forEach(function (k) { if (g[k] === null && mine.length) g[k] = mine.reduce(function (s, c) { return s + (c[k] || 0); }, 0); }); });
    function sum(k) { var v = null; r.guests.forEach(function (g) { if (g[k] !== null) v = Math.round(((v || 0) + g[k]) * 100) / 100; }); return v; }
    r.sbcViking = sum('eligible'); r.sbcApplied = sum('applied'); r.sbcRemaining = sum('remaining'); r.sbcPurchased = sum('purchased');
    var pc = r.credits.filter(function (c) { return c.code; })[0];
    r.sbcCode = pc ? pc.code : ''; r.sbcPromo = pc ? { code: pc.code, description: pc.promo, shared: pc.shared, complimentary: pc.complimentary } : null;
    r.src = { sbcViking: 'Pre-Purchased Items PDF' }; if (r.sbcCode) r.src.sbcCode = 'Pre-Purchased Items PDF';
    if (!r.bookingNumber) r.warnings.push('Booking number not found');
    if (!r.guests.length) r.warnings.push('No guests found on the shipboard credits page');
    return r;
  }
  function parse1(items) {
    var text0 = items.map(function (i) { return i.s; }).join(' ');
    if (/SHIPBOARD CREDITS ELIGIBLE FOR PRE-SAILING USE|Eligible\s+Shipboard\s+Credits|Pre-?Purchased Items/i.test(text0) && /Booking number/i.test(text0) && !/Cruise Name/i.test(text0)) return prepurchased(items);
    var text = items.map(function (i) { return i.s; }).join(' ');
    if (/Guest Information Form/i.test(text) && /Reservation\b/.test(text) && /GUEST 1/.test(text)) return gif(items);
    if (/Guest Statement|Agency Statement|Booking Number/i.test(text) && /Cruise Name|Ship:/i.test(text)) return statement(items);
    return { type: 'unknown', warnings: ['This does not look like a Viking guest statement or guest information form'] };
  }
  /* 1.11.17: a PDF that went through Word, iLovePDF or a PDF editor comes apart into words ("Booking" "Number:") or letters ("T" "EST").
   * Pieces that touch are always joined. With wordEm, pieces a word space apart (under wordEm x the font size) are joined with a space,
   * but never after a label ending in ":" or before an amount or a rate, so labels and values stay apart. */
  function joinItems(items, wordEm) {
    var s = items.slice().sort(function (a, b) { return a.p - b.p || b.y - a.y || a.x - b.x; }), out = [], line = [];
    function flush() { var cur = null; line.sort(function (a, b) { return a.x - b.x; });
      line.forEach(function (i) {
        if (cur) { var gap = i.x - (cur.x + cur.w), dy = Math.abs(i.y - cur.y), h = Math.max(cur.h || 0, i.h || 0) || 8, t = cur.s.replace(/\s+$/, ''), n = i.s.replace(/^\s+/, '');
          if (dy <= 0.6 && gap > -0.6 && gap <= 0.35) { cur.s = t + n; cur.w = i.x + i.w - cur.x; return; }
          if (wordEm && dy <= 1 && gap > 0.35 && gap <= wordEm * h && !/:$/.test(t) && !/^\(?[$€£]|^\(?-?\d[\d,]*\.\d\d\)?$|%$/.test(n)) { cur.s = t + ' ' + n; cur.w = i.x + i.w - cur.x; return; }
          out.push(cur); }
        cur = { s: i.s, x: i.x, y: i.y, w: i.w, h: i.h, p: i.p }; });
      if (cur) out.push(cur); line = []; }
    s.forEach(function (i) { if (line.length && (line[0].p !== i.p || Math.abs(line[0].y - i.y) > 1.2)) flush(); line.push(i); });
    flush(); return out;
  }
  function quality(r) { if (!r || r.type === 'unknown') return -99; var q = (r.bookingNumber ? 3 : 0) + (r.embarkDate ? 2 : 0) + (r.ship ? 1 : 0) + (r.cruiseName ? 1 : 0) - (r.warnings || []).length * 2;
    (r.guests || []).forEach(function (g) { q += g.first && g.last ? 2 : -2; }); return q; }
  function parse(raw) {
    var a = parse1(joinItems(raw, 0));
    if (a.type !== 'unknown' && !a.warnings.length && (a.guests || []).length && a.bookingNumber) return a;
    var b = parse1(joinItems(raw, 0.75)); if (quality(b) > quality(a)) { b.joined = true; return b; } return a;
  }
  return { parse: parse, credits: function (raw) { return credits(joinItems(raw, 0)); }, date: date, money: money, cruiseType: cruiseType, phone: phone, joinItems: joinItems };
})();

  /* ================================================= IMPORT VIKING STATEMENT (1.6.1) */
  /* Upload a Viking guest statement (agency or client copy) and/or guest information form. The PDF is read here in the browser with
   * pdf.js (Mozilla, free, Apache-2.0) and checked on a review screen; nothing is saved until Import is clicked. Then the server creates or
   * updates the contacts, trip, booking (PNR) and itinerary, picks the EXPEDITIONS / RIVERS / OCEANS automation folder and schedules its
   * emails and tasks (no more than N emails a day). The PDFs are attached to the trip. */
  var PDFJS = 'assets/pdfjs-6.2.108/';
  var pdfjsP = null;
  function pdfjs() { if (!pdfjsP) pdfjsP = import(new URL(PDFJS + 'pdf.min.js', document.baseURI).href).then(function (m) { m.GlobalWorkerOptions.workerSrc = new URL(PDFJS + 'pdf.worker.min.js', document.baseURI).href; return m; }, function (x) { pdfjsP = null; throw x; }); return pdfjsP; }
  function readPdf(file) {
    return file.arrayBuffer().then(function (buf) { return pdfjs().then(function (lib) { return lib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false }).promise; }); })
      .then(function (doc) { var items = [], n = Math.min(doc.numPages, 8), chain = Promise.resolve();
        for (var p = 1; p <= n; p++) (function (p) { chain = chain.then(function () { return doc.getPage(p).then(function (pg) { return pg.getTextContent(); }).then(function (tc) { tc.items.forEach(function (i) { if (i.str && i.str.trim()) items.push({ s: i.str, x: i.transform[4], y: i.transform[5], w: i.width, h: Math.abs(i.transform[3]) || i.height || 0, p: p }); }); }); }); })(p);
        return chain.then(function () { var r = VikingParse.parse(items); try { r._credits = VikingParse.credits(items); } catch (x) {} if (items.length < 10 && r.type === 'unknown') r.scanned = true; /* 1.11.22: a scan has no text to read */ return r; }); });
  }
  var ST = S.lv.st = S.lv.st || { files: [], preview: null, choices: { guests: {}, tripId: -1, templateId: -1, perDay: 4, edits: {}, noAutomation: false, tripName: '' }, busy: '', error: '', result: null };
  function stDocs() { return ST.files.filter(function (f) { return f.parsed && (f.parsed.type === 'statement' || f.parsed.type === 'gif'); }).map(function (f) { return f.parsed; }); }
  /* 1.11.45: the Pre-Purchased Items page and the Viking invoice's credit lines go with the statement, so every credit field can be filled */
  function stPP() { return ST.files.filter(function (f) { return f.parsed && f.parsed.type === 'prepurchased'; }).map(function (f) { return f.parsed; }); }
  function stAllDocs() { var inv = ST.files.filter(function (f) { return f.role === 'invoice' && f.parsed && (f.parsed.credits || f.parsed._credits); })[0], ic = inv ? (inv.parsed.credits || inv.parsed._credits) : null;
    return stDocs().concat(stPP()).concat(ic ? [{ type: 'invoice', sbcViking: ic.sbcViking, sbcSilver: ic.sbcSilver, sbcLti: ic.sbcLti, sbcOnboard: ic.sbcOnboard, sbcFcv: ic.sbcFcv, sbcCode: ic.sbcCode, sbcPromo: ic.sbcPromo }] : []); }
  function stChoices(extra) { var c = ST.choices, o = { perDay: c.perDay, edits: c.edits, noAutomation: c.noAutomation, tripId: c.tripId, templateId: c.templateId, tripName: c.tripName, referredByContactId: c.referredByContactId || null, referredByUserId: c.referredByUserId || null, guests: Object.keys(c.guests).map(function (i) { return { index: Number(i), contactId: c.guests[i] }; }) }; for (var k in extra || {}) o[k] = extra[k]; return o; }
  var stTimer = null;
  function stPreview(delay) { clearTimeout(stTimer); stTimer = setTimeout(function () {
    ST.creditUpd = null;
    if (!stDocs().length) { ST.preview = null; var pp = stPP()[0];
      // 1.11.45: a Pre-Purchased Items PDF on its own updates the credits of a booking that is already in LTI
      if (pp) { ST.busy = 'credits'; draw(); api('POST', '/statements/credits/preview', { doc: pp }).then(function (r) { ST.creditUpd = r; ST.error = ''; }, function (x) { ST.error = errText(x); }).then(function () { ST.busy = ''; draw(); }); return; }
      draw(); return; }
    ST.busy = 'preview'; ST.error = ''; draw();
    api('POST', '/statements/preview', { docs: stAllDocs(), choices: stChoices() }).then(function (p) { ST.preview = p; if (ST.choices.edits.folder === undefined && !ST.choices.noAutomation) ST.choices.edits.folder = p.folder; })
      .catch(function (x) { ST.error = errText(x); ST.preview = null; }).then(function () { ST.busy = ''; draw(); }); }, delay || 0); }
  W.lvStFiles = function (list) {
    var files = [].slice.call(list || []).filter(function (f) { return /\.pdf$/i.test(f.name) || f.type === 'application/pdf'; }).slice(0, 6);
    if (!files.length) { toast('Choose PDF files'); return; }
    ST.result = null; ST.busy = 'read'; draw();
    Promise.all(files.map(function (f) { return readPdf(f).then(function (r) { return { name: f.name, size: f.size, file: f, parsed: r }; }, function (x) { return { name: f.name, size: f.size, file: f, parsed: { type: 'unknown', warnings: ['This PDF could not be read' + (x && x.message ? ': ' + x.message : '')] } }; }); }))
      .then(function (rs) { rs.forEach(function (r) { ST.files = ST.files.filter(function (f) { return f.name !== r.name; }); if (r.parsed && r.parsed.type !== 'statement' && r.parsed.type !== 'gif' && /invoice/i.test(r.name) && !ST.files.some(function (f) { return f.role === 'invoice'; })) r.role = 'invoice'; ST.files.push(r); }); ST.busy = ''; stPreview(); });
  };
  /* 1.11.7: a Viking guest statement or guest information form uploaded anywhere (trip or contact Documents) offers to fill in the
   * contacts, trip and booking, the same as Import Viking statement. The PDF is already saved, so the import doesn't attach it twice. */
  W.lvVikingCheck = function (file, ctx) {
    if (!file || !(/\.pdf$/i.test(file.name) || file.type === 'application/pdf') || !can('bookings.manage')) return;
    readPdf(file).then(function (p) {
      if (!p || (p.type !== 'statement' && p.type !== 'gif')) return;
      var what = p.type === 'gif' ? 'guest information form' : 'guest statement', names = (p.guests || []).map(function (g) { return ((g.first || '') + ' ' + (g.last || '')).trim(); }).filter(Boolean).join(', ');
      dlg('Fill in the details from this ' + what + '?', '<p>This is a Viking ' + what + (p.bookingNumber ? ' for booking <b>' + e(p.bookingNumber) + '</b>' : '') + (names ? ' (' + e(names) + ')' : '') + '.</p><p class="mu">LTI can fill in the contacts (address, phone, email, passport, emergency contact), the trip and the booking from it. You check everything before anything is saved.</p>', 'Review and fill in', function () {
        cl(); W.lvStReset(); ST.files = [{ name: file.name, size: file.size, file: file, parsed: p, attached: true }];
        var tid = Number(ctx && ctx.tripId) || 0; if (tid > 0) ST.choices.tripId = tid;
        go('stmt'); stPreview();
      });
    }, function () { });
  };
  W.lvStDrop = function (ev) { ev.preventDefault(); var z = ev.currentTarget; z.classList.remove('over'); lvStFiles(ev.dataTransfer.files); };
  W.lvStRemove = function (i) { stFree(ST.files[i]); ST.files.splice(i, 1); ST.view = 0; ST.sp = 0; stPreview(); };
  W.lvStReset = function () { ST.files = []; ST.preview = null; ST.result = null; ST.error = ''; ST.allContacts = null; ST.allLoading = false; ST.view = 0; ST.sp = 0; ST.fp = 0; ST.choices = { guests: {}, tripId: -1, templateId: -1, perDay: 4, edits: {}, noAutomation: false, tripName: '', schedule: false }; draw(); };
  W.lvStGuest = function (i, v) { ST.choices.guests[i] = Number(v); stPreview(); };
  W.lvStTpl = function (v) { ST.choices.templateId = Number(v); stPreview(); };
  var stTq; W.lvStTplQ = function (q) { clearTimeout(stTq); stTq = setTimeout(function () { if (q.trim().length < 2) return; api('GET', '/library/templates?kind=itinerary&summary=1&perPage=25&q=' + encodeURIComponent(q.trim())).then(function (d) { ST.tplOpts = (d.items || []).map(function (t) { return { id: t.id, title: t.title }; }); draw(); setTimeout(function () { var i = document.querySelector('input[aria-label="Search the Library itineraries"]'); if (i) { i.value = q; i.focus(); } }, 0); }); }, 300); };
  W.lvStRefLoad = function () { var dl = document.getElementById('stRefList'); if (!dl || dl.__lv) return; dl.__lv = 1; Promise.all([api('GET', '/contacts?perPage=200').catch(function () { return { items: [] }; }), api('GET', '/contacts/staff-options').catch(function () { return { items: [] }; })]).then(function (r) { REF.contacts = r[0].items || []; REF.staff = r[1].items || [];
    dl.innerHTML = REF.contacts.map(function (c) { return '<option value="' + e(((c.firstName || '') + ' ' + (c.lastName || '')).trim() + (c.email ? ' · ' + c.email : '')) + '">'; }).join('') + REF.staff.map(function (u) { return '<option value="' + e(u.fullName + ' (staff)') + '">'; }).join(''); }); };
  W.lvStRef = function (v) { var r = W.lvRefPick(v); ST.choices.refText = v; ST.choices.referredByContactId = r.referredByContactId || null; ST.choices.referredByUserId = r.referredByUserId || null; if (v && !r.referredByContactId && !r.referredByUserId) toast('Pick a name from the list'); };
  W.lvStTrip = function (v) { ST.choices.tripId = Number(v); draw(); stPreview(); };
  W.lvStEdit = function (k, v) { ST.choices.edits[k] = v; stPreview(400); };
  W.lvStFolder = function (v) { if (v === '') { ST.choices.noAutomation = true; } else { ST.choices.noAutomation = false; ST.choices.edits.folder = v; } stPreview(); };
  W.lvStPerDay = function (v) { ST.choices.perDay = Math.max(1, Math.min(20, Number(v) || 4)); stPreview(300); };
  /* 1.11.47: the import runs with the screen locked (Confirm, Cancel and the dialog buttons disabled, progress shown). On success: a message,
   * the form is cleared, the Trips list is refreshed in memory and the trip opens. On an error: the form stays and the server's text shows.
   * A slow or failed PDF upload never leaves the screen hanging: each step has a time limit and the booking import itself is kept. */
  function stTimeout(pr, ms) { return Promise.race([pr, new Promise(function (_, rej) { setTimeout(function () { rej(new Error('timeout')); }, ms); })]); }
  /* 1.11.48: the booking is imported first (the screen is locked meanwhile); then the trip opens right away and the PDFs are attached in the
   * background, three at a time, with "Attaching the PDFs: 2 of 5" on the trip and a Retry button for any file that failed. */
  W.lvStImport = function (schedule, b) {
    if (ST.busy) return; var p = ST.preview, bn = p && p.booking ? p.booking.bookingNumber : '', files = ST.files.slice();
    ST.busy = 'import'; ST.error = ''; ST.progress = 'Importing booking ' + bn + '…'; draw();
    api('POST', '/statements/import', { docs: stAllDocs(), choices: stChoices({ schedule: !!schedule, automationConfirmed: schedule === 'yes' }) }, undefined, 'stmt-' + bn + '-' + Date.now().toString(36))
      .then(function (r) { stImportDone(r); if (!r.duplicate) stUploadAll(r, files.filter(function (f) { return f.file && !f.attached; }), p); },
        function (x) { ST.busy = ''; ST.progress = ''; ST.error = errText(x); draw(); toast(ST.error); });
  };
  function stImportMsg(res) { var ref = (res && (res.bookingReference || (res.bookingNumber ? 'VK-' + res.bookingNumber : ''))) || '';
    return res && res.duplicate ? 'Already imported a moment ago: ' + ref + '. Nothing was imported twice.' : 'Imported ' + ref + ' · trip ' + (res && res.tripCreated ? 'created' : 'updated') + ' · automation ' + (res && res.schedule ? 'started' : 'not started'); }
  function stImportDone(res) {
    W.__lvLastImport = { res: res, msg: stImportMsg(res), at: Date.now(), up: null };
    try { toast(W.__lvLastImport.msg); } catch (x) {}
    try { drop('dash'); drop('tauto:' + res.tripId); drop('temails:' + res.tripId); drop('tsum' + res.tripId); drop('tact:' + res.tripId); } catch (x) {} /* 1.11.54: the trip's figures load fresh; its bookings are reloaded with the trips below */
    try { ST.files.forEach(function (f) { if (!f.file) stFree(f); }); } catch (x) {} ST.busy = ''; ST.progress = ''; try { W.lvStReset(); } catch (x) {}
    Promise.resolve().then(function () { return W.__ltiReloadTrips ? W.__ltiReloadTrips() : null; }).catch(function () {}).then(function () {
      try { if (res && res.tripId) W.lvStOpenTrip(res.tripId); else draw(); } catch (x) { location.hash = '#trip/' + res.tripId; location.reload(); } });
  }
  /* background uploads: three at a time; already on the trip (same role) = skipped; then the client documents go onto the booking confirmation */
  function stUploadAll(r, files, p) { var L = W.__lvLastImport; if (!L || !files.length) { stAttachStep(r); return; }
    L.up = { total: files.length, done: 0, failed: [] }; lvImpBanner();
    api('GET', '/documents?perPage=200&tripId=' + r.tripId).then(function (d) { return (d.items || []).map(function (x) { return String(x.category || '') + '|' + String(x.name || '').toLowerCase(); }); }, function () { return []; }).then(function (have) {
      var queue = files.slice(), running = 0;
      return new Promise(function (resolve) {
        function next() { if (!queue.length && !running) { resolve(); return; }
          while (running < 3 && queue.length) { var f = queue.shift(); running++;
            (function (f) { var key = stDocCat(f) + '|' + stDocTitle(f, p).toLowerCase();
              var job = have.indexOf(key) >= 0 ? Promise.resolve(null) : stUploadOne(r, f, p);
              job.then(function (dr) { if (f.role === 'invoice' && dr && dr.document) r.invoiceDocId = dr.document.id; }, function () { L.up.failed.push(f); })
                .then(function () { running--; L.up.done++; lvImpBanner(); next(); }); })(f); } }
        next(); }); }).then(function () { stAttachStep(r); }); }
  function stUploadOne(r, f, p) { var fd = new FormData(); fd.append('file', f.file, f.name); fd.append('tripId', String(r.tripId)); fd.append('bookingId', String(r.bookingId)); fd.append('category', stDocCat(f)); fd.append('visibility', 'internal'); fd.append('title', stDocTitle(f, p));
    return stTimeout(api('POST', '/documents', fd, true), 90000); }
  function stAttachStep(r) { var L = W.__lvLastImport; if (L) { L.attaching = true; lvImpBanner(); }
    stTimeout(api('POST', '/statements/attach', { tripId: r.tripId, invoiceDocumentId: r.invoiceDocId || null }), 60000).then(function (a) { r.attach = a; }, function () { r.attach = { failed: true }; })
      .then(function () { if (L) { L.attaching = false; L.finished = true; } drop('temails:' + r.tripId); drop('tauto:' + r.tripId); lvImpBanner(); if (S.pg === 'trip') draw(); }); }
  W.lvStRetryUploads = function () { var L = W.__lvLastImport; if (!L || !L.up || !L.up.failed.length) return; var f = L.up.failed.slice(); L.up = null; L.finished = false; stUploadAll(L.res, f, null); };
  /* the green banner on the opened trip, updated as the PDFs go up */
  function lvImpBanner() { var L = W.__lvLastImport, el = document.getElementById('lvImpOk'); if (!L || !el) return; var u = L.up, t = e(L.msg);
    if (u && u.done < u.total) t += ' · Attaching the PDFs: ' + u.done + ' of ' + u.total + '…';
    else if (L.attaching) t += ' · Adding the PDFs to the client emails…';
    else if (u && u.failed.length) t += ' · ' + u.failed.length + ' PDF' + (u.failed.length > 1 ? 's' : '') + ' could not be attached: ' + u.failed.map(function (f) { return e(f.name); }).join(', ') + ' <button class="btn s" onclick="lvStRetryUploads()">Retry</button>';
    else if (L.finished && u) t += ' · ' + u.total + ' PDF' + (u.total > 1 ? 's' : '') + ' attached';
    el.querySelector('span').innerHTML = t; }
  W.lvImpBanner = lvImpBanner;
  /* the lock while an import runs: buttons disabled, progress under the Confirm button */
  function stBusyLock() { if (S.pg !== 'stmt' || ST.busy !== 'import') return; var m = document.getElementById('m'); if (!m) return;
    m.querySelectorAll('.lv-imfoot button, button[onclick^="lvStImport"], button[onclick^="lvStCancel"]').forEach(function (x) { x.disabled = true; });
    var btn = m.querySelector('button[onclick^="lvStImport"]'); if (btn) { btn.classList.add('busy'); btn.textContent = 'Importing…'; }
    var pr = document.getElementById('lvStProg'); if (!pr && btn) { pr = document.createElement('div'); pr.id = 'lvStProg'; pr.className = 'lv-small'; pr.setAttribute('role', 'status'); pr.style.cssText = 'margin-right:auto;color:#1d4ed8'; btn.parentElement.insertBefore(pr, btn.parentElement.firstChild); }
    if (pr) pr.textContent = ST.progress || 'Importing…'; }
  W.lvStImportBusy = function () { return ST.busy === 'import'; };
  /* 1.11.45: one document per role on the trip (guest statement, agency statement, guest form, invoice, shipboard credits): a re-upload of the
   * same role is not attached twice, whatever the file's name or size; a different role is always kept (the guest statement next to the agency one). */
  function stDocCat(f) { return f.role === 'invoice' ? 'invoices_receipts' : f.parsed.type === 'gif' ? 'guest_form' : (f.parsed.type === 'statement' && f.parsed.copy !== 'agency') ? 'statement' : 'travel_documents'; }
  function stDocTitle(f, p) { var n = (f.parsed && f.parsed.bookingNumber) || (p && p.booking && p.booking.bookingNumber) || '';
    if (f.role === 'invoice') return 'Viking invoice ' + ((p && p.booking && p.booking.bookingNumber) || '');
    if (f.parsed.type === 'statement') return (f.parsed.copy === 'agency' ? 'Viking agency statement ' : 'Viking guest statement ') + n;
    if (f.parsed.type === 'gif') return 'Viking guest information form ' + n + (f.parsed.guests && f.parsed.guests[0] ? ' ' + (f.parsed.guests[0].first + ' ' + f.parsed.guests[0].last).trim() : '');
    if (f.parsed.type === 'prepurchased') return 'Viking shipboard credits (Pre-Purchased Items) ' + n;
    return f.name; }
  W.lvStCreditsApply = function (b) { var pp = stPP()[0], f = ST.files.filter(function (x) { return x.parsed && x.parsed.type === 'prepurchased'; })[0]; if (!pp || ST.busy) return; ST.busy = 'credits'; if (b) b.disabled = true;
    api('POST', '/statements/credits/apply', { doc: pp }).then(function (r) {
      var up = r.tripId && f && f.file ? api('GET', '/documents?perPage=200&tripId=' + r.tripId).then(function (d) { var key = 'travel_documents|' + stDocTitle(f, null).toLowerCase(); if ((d.items || []).some(function (x) { return String(x.category || '') + '|' + String(x.name || '').toLowerCase() === key; })) return;
          var fd = new FormData(); fd.append('file', f.file, f.name); fd.append('tripId', String(r.tripId)); fd.append('bookingId', String(r.bookingId)); fd.append('category', 'travel_documents'); fd.append('visibility', 'internal'); fd.append('title', stDocTitle(f, null)); return api('POST', '/documents', fd, true); }).catch(function () {}) : Promise.resolve();
      return up.then(function () { ST.busy = ''; toast('Credits updated' + (r.changed && r.changed.length ? ': ' + r.changed.length + ' field' + (r.changed.length > 1 ? 's' : '') : ' (nothing changed)')); W.lvStReset(); if (r.tripId) W.lvStOpenTrip(r.tripId); }); })
      .catch(function (x) { ST.busy = ''; ST.error = errText(x); draw(); }); };
  /* 1.11.45: LTI credit rules (Settings): LTI shipboard credit, new onboard booking credit and LTI FCV, used when the PDFs do not show one. Off and 0 by default. */
  (function () { try { if (document.getElementById('lvNfCss')) return; var st = document.createElement('style'); st.id = 'lvNfCss';
    st.textContent = '.lv-rte{border:1px solid #c9d3e0;border-radius:6px;padding:8px 10px;min-height:180px;max-height:420px;overflow:auto;background:#fff;line-height:1.5;white-space:pre-wrap}.lv-rte.one{min-height:0;white-space:nowrap;overflow:hidden}.lv-rte ul{margin:4px 0 4px 20px}.lv-rtebar{display:flex;gap:6px;flex-wrap:wrap;margin:6px 0 4px}.lv-chip{display:inline-block;background:#e8eefb;color:#1d3a8a;border-radius:10px;padding:0 6px;font-size:.92em;white-space:nowrap}.lv-nf input,.lv-nf select{background:#fff8e6;border-color:#e0a800}.lv-nf em,.lv-nf>em{color:#8a5a00}.lv-imsec header .btn.s{margin-left:auto}.lv-rule{border:1px solid #dde3ec;border-radius:8px;padding:8px 12px;margin:8px 0}.lv-rule .lv-2col{gap:8px}.lv-appver{position:fixed;right:8px;bottom:4px;font-size:11px;color:#8a94a6;z-index:5;pointer-events:none}';
    document.head.appendChild(st); } catch (x) {} })();
  /* 1.11.47: Settings › Maintenance › Remove test data (owner only): the list first, every line ticked; type DELETE to remove what is ticked. */
  W.lvTestData = function () { api('GET', '/admin/test-data').then(function (d) {
    var row = function (k, x, label, extra, off) { return '<label style="display:block;margin:2px 0"><input type="checkbox" class="td_' + k + '" value="' + x.id + '"' + (off ? ' disabled' : (x.suggested ? ' checked' : '')) + ' onchange="lvTdCount()"> ' + label + (extra ? ' <span class="mu lv-small">' + extra + '</span>' : '') + '</label>'; };
    var np = function (x) { return !x.possible; }, pp = function (x) { return !!x.possible; }; /* 1.11.59: "Possible test data" is listed apart and never ticked for you */
    var P = (d.trips || []).filter(pp).map(function (x) { return row('trips', x, 'Trip #' + x.id + ' ' + e(x.name), e(x.status + (x.deleted ? ', deleted' : '') + ' · ' + (x.why || ''))); }).join('') +
      (d.bookings || []).filter(pp).map(function (x) { return row('bookings', x, 'Booking ' + e(x.reference || '') + ' · ' + e(x.number || ''), e(x.status + ' · ' + (x.why || ''))); }).join('') +
      (d.contacts || []).filter(pp).map(function (x) { return row('contacts', x, 'Contact ' + e(x.name), e((x.email || '') + ' · ' + (x.why || '') + (x.keptBecause ? ' — kept: ' + x.keptBecause : '')), !!x.keptBecause); }).join('');
    var T = (d.trips || []).filter(np).map(function (x) { return row('trips', x, '#' + x.id + ' ' + e(x.name), e(x.status + (x.deleted ? ', deleted' : ''))); }).join('');
    var B = (d.bookings || []).filter(np).map(function (x) { return row('bookings', x, e(x.reference || '') + ' · ' + e(x.number || ''), e(x.status)); }).join('');
    var C = (d.contacts || []).filter(np).map(function (x) { return row('contacts', x, e(x.name), e((x.email || '') + (x.keptBecause ? ' — kept: ' + x.keptBecause : '')), !!x.keptBecause); }).join('');
    var V = (d.invoices || []).map(function (x) { return row('invoices', x, e(x.number) + ' · ' + e(x.billTo || ''), e((x.kind === 'commission' ? 'commission, ' : '') + x.status + ' · ' + x.currency + ' ' + x.total + (x.tripId ? '' : ' · no trip'))); }).join(''); /* 1.11.58 */
    var none = !T && !B && !C && !V && !P;
    dlg('Remove test data', none ? '<p>No test data found.</p>' : '<p class="mu lv-small">Ticked for you: items with “TEST” in the name (or “Testrosa”), invoices with TEST in the memo, a line or a payment, bookings numbered 9999… or TEST-…, and the bookings on those trips. Contacts named “Test…” or travelling only on those trips are ticked too; contacts who also travel on a real trip are kept. Tick anything else you also want to remove. Nothing that is not ticked is touched, and the audit log keeps a record.</p><p class="lv-small"><b>Removed with the ticked items:</b> <span id="tdCounts">' + tdCountsText(d.counts) + '</span></p>' +
      (T ? '<p><b>Trips</b></p>' + T : '') + (B ? '<p><b>Bookings</b></p>' + B : '') + (C ? '<p><b>Contacts</b></p>' + C : '') + (V ? '<p><b>Test invoices</b> <span class="mu lv-small">(TEST in the memo, a line or a payment)</span></p>' + V : '') + (P ? '<div id="tdPossible" style="border-top:1px solid #dde3ec;margin-top:8px;padding-top:6px"><p><b>Possible test data</b> <span class="mu lv-small">(not ticked: “test” inside a name, bookings over $500,000 or numbered 1234567890, and trips with only such cancelled bookings. Tick only what you are sure is test data.)</span></p>' + P + '</div>' : '') + '<label for="tdC">Type <b>DELETE</b> to confirm</label><input id="tdC" autocomplete="off"><div class="err" id="tdE" role="alert"></div>',
      none ? 'Close' : 'Remove permanently', function () { if (none) { cl(); return; }
        // 1.11.49: exactly one request per click, only after DELETE is typed; a second click while it runs does nothing
        var conf = ((document.getElementById('tdC') || {}).value || '').trim(), err = document.getElementById('tdE'); if (conf !== 'DELETE') { if (err) err.textContent = 'Type DELETE to confirm.'; return; }
        if (TD_BUSY) return; var sel = tdPick(); if (!sel.trips.length && !sel.bookings.length && !sel.contacts.length && !sel.invoices.length) { if (err) err.textContent = 'Tick at least one item.'; return; }
        TD_BUSY = true; return api('POST', '/admin/test-data/remove', Object.assign({ confirm: 'DELETE' }, sel), undefined, 'tdrm-' + Date.now().toString(36) + Math.random().toString(36).slice(2, 7)).then(function (r) { TD_BUSY = false; cl(); var n = r.removed || {};
          toast('Test data removed: ' + (n.trips || 0) + ' trips, ' + (n.bookings || 0) + ' bookings, ' + (n.contacts || 0) + ' contacts, ' + (n.emails || 0) + ' emails, ' + (n.documents || 0) + ' documents');
          S.trips = (S.trips || []).filter(function (t) { return (r.trips || []).indexOf(t.db) < 0; }); if (W.__ltiReloadTrips) W.__ltiReloadTrips(); draw(); }, function (x) { TD_BUSY = false; if (err) err.textContent = errText(x); }); }); }, function (x) { toast(errText(x)); }); };
  var TD_BUSY = false, TD_T = null;
  function tdPick() { var p = function (k) { return [].slice.call(document.querySelectorAll('.td_' + k + ':checked')).map(function (x) { return Number(x.value); }); }; return { trips: p('trips'), bookings: p('bookings'), contacts: p('contacts'), invoices: p('invoices') }; }
  function tdCountsText(k) { k = k || {}; return 'emails (' + (k.emails || 0) + '), documents (' + (k.documents || 0) + '), tasks (' + (k.tasks || 0) + '), payments (' + (k.payments || 0) + ')'; }
  W.lvTdCount = function () { clearTimeout(TD_T); TD_T = setTimeout(function () { var el = document.getElementById('tdCounts'); if (!el) return; el.textContent = '…';
    api('POST', '/admin/test-data/count', tdPick()).then(function (r) { if (el) el.textContent = tdCountsText(r.counts); }, function () { if (el) el.textContent = '—'; }); }, 250); };
  W.lvCreditRules = function () { api('GET', '/settings/credit-rules').then(function (d) { var R = d.rules || {};
    var one = function (k) { var r = R[k] || {}, id = 'cr_' + k; return '<fieldset class="lv-rule"><legend><b>' + e(r.label || k) + '</b></legend>' +
      '<label><input type="checkbox" id="' + id + '_on"' + (r.enabled ? ' checked' : '') + '> Use this rule when the PDFs show no amount</label>' +
      '<div class="lv-2col"><div><label for="' + id + '_amt">Amount</label><input id="' + id + '_amt" type="number" min="0" step="0.01" value="' + e(r.amount || 0) + '"></div><div><label for="' + id + '_per">Per</label><select id="' + id + '_per">' + [['booking', 'booking'], ['guest', 'guest'], ['stateroom', 'stateroom']].map(function (o) { return '<option value="' + o[0] + '"' + (r.per === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></div></div>' +
      '<div class="lv-small">Only for: ' + ['RIVERS', 'OCEANS', 'EXPEDITIONS'].map(function (f) { return '<label style="margin-right:10px"><input type="checkbox" class="' + id + '_f" value="' + f + '"' + ((r.folders || []).indexOf(f) >= 0 ? ' checked' : '') + '> ' + f + '</label>'; }).join('') + '<span class="mu">(none ticked = every ship type)</span></div>' +
      '<div class="lv-2col"><div><label for="' + id + '_min">Minimum grand total</label><input id="' + id + '_min" type="number" min="0" step="1" value="' + e(r.minFare || 0) + '"></div><div><label for="' + id + '_cr">Cruise name contains</label><input id="' + id + '_cr" maxlength="120" value="' + e(r.cruise || '') + '"></div></div>' +
      '<div class="lv-2col"><div><label for="' + id + '_sf">Sail date from</label><input id="' + id + '_sf" type="date" value="' + e(r.sailFrom || '') + '"></div><div><label for="' + id + '_st">Sail date to</label><input id="' + id + '_st" type="date" value="' + e(r.sailTo || '') + '"></div></div></fieldset>'; };
    dlg('LTI credit rules', '<p class="mu lv-small">Used on new imports when the uploaded PDFs show no amount for the field. The field then says “From: LTI rule”. A value on the PDF or typed by hand always wins.</p>' + one('sbcLti') + one('sbcOnboard') + one('sbcFcv') + '<div class="err" id="crErr" role="alert"></div>', 'Save rules', function () {
      var get = function (k) { var id = 'cr_' + k, v = function (x) { var el = document.getElementById(id + x); return el ? el.value : ''; };
        return { enabled: !!(document.getElementById(id + '_on') || {}).checked, amount: v('_amt'), per: v('_per'), folders: [].slice.call(document.querySelectorAll('.' + id + '_f:checked')).map(function (x) { return x.value; }), minFare: v('_min'), cruise: v('_cr'), sailFrom: v('_sf'), sailTo: v('_st') }; };
      return api('PUT', '/settings/credit-rules', { rules: { sbcLti: get('sbcLti'), sbcOnboard: get('sbcOnboard'), sbcFcv: get('sbcFcv') } }).then(function () { cl(); toast('LTI credit rules saved'); if (S.pg === 'stmt' && typeof stPreview === 'function') stPreview(); },
        function (x) { var el = document.getElementById('crErr'); if (el) el.textContent = errText(x); }); }); }, function (x) { toast(errText(x)); }); };
  function stTypeLabel(r) { if (r.type === 'statement') return r.copy === 'agency' ? 'Agency statement' : 'Guest statement (client copy)'; if (r.type === 'gif') return 'Guest information form'; if (r.type === 'prepurchased') return 'Shipboard credits (Pre-Purchased Items)'; return 'Not a Viking statement · will be attached to the trip'; }
  /* 1.11.33: per step: send or not for this booking; "Never" turns the step off for every booking (and stops copies already scheduled). */
  function stSendCell(s) { var k = String(s.key || ''); if (!/^(?:r\d+|sop):/.test(k)) return ''; /* 1.11.61: Viking SOP steps too */ var skip = (ST.choices.edits.skipKeys || []).indexOf(k) >= 0, never = /every booking/.test(s.reason || '');
    if (never) return '<button class="lnk" onclick="lvStNever(\'' + k + '\',0)">Turn back on</button>';
    if (/TripMate/.test(s.reason || '')) return '';
    return '<label class="lv-small"><input type="checkbox"' + (skip ? '' : ' checked') + ' onchange="lvStSkip(\'' + k + '\',!this.checked)"> Send</label> · <button class="lnk lv-small" onclick="lvStNever(\'' + k + '\',1)">Never</button>'; }
  W.lvStSkip = function (k, off) { var a = (ST.choices.edits.skipKeys || []).filter(function (x) { return x !== k; }); if (off) a.push(k); ST.choices.edits.skipKeys = a; stPreview(200); };
  W.lvStNever = function (k, off) { api('PUT', '/statements/step-off', { key: k, off: !!off }).then(function (r) { toast(off ? 'This step is turned off for every booking' + (r.stopped ? ' · ' + r.stopped + ' scheduled email' + (r.stopped > 1 ? 's' : '') + ' stopped' : '') : 'This step is back on'); stPreview(0); }).catch(function (x) { toast(errText(x)); }); };
  function stPill(st) { return { send: '<span class="pl Confirmed">Will send</span>', draft: '<span class="pl Planning">Draft</span>', skip: '<span class="pl Draft">Skipped</span>', task: '<span class="pl Traveling">Task</span>', hold: '<span class="pl Planning" title="Goes out once the advisor picks Library itineraries on the trip">Waits for ideas</span>' }[st] || ''; }
  /* 1.11.17: the review screen. Left: the PDF itself (drawn here with pdf.js), so every field can be checked against the page. Right: what LTI
   * read, under Booking · Guests · Money · Itinerary match · Workflow folder. Empty fields and fields LTI doubts are highlighted for staff to
   * fill in or check; nothing is guessed and nothing is saved until Confirm and create. */
  function stPdfPages(f) {
    if (!f || f.pages || f.rendering || !f.file) return; f.rendering = true;
    f.file.arrayBuffer().then(function (buf) { return pdfjs().then(function (lib) { return lib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false }).promise; }); })
      .then(function (doc) { var n = Math.min(doc.numPages, 12), out = [], chain = Promise.resolve();
        for (var i = 1; i <= n; i++) (function (i) { chain = chain.then(function () { return doc.getPage(i).then(function (pg) {
          var vp = pg.getViewport({ scale: 2 }), cv = document.createElement('canvas'); cv.width = Math.round(vp.width); cv.height = Math.round(vp.height); var cx = cv.getContext('2d'); cx.fillStyle = '#fff'; cx.fillRect(0, 0, cv.width, cv.height);
          return pg.render({ canvasContext: cx, canvas: cv, viewport: vp }).promise.then(function () { return new Promise(function (res) { cv.toBlob(function (bl) { if (bl) out.push({ url: URL.createObjectURL(bl), w: cv.width, h: cv.height }); res(); }, 'image/jpeg', 0.9); }); }); }); }); })(i);
        return chain.then(function () { f.pages = out; f.pageCount = doc.numPages; }); })
      .catch(function () { f.pages = []; f.pdfError = true; }).then(function () { f.rendering = false; if (/^#stmt/.test(location.hash)) draw(); });
  }
  function stFree(f) { (f && f.pages || []).forEach(function (p) { try { URL.revokeObjectURL(p.url); } catch (x) { } }); }
  W.lvStView = function (i) { ST.view = i; ST.sp = 0; draw(); };
  W.lvStZoom = function (d) { ST.zoom = Math.max(75, Math.min(200, (ST.zoom || 100) + d)); draw(); };
  W.lvStSchedule = function (on) { ST.choices.schedule = !!on; draw(); };
  W.lvStInvoice = function (list) { var f = list && list[0]; if (!f) return; if (!/\.pdf$/i.test(f.name)) { toast('Choose a PDF'); return; } ST.files.forEach(function (x) { if (x.role === 'invoice') x.role = ''; }); var x = { name: f.name, size: f.size, file: f, parsed: { type: 'invoice', warnings: [] }, role: 'invoice' }; ST.files.push(x); draw();
    readPdf(f).then(function (r) { x.parsed.credits = r && r._credits || null; if (x.parsed.credits && ['sbcViking', 'sbcSilver', 'sbcLti', 'sbcOnboard', 'sbcFcv'].some(function (k) { return x.parsed.credits[k] != null; }) || (x.parsed.credits && x.parsed.credits.sbcCode)) stPreview(); }, function () {}); };
  W.lvStInvPick = function (i) { ST.files.forEach(function (x, j) { x.role = j === i ? 'invoice' : ''; }); draw(); };
  /* 1.11.32: the guest statement (client copy) is required before a booking is imported: the client receives it with the
     booking confirmation, together with the Viking T&C. The Viking invoice is optional, stays on the trip and is never emailed to the client. */
  function stNeed() { var inv = ST.files.some(function (f) { return f.role === 'invoice'; });
    var guest = ST.files.some(function (f) { return f.parsed && f.parsed.type === 'statement' && f.parsed.copy === 'client'; }); return { inv: inv, guest: guest, ok: guest }; }
  function stNeedHtml(n) { var li = function (ok, label) { return '<li class="' + (ok ? 'ok' : 'miss') + '">' + (ok ? ic('check', 14) : ic('alert', 14)) + ' ' + label + (ok ? ' <span class="mu">added</span>' : ' <b>needed</b>') + '</li>'; };
    return '<ul class="lv-stneed">' + li(n.guest, 'Guest statement (client copy)') + '</ul>'; }
  W.lvStNeedDlg = function () { var n = stNeed();
    dlg('Upload the guest statement', '<p>This booking can only be imported once the guest statement (client copy) is added. It is sent to the client with the booking confirmation, together with the Viking T&amp;C. The Viking invoice is optional and is never emailed to the client.</p>' + stNeedHtml(n) +
      '<div class="row" style="gap:8px;flex-wrap:wrap;margin-top:12px">' + (n.guest ? '' : '<label class="btn">Upload guest statement<input type="file" accept="application/pdf,.pdf" style="display:none" onchange="cl();lvStFiles(this.files)"></label>') +
      '</div>', 'Close', function () { cl(); }); };
  var baseStImport = W.lvStImport;
  /* 1.11.41 / 1.11.43: permission before an automation starts, in ONE wrapper so no path can skip it.
   * 1. Documents missing: nothing is imported. With Schedule ticked the automation question shows the missing list instead, with no import button.
   * 2. Schedule ticked: always ask first. Cancel saves nothing; "Import without automation" saves the booking only; Yes imports and schedules.
   * 3. Schedule not ticked: imports the booking only (no emails, no tasks). */
  var stImportChecked = baseStImport;
  function stUploadBtn(n) { return n.guest ? '' : '<label class="btn">Upload guest statement<input type="file" accept="application/pdf,.pdf" style="display:none" onchange="cl();lvStFiles(this.files)"></label>'; }
  W.lvStImport = function (schedule, b) { var self = this, args = arguments, n = stNeed(); if (ST.busy) return;
    if (!n.ok) {
      dlg(schedule ? 'Start the automation for this client?' : 'Upload the guest statement',
        '<p><b>Nothing was imported and nothing was scheduled.</b> This booking can only be imported once the guest statement (client copy) is added. ' +
        'The client receives it with the booking confirmation, together with the Viking T&amp;C. The agency statement and the Viking invoice are never emailed to the client.</p>' + stNeedHtml(n) +
        '<div class="row" style="gap:8px;flex-wrap:wrap;margin-top:12px">' + stUploadBtn(n) + '</div>', 'Close', function () { cl(); });
      return; }
    if (!schedule) return stImportChecked.call(self, false, b);
    var p = ST.preview || {}, k = p.counts || {}, sch = (p.schedule || []).filter(function (x) { return x.status !== 'skip'; }), first = sch[0];
    var nm = (k.send || 0) + (k.draft || 0) + (k.hold || 0);
    dlg('Start the automation for this client?', '<p>Confirming will schedule <b>' + nm + ' email' + (nm === 1 ? '' : 's') + '</b> and <b>' + (k.task || 0) + ' task' + ((k.task || 0) === 1 ? '' : 's') + '</b> from the <b>' + e(p.folder || '') + '</b> folder' + (first ? ', the first on <b>' + e(first.dateLabel) + '</b>' : '') + '.</p>' +
      '<ul class="lv-small" style="margin:8px 0 0 18px;padding:0">' +
      '<li><b>Yes, start the automation</b>: imports the booking and schedules the emails and tasks.</li>' +
      '<li><b>Import without automation</b>: still imports the trip, booking and contacts, but schedules no emails or tasks. You can start it later on the trip (Automation › Schedule).</li>' +
      '<li><b>Cancel</b>: saves nothing and schedules nothing.</li></ul>' +
      '<div class="row" style="gap:8px;flex-wrap:wrap;margin-top:12px"><button class="btn o" type="button" id="lvAutoNo">Import without automation</button></div>',
      'Yes, start the automation', function () { cl(); stImportChecked.call(self, 'yes', b); }); // only this button sends automationConfirmed
    var no = document.getElementById('lvAutoNo'); if (no) no.onclick = function () { cl(); ST.choices.schedule = false; stImportChecked.call(self, false, b); }; };
  function stNeedNotice() { if (S.pg !== 'stmt' || !ST.files.length) return; var m = document.getElementById('m'); var btn = m && m.querySelector('button[onclick^="lvStImport"]'); if (!btn) return;
    var n = stNeed(), box = document.getElementById('lvStNeed'); if (!box) { box = document.createElement('div'); box.id = 'lvStNeed'; btn.parentElement.insertBefore(box, btn); }
    if (n.ok) { box.remove(); btn.classList.remove('lv-blocked'); btn.disabled = false; btn.removeAttribute('aria-disabled'); btn.title = ''; return; } box.className = 'lv-stneed-box'; box.innerHTML = '<b>' + (n.ok ? 'Ready to import' : 'Before you import') + '</b>' + stNeedHtml(n) + (n.ok ? '' : '<button class="btn o s" type="button" onclick="lvStNeedDlg()">Add the missing documents</button>');
    btn.classList.toggle('lv-blocked', !n.ok); btn.disabled = !n.ok; btn.setAttribute('aria-disabled', n.ok ? 'false' : 'true'); btn.title = n.ok ? '' : 'Upload the guest statement first'; }

  /* 1.11.29: paste (Ctrl+V) or drag an image into an itinerary item: it is uploaded and becomes the item's photo — on trips and in Library templates. */
  var PASTED = { doc: null };
  function imgFromEvent(ev) { var dt = ev.clipboardData || ev.dataTransfer; if (!dt) return null; var fs = [].slice.call(dt.files || []);
    [].slice.call(dt.items || []).forEach(function (it) { if (it.kind === 'file' && /^image\//.test(it.type)) { var f = it.getAsFile(); if (f && fs.indexOf(f) < 0) fs.push(f); } });
    var f = fs.find(function (x) { return /^image\//.test(x.type); }); if (!f) return null;
    if (!f.name || f.name === 'image.png') { try { f = new File([f], 'pasted-' + new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-') + '.' + (f.type.split('/')[1] || 'png'), { type: f.type }); } catch (x) { /* older browsers keep the original name */ } } return f; }
  function imgTarget() { var ov = document.getElementById('ov'); if (!ov) return null; if (ov.querySelector('#eaimg')) return 'trip'; if (ov.querySelector('#li2') && ov.querySelector('#li5')) return 'tpl'; return null; }
  function takeImage(ev) { var where = imgTarget(); if (!where) return; var f = imgFromEvent(ev); if (!f) return; ev.preventDefault(); toast('Uploading the photo…');
    W.lvUploadPhoto(f, null).then(function (r) { var ov = document.getElementById('ov'); if (!ov) return;
      if (where === 'trip') { var u = ov.querySelector('#eaimgurl'); if (u) u.value = r.url; var pv = ov.querySelector('#eaimgprev'); if (pv) { if (pv.tagName === 'IMG') pv.src = r.url; else pv.innerHTML = '<img src="' + r.url + '" alt="" style="max-width:100%;max-height:160px;border-radius:8px">'; } }
      else { PASTED.doc = r.documentId; var lab = [].slice.call(ov.querySelectorAll('label')).find(function (l) { return l.textContent.trim() === 'Photo'; }); var row = lab && lab.nextElementSibling;
        if (row) { var old = row.querySelector('img, .mu'); var im = document.createElement('img'); im.className = 'lv-thumb lv-thumb-l'; im.src = r.url; im.alt = ''; if (old) old.replaceWith(im); else row.prepend(im); } }
      toast('Photo added. Save to keep it.'); }, function (x) { toast(errText(x)); }); }
  document.addEventListener('paste', takeImage, true);
  document.addEventListener('dragover', function (ev) { if (imgTarget() && ev.dataTransfer && [].slice.call(ev.dataTransfer.items || []).some(function (i) { return i.kind === 'file'; })) ev.preventDefault(); }, true);
  document.addEventListener('drop', function (ev) { if (imgTarget()) takeImage(ev); }, true);
  W.lvStCancel = function () { ST.files.forEach(stFree); W.lvStReset(); };
  function stShort(f) { var t = f.parsed || {}; if (f.role === 'invoice') return 'Viking invoice'; return t.type === 'statement' ? (t.copy === 'agency' ? 'Agency statement' : 'Guest statement') : t.type === 'gif' ? 'Guest information form' : f.name; }
  function stRestoreScroll() { setTimeout(function () { var a = document.getElementById('stPages'), b = document.getElementById('stFields'); if (a && ST.sp) a.scrollTop = ST.sp; if (b && ST.fp) b.scrollTop = ST.fp; }, 0); }
  /* 1.11.58: the import schedule summary says why steps are left out, each reason with its own count, and matches the "no client email" warning */
  function stSummary(k, sch, nSched) { var pl = function (n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }, nE = nSched + (k.hold || 0);
    var head = k.noEmail ? pl(nE, 'email') + ' saved as drafts until the client\'s email is added' + (k.task ? ' and ' + pl(k.task, 'task') : '')
      : pl(nE, 'email') + ' (' + (k.send || 0) + ' ready, ' + (k.draft || 0) + ' drafts to review' + (k.hold ? ', ' + k.hold + ' waiting for Next Trip Ideas' : '') + ') and ' + pl(k.task || 0, 'task');
    var f = sch.filter(function (x) { return x.status !== 'skip'; })[0]; if (f) head += ', the first on ' + e(f.dateLabel);
    var w = k.skipWhy || {}, parts = [];
    if (w.unticked) parts.push(pl(w.unticked, 'step') + ' unticked'); if (w.past) parts.push(w.past + ' date' + (w.past === 1 ? ' has' : 's have') + ' passed'); if (w.offAll) parts.push(pl(w.offAll, 'step') + ' turned off for every booking');
    if (w.noFinal) parts.push(w.noFinal + ' without a final payment date'); if (w.sent) parts.push(w.sent + ' already sent'); if (w.other) parts.push(w.other + ' left out for another reason');
    if (!parts.length && k.skip) parts.push(pl(k.skip, 'step') + ' left out');
    return head + (parts.length ? ' · ' + parts.join(' · ') + ' (see the schedule)' : ''); }

  function stmtPage() {
    if (!can('bookings.manage')) return hd('Import Viking statement') + '<div class="lv-page"><section class="cd lv-card">' + emp('file', 'You need permission to manage bookings', '') + '</section></div>';
    var head = hd('Import Viking statement', '', 'Guest statement (required), agency statement, guest information form and Viking invoice → contacts, trip, booking, itinerary and payments');
    var input = '<input type="file" accept="application/pdf,.pdf" multiple onchange="lvStFiles(this.files);this.value=\'\'">';
    if (ST.result) return head + '<div class="lv-page lv-fill">' + stResult(ST.result) + '</div>';
    if (!ST.files.length) return head + '<div class="lv-page lv-fill"><div class="lv-strow"><section class="cd lv-card lv-stpad"><label class="lv-drop" ondragover="event.preventDefault();this.classList.add(\'over\')" ondragleave="this.classList.remove(\'over\')" ondrop="lvStDrop(event)">' + ic('file', 22) +
      '<b>' + (ST.busy === 'read' ? 'Reading…' : 'Drop the Viking PDFs here') + '</b><span>or click to choose · guest statement (required), agency statement, guest information form, Viking invoice, terms</span>' + input + '</label></section><section class="cd lv-card lv-stpad"><h2 class="lv-h2">What happens</h2><ol class="lv-steps">' +
      ['LTI reads the PDF in your browser and shows it next to everything it read. Nothing is saved yet.', 'Fields that are not on the PDF stay empty and are highlighted, and so are fields LTI isn’t sure about. Fill them in or check them against the page.', 'Each guest is matched to an existing contact or becomes a new contact, with the address, phones, passport and emergency contact from the guest form.', 'Confirm and create makes or updates the trip and the booking, names the itinerary exactly as the cruise and links the Library itinerary with that name.', 'A $50 initial payment is recorded on the booking (record only: no card is charged). A revised statement updates the booking and never adds a second one.', 'The ship picks the workflow folder (RIVERS, OCEANS or EXPEDITIONS). Its emails and tasks are scheduled only if you tick the box.']
        .map(function (t) { return '<li>' + t + '</li>'; }).join('') + '</ol></section></div></div>';
    var cur = Math.min(ST.view || 0, ST.files.length - 1), cf = ST.files[cur]; stPdfPages(cf); var zoom = ST.zoom || 100;
    var tabs = '<div class="lv-imtabs" role="tablist">' + ST.files.map(function (f, i) { var ok = f.parsed.type === 'statement' || f.parsed.type === 'gif';
      return '<div class="lv-imtab' + (i === cur ? ' on' : '') + (ok ? '' : ' other') + '"><button role="tab" aria-selected="' + (i === cur) + '" title="' + e(f.name) + '" onclick="lvStView(' + i + ')"><b>' + e(stShort(f)) + '</b><span>' + e(f.parsed.bookingNumber ? '#' + f.parsed.bookingNumber : ok ? '' : f.role === 'invoice' ? 'kept on the trip' : 'attached only') + '</span></button><button class="ib" aria-label="Remove ' + e(f.name) + '" onclick="lvStRemove(' + i + ')">' + ic('x', 12) + '</button></div>'; }).join('') +
      '<label class="lv-imadd" title="Add a PDF">' + ic('plus', 13) + '<span>Add PDF</span>' + input + '</label></div>';
    var pages = !cf.file ? '<div class="em2">' + ic('file', 18) + '<b>No preview for this file</b><span class="mu lv-small">It was read when it was added to the trip’s documents.</span></div>'
      : cf.pdfError ? '<div class="em2">' + ic('warn', 18) + '<b>This PDF can’t be shown here</b><span class="mu lv-small">Open it from your computer to compare the fields.</span></div>'
      : cf.pages ? cf.pages.map(function (pg, i) { return '<img src="' + pg.url + '" width="' + Math.round(pg.w / 2) + '" height="' + Math.round(pg.h / 2) + '" alt="Page ' + (i + 1) + ' of ' + e(cf.name) + '" style="width:' + zoom + '%">'; }).join('')
      : '<div class="lv-loading"><span></span>Showing the PDF…</div>';
    var pdf = '<section class="cd lv-impdf" aria-label="The uploaded PDF">' + tabs + '<div class="lv-imtools"><span class="mu lv-small lv-ellipsis" title="' + e(cf.name) + '">' + e(cf.name) + (cf.pageCount ? ' · ' + cf.pageCount + ' page' + (cf.pageCount > 1 ? 's' : '') : '') + '</span><span class="lv-imzoom"><button class="ib" aria-label="Zoom out" onclick="lvStZoom(-25)"' + (zoom <= 75 ? ' disabled' : '') + '>−</button><span>' + zoom + '%</span><button class="ib" aria-label="Zoom in" onclick="lvStZoom(25)"' + (zoom >= 200 ? ' disabled' : '') + '>+</button></span></div>' +
      '<div class="lv-impages" id="stPages" onscroll="S.lv.st.sp=this.scrollTop">' + pages + '</div></section>';
    var p = ST.preview;
    if (!p && ST.creditUpd) { stRestoreScroll(); var cu = ST.creditUpd, cy = (cu.booking && cu.booking.currency) || 'USD', fm = function (v) { return v == null || v === '' ? '—' : typeof v === 'number' ? money2(v, cy) : e(String(v)); };
      var rows = [['Viking shipboard credit', 'sbcViking'], ['Applied', 'sbcApplied'], ['Remaining', 'sbcRemaining'], ['Purchased activities', 'sbcPurchased'], ['Viking promotion code', 'sbcCode'], ['Promotion', 'promo'], ['Status as of', 'statusAsOf']].map(function (x) { var o = cu.old[x[1]], n = cu['new'][x[1]], ch = JSON.stringify(o == null ? '' : o) !== JSON.stringify(n == null ? '' : n);
        return '<tr' + (ch ? ' style="background:#fff7e0"' : '') + '><td>' + x[0] + '</td><td>' + fm(o) + '</td><td>' + (ch ? '<b>' + fm(n) + '</b>' : fm(n)) + '</td></tr>'; }).join('');
      var gl = (cu.guests || []).map(function (g) { return '<li>' + e(g.name) + ': ' + money2(g.eligible || 0, cy) + ' (applied ' + money2(g.applied || 0, cy) + ', remaining ' + money2(g.remaining || 0, cy) + ')</li>'; }).join('');
      return head + '<div class="lv-page lv-fill"><div class="lv-imp">' + pdf + '<section class="cd lv-imside"><div class="lv-imfields"><section class="lv-imsec"><header><h3>Update shipboard credits</h3></header>' +
        '<p>Booking <b>' + e(cu.bookingNumber) + '</b> · ' + e(cu.booking.tripName || cu.booking.reference || '') + '. Only the shipboard credit and promotion fields change.</p>' +
        '<table class="tb lv-small" style="width:100%;table-layout:fixed;word-break:break-word"><thead><tr><th>Field</th><th>Now in LTI</th><th>From this PDF</th></tr></thead><tbody>' + rows + '</tbody></table>' + (gl ? '<ul class="lv-small">' + gl + '</ul>' : '') + '</section></div>' +
        '<footer class="lv-imfoot"><button class="btn o" onclick="lvStCancel()">Cancel</button><button class="btn" onclick="lvStCreditsApply(this)"' + (ST.busy ? ' disabled' : '') + '>Update credits</button></footer></section></div></div>'; }
    if (!p) { stRestoreScroll(); return head + '<div class="lv-page lv-fill"><div class="lv-imp">' + pdf + '<section class="cd lv-imside"><div class="lv-imfields">' + (ST.error ? '<div class="err" role="alert">' + e(ST.error) + '</div>' : '') + (ST.busy ? '<div class="lv-loading"><span></span>Reading the fields…</div>' : (!stDocs().length && !(ST.error && stPP().length) ? '<div class="err">' + (ST.files.some(function (f) { return f.parsed && f.parsed.scanned; }) ? 'This PDF has no text LTI can read: it looks like a scan or a photo. Use the PDF Viking sent by email (or download it again from Viking), then add it here.' : (ST.busy === 'credits' ? 'Reading the shipboard credits…' : 'None of these files is a Viking statement or guest information form. Add one to continue.')) + '</div>' : '')) + '</div><footer class="lv-imfoot"><button class="btn o" onclick="lvStCancel()">Cancel</button></footer></section></div></div>'; }
    var b = p.booking, c = ST.choices, ccy = b.currency || 'USD', miss = b.missing || [], unc = b.uncertain || [], conf = {}; (b.conflicts || []).forEach(function (x) { conf[x.field] = x; });
    var flag = function (k) { return !k ? '' : miss.indexOf(k) >= 0 ? 'miss' : unc.indexOf(k) >= 0 ? 'unc' : ''; };
    var note = function (k) { var x = conf[k]; if (x) return 'The guest form says ' + (/Date$/.test(k) ? fmtIso(x.form) : x.form) + '. The statement’s value is used; change it if the form is right.';
      if (miss.indexOf(k) >= 0) return 'Not on the PDF. Fill it in if you have it.'; if (unc.indexOf(k) >= 0) return k === 'total' ? 'The guests’ grand totals add up to a different amount. Check it against the PDF.' : k === 'commission' ? 'The guests’ commissions add up to a different amount. Check it against the PDF.' : 'Check this against the PDF.'; return ''; };
    var tag = function (fl) { return fl ? ' <i class="lv-imtag ' + fl + '">' + (fl === 'miss' ? 'Empty' : 'Check') + '</i>' : ''; };
    var F = function (k, label, v, type, cls, hint) { var fl = flag(k), n = note(k) || hint || ''; return '<label class="lv-imf' + (fl ? ' ' + fl : '') + (cls ? ' ' + cls : '') + '"><span>' + label + tag(fl) + '</span><input' + (type ? ' type="' + type + '"' : '') + (type === 'number' ? ' step="0.01" inputmode="decimal"' : '') + ' value="' + e(v == null ? '' : v) + '" onchange="lvStEdit(\'' + k + '\',this.value)">' + (n ? '<em>' + e(n) + '</em>' : '') + '</label>'; };
    var R = function (k, label, v, cls, hint) { var fl = flag(k), n = note(k) || hint || ''; return '<div class="lv-imf ro' + (fl ? ' ' + fl : '') + (cls ? ' ' + cls : '') + '"><span>' + label + tag(fl) + '</span><b>' + (v === '' || v == null ? '<span class="mu">—</span>' : v) + '</b>' + (n ? '<em>' + e(n) + '</em>' : '') + '</div>'; };
    var M = function (v) { return v == null ? '' : e(money2(v, ccy)); };
    var nFlags = miss.length + unc.length;
    // Booking
    var tm = p.trip.match, tripSel = c.tripId < 0 ? (tm ? tm.id : 0) : c.tripId;
    var booking = (p.mode === 'update' ? (function () { var cg = p.changes || [], fv = function (k, v) { return v === null || v === undefined || v === '' ? '—' : k === 'tripMate' ? (v === 'bought' ? 'Bought' : v === 'declined' ? 'Declined' : e(v)) : k === 'achPct' ? e(v) + '%' : k === 'sbcCode' ? e(v) : money2(v, ccy); };
      return '<section class="lv-imsec"><header><h3>What changes on ' + e((p.existingBooking && p.existingBooking.reference) || 'the booking') + '</h3></header>' + (cg.length ? '<table class="tb lv-small" style="width:100%;table-layout:fixed;word-break:break-word"><thead><tr><th>Field</th><th>Now in LTI</th><th>After this import</th></tr></thead><tbody>' + cg.map(function (c) { return '<tr style="background:#fff7e0"><td>' + e(c.label) + '</td><td>' + fv(c.field, c.old) + '</td><td><b>' + fv(c.field, c['new']) + '</b>' + (c.source && c.source !== 'Not found in the uploaded PDFs' ? '<br><span class="mu">From: ' + e(c.source) + '</span>' : '') + '</td></tr>'; }).join('') + '</tbody></table>' : '<p class="mu lv-small">Protection, discounts and credits stay the same.</p>') +
        (stPP().length ? '<p class="mu lv-small">Only the shipboard credits should change? Remove the statements and keep the Pre-Purchased Items PDF: “Update credits” changes only those fields, with no import and no automation.</p>' : '') + '</section>'; })() : '') + '<section class="lv-imsec"><header><h3>Booking</h3><span class="mu lv-small">' + (p.mode === 'update' ? 'Already in LTI' + (p.existingBooking && p.existingBooking.reference ? ' as ' + e(p.existingBooking.reference) : '') + ' · will be updated' : 'New booking') + '</span><span style="flex:1"></span><span class="pl ' + (/confirm/i.test(b.status) ? 'Confirmed' : 'Draft') + '">' + e(b.status || (b.hasStatement ? 'Status not shown' : 'Guest form only')) + '</span></header><div class="lv-imgrid">' +
      R('bookingNumber', 'Booking number', e(b.bookingNumber)) + F('ship', 'Ship', b.ship) + F('cruiseName', 'Cruise name', b.cruiseName, '', 'span2') +
      F('embarkDate', 'Sails' + (b.embarkPort ? ' from ' + e(b.embarkPort) : ''), b.embarkDate, 'date') + F('disembarkDate', 'Returns' + (b.disembarkPort ? ' to ' + e(b.disembarkPort) : ''), b.disembarkDate, 'date') + R('', 'Nights', b.nights ? e(b.nights) : '') + R('', 'Trip dates', frange(b.start, b.end), '', b.start && b.embarkDate && b.start !== b.embarkDate ? 'Includes the flights and extensions on the statement.' : '') +
      F('stateroom', 'Cabin', b.stateroom) + F('category', 'Category', b.category, '', 'span2') + R('', 'Booked with Viking', b.bookingDate ? fmtIso(b.bookingDate) : '') +
      '<label class="lv-imf span2"><span>Trip</span><select onchange="lvStTrip(this.value)">' + (tm ? '<option value="' + tm.id + '"' + (tripSel === tm.id ? ' selected' : '') + '>Add to ' + e(tm.name) + ' (' + frange(tm.start, tm.end) + ')</option>' : '') + '<option value="0"' + (tripSel === 0 ? ' selected' : '') + '>Create a new trip</option>' + ((p.trip && p.trip.archived) || []).filter(function (x) { return !tm || x.id !== tm.id; }).map(function (x, i, all) { return (i === 0 ? '<optgroup label="Archived (reopen)">' : '') + '<option value="' + x.id + '"' + (tripSel === x.id ? ' selected' : '') + '>Reopen ' + e(x.name) + ' (' + e(x.status) + ', ' + frange(x.start, x.end) + ')</option>' + (i === all.length - 1 ? '</optgroup>' : ''); }).join('') + '</select>' + (tripSel > 0 && ((p.trip && p.trip.archived) || []).some(function (x) { return x.id === tripSel; }) ? '<em>This archived trip is reopened and updated. Its stopped emails are not restarted unless you schedule them.</em>' : '') + '</label>' +
      (tripSel === 0 ? '<label class="lv-imf span2"><span>New trip name</span><input value="' + e(c.tripName || p.trip.suggestedName) + '" onchange="S.lv.st.choices.tripName=this.value"></label>' : '') + '</div></section>';
    // Guests
    if (!ST.allContacts && !ST.allLoading) { ST.allLoading = true; api('GET', '/contacts?perPage=200').then(function (d) { ST.allContacts = (d.items || []).map(function (x) { return { id: x.id, name: ((x.firstName || '') + ' ' + (x.lastName || '')).trim() }; }).sort(function (a, b) { return a.name.localeCompare(b.name); }); draw(); }, function () { ST.allContacts = []; }); }
    var guests = '<section class="lv-imsec"><header><h3>Guests</h3><span class="mu lv-small">' + p.guests.length + ' on the ' + (b.hasStatement ? 'statement' : 'guest form') + '</span></header>' + p.guests.map(function (g) {
      var sel = c.guests[g.index] !== undefined ? c.guests[g.index] : (g.skipped ? -2 : (g.match ? g.match.id : 0));
      var badge = sel === -2 ? '<span class="lv-imbadge out">Left out' + (g.skipped && g.skipWhy ? ' · ' + e(g.skipWhy) : '') + '</span>' : sel > 0 ? '<span class="lv-imbadge ok">' + ic('ok', 11) + ' Matched to existing contact</span>' : '<span class="lv-imbadge new">New contact</span>';
      var em = g.email ? e(g.email) : g.emailSeen ? '<span class="lv-down">Cut off on the form: “' + e(g.emailSeen) + '”</span>' : '';
      var row = function (l, v, fl) { return '<div class="lv-imkv' + (fl ? ' unc' : '') + '"><span>' + l + '</span><b>' + (v || '<span class="mu">—</span>') + '</b></div>'; };
      var fares = g.cruiseFare != null ? M(g.cruiseFare) + (g.cruiseTotal != null && g.cruiseTotal !== g.cruiseFare ? ' → ' + M(g.cruiseTotal) + ' after discounts' : '') + (g.airTotal ? ' · air ' + M(g.airTotal) : '') + (g.total != null ? ' · total ' + M(g.total) : '') + (g.commission != null ? ' · commission ' + M(g.commission) : '') : '';
      return '<div class="lv-imguest' + (sel === -2 ? ' out' : '') + '"><div class="lv-imguest-h"><b>' + e(g.name) + '</b>' + badge + '</div><div class="lv-imkvs">' + row('Email', em, !g.email && g.emailSeen) + row('Phone', e(g.phone || '')) + row('Address', e(g.address || '')) + row('Passport', e(g.passport || '')) + row('Emergency contact', g.emergency ? e(g.emergency.name + (g.emergency.relationship ? ' (' + g.emergency.relationship + ')' : '') + (g.emergency.phone ? ' ' + g.emergency.phone : '')) : '') + (fares ? row('Fare', fares) : '') + '</div>' +
        (!g.email && g.emailSeen ? '<p class="lv-imnote">The email is cut off on the guest form, so it is not saved. Add the full address to the contact after import.</p>' : (!g.email && !(g.match && g.match.email) && b.hasStatement && !p.guests.some(function (x) { return x.email; }) ? '<p class="lv-imnote mu">Statements don’t list guest emails or phones. Add the guest information form to fill them in.</p>' : '')) +
        (g.wasDeleted ? '<p class="lv-imnote" style="background:#fff8e6;border:1px solid #e0a800;border-radius:6px;padding:6px 8px">This guest was deleted from LTI before. A new contact is created; choose “Don’t add this guest” to leave them out.</p>' : '') +
        '<label class="lv-imf"><span>Contact</span><select aria-label="Contact for ' + e(g.name) + '" onchange="lvStGuest(' + g.index + ',this.value)">' +
        (g.match ? '<option value="' + g.match.id + '"' + (sel === g.match.id ? ' selected' : '') + '>Use ' + e(g.match.name) + (g.match.email ? ' (' + e(g.match.email) + ')' : '') + '</option>' : '') + '<option value="0"' + (sel === 0 ? ' selected' : '') + '>Create a new contact</option><option value="-2"' + (sel === -2 ? ' selected' : '') + '>Don’t add this guest' + (g.skipped ? ' (' + e(g.skipWhy || 'left out last time') + ')' : '') + '</option>' +
        ((ST.allContacts || []).filter(function (x) { return !g.match || x.id !== g.match.id; }).length ? '<optgroup label="Use another contact">' + ST.allContacts.filter(function (x) { return !g.match || x.id !== g.match.id; }).map(function (x) { return '<option value="' + x.id + '"' + (sel === x.id ? ' selected' : '') + '>' + e(x.name) + '</option>'; }).join('') + '</optgroup>' : '') + '</select></label></div>'; }).join('') +
      '<label class="lv-imf"><span>Referred by (optional)</span><input id="stRef" list="stRefList" placeholder="Client or staff who referred them" value="' + e(c.refText || '') + '" onfocus="lvStRefLoad()" onchange="lvStRef(this.value)"><datalist id="stRefList"></datalist></label></section>';
    // Money
    var fareSum = 0, fareN = 0; p.guests.forEach(function (g) { var v = g.cruiseTotal != null ? g.cruiseTotal : g.cruiseFare; if (v != null) { fareSum += v; fareN++; } });
    var rates = b.commissionRates && Object.keys(b.commissionRates).length ? Object.keys(b.commissionRates).map(function (k) { return b.commissionRates[k] + '% ' + ({ cruise: 'cruise fare', air: 'air', 'add-ons': 'add-ons' }[k] || k); }).join(', ') : '';
    var src = b.commissionSource === 'statement' ? 'The statement' : b.commissionSource === 'supplier' ? e(b.commissionRate + '% of the cruise fare ' + money2(b.commissionBase, ccy)) : b.commissionSource === 'entered' ? 'Typed here' : b.commissionSource === 'rates' && b.commissionParts ? e([[b.commissionParts.rates.cruise, 'cruise fare', b.commissionParts.cruise], [b.commissionParts.rates.air, 'air', b.commissionParts.air], [b.commissionParts.rates['add-ons'], 'add-ons', b.commissionParts.addOns]].filter(function (x) { return Number(x[2]) > 0; }).map(function (x) { return x[0] + '% of ' + x[1] + ' ' + money2(x[2], ccy); }).join(' + ')) : ''; /* 1.11.53 */
    var ip = p.initialPayment || {};
    var money = '<section class="lv-imsec"><header><h3>Money</h3><span class="mu lv-small">' + e(ccy) + '</span></header><div class="lv-imgrid">' +
      R('', 'Cruise fares', fareN ? M(fareSum) : '', '', fareN ? fareN + ' guest' + (fareN > 1 ? 's' : '') + ', after discounts' : '') + F('taxes', 'Taxes and port charges', b.taxes, 'number', b.taxes == null ? 'quiet' : '', b.taxes == null ? 'Not printed on this statement. Viking fares usually include them.' : '') + F('total', 'Grand total', b.total, 'number', '', 'All guests, as on the statement') +
      F('paid', 'Payments made to Viking', b.paid, 'number') + F('deposit', 'Deposit required', b.deposit, 'number', '', 'Viking’s “Deposit Amount” on the statement. What was actually paid is in Payments made to Viking (an eCheck/ACH deposit is 2% less, e.g. $49.00 for $50.00).') + R('', 'Balance due', b.balance != null ? M(b.balance) : '', '', b.balance != null && b.balance <= 0.005 && b.paid ? 'Fully paid. No final payment reminders are sent.' : '') +
      F('finalPaymentDate', 'Final payment due', b.finalPaymentDate, 'date') + F('commission', 'Commission', b.commission, 'number') + R('', 'Commission rate', e(rates), '', src ? 'From: ' + src.replace(/<[^>]+>/g, '') : (b.copy === 'client' ? 'A guest statement shows no commission. Type it in, or set Viking’s rate under Suppliers.' : '')) +
      (function () { var pct = Number(b.advisorSharePct), adv = b.commission ? Math.round(b.commission * pct) / 100 : null, opts = (p.advisors || []).map(function (a) { return '<option value="' + a.id + '"' + (Number(b.advisorId) === a.id ? ' selected' : '') + '>' + e(a.name) + '</option>'; }).join('');
        return '<div class="lv-imf span2 lv-split"><span>Advisor and split</span><div class="lv-splitrow"><select aria-label="Advisor for this booking" onchange="lvStEdit(\'advisorId\',Number(this.value))">' + (b.advisorId ? '' : '<option value="">Choose the advisor…</option>') + opts + '</select>' +
          '<label class="lv-pct"><input type="number" min="0" max="100" step="1" inputmode="decimal" aria-label="Advisor share in percent" value="' + e(pct) + '" onchange="lvStEdit(\'advisorSharePct\',this.value)"><b>%</b></label></div>' +
          '<em>' + (adv != null ? 'Advisor ' + e(M(adv)) + ' · agency ' + e(100 - pct) + '% ' + e(M(Math.round((b.commission - adv) * 100) / 100)) + '. ' : '') + (Number(b.advisorShareDefault) !== pct ? 'Changed from the agency default of ' + e(Number(b.advisorShareDefault)) + '% for this booking only. ' : 'Agency default. ') + (b.attention ? (b.advisorFromStatement ? 'From “Attention: ' + e(b.attention) + '”.' : 'No staff member matches “' + e(b.attention) + '”: choose the advisor.') : '') + '</em></div>'; })() + '</div>' +
      (b.hasStatement ? '<div class="lv-imauto">' + ic('ok', 13) + (ip.already ? ' <span><b>Initial payment (auto) ' + e(money2(Number(ip.already.amount), ccy)) + '</b> was recorded on ' + fmtIso(ip.already.receivedOn) + '. It is not added again.</span>' : (ip.willRecord === false || ip.skipped ? ' <span><b>No initial payment (auto).</b> ' + e(ip.skipped || 'Nothing is left to pay on the grand total.') + '</span>' : ' <span><b>Initial payment (auto) ' + e(money2(Number(ip.amount || 50), ccy)) + '</b> will be recorded on the booking today and counted in Paid. Record only: no card is charged and nothing is sent.</span>')) + '</div>' : '') + '</section>';
    // 1.11.33: travel protection, eCheck/ACH discount, shipboard credits, who gets the emails
    var sbc = b.sbc || {}, achTxt = b.achTaken ? 'Already taken off by Viking: E-Check discount ' + money2(b.achDiscount, ccy) + (b.grossTotal != null ? ' off the gross total ' + money2(b.grossTotal, ccy) : '') + '. The grand total above is after the discount, so it is not taken off again.' : b.achAmount != null ? 'Off the grand total. Grand total by eCheck/ACH: ' + money2(b.achAmount, ccy) + (b.achBalance != null ? ' · balance ' + money2(b.achBalance, ccy) : '') : (b.achPct ? '' : 'Not on this statement. Type the % if Viking offers it.');
    // 1.11.45: every field says where its value came from; a field the PDFs do not have is highlighted
    var cs = b.creditSrc || {}, cd = b.credits || {}, NF = 'Not found in the uploaded PDFs';
    var srcOf = function (k) { var x = cs[k]; return !x ? '' : x === NF ? NF : 'From: ' + x; };
    var G = function (k, label, v, type, more) { return F(k, label, v, type, cs[k] === NF ? 'lv-nf' : '', [srcOf(k), more].filter(Boolean).join('. ')); };
    var tmG = (cd.tripMateGuests || []).filter(function (g) { return g.status; }).map(function (g) { return g.name.replace(/^(MR|MRS|MS|MISS|DR)\.?\s+/i, '') + ': ' + (g.status === 'bought' ? 'bought' + (g.amount ? ' ' + money2(g.amount, ccy) : '') : 'declined'); }).join(' · ');
    var sbG = (cd.sbcGuests || []).map(function (g) { return g.name.replace(/^(MR|MRS|MS|MISS|DR)\.?\s+/i, '') + ' ' + money2(g.eligible || 0, ccy) + ' (applied ' + money2(g.applied || 0, ccy) + ', remaining ' + money2(g.remaining || 0, ccy) + ')'; }).join(' · ');
    var sbMore = (sbG ? sbG + '. ' : '') + (cd.sbcRemaining != null ? 'Applied ' + money2(cd.sbcApplied || 0, ccy) + ', remaining ' + money2(cd.sbcRemaining, ccy) + (cd.sbcPurchased ? ', purchased activities ' + money2(cd.sbcPurchased, ccy) : '') + (cd.statusAsOf ? ' (status as of ' + fmtIso(cd.statusAsOf) + ')' : '') : '');
    var pr = cd.promo, prMore = (pr && pr.description ? pr.code + ': ' + pr.description + (pr.shared != null ? ' · Shared ' + (pr.shared ? 'Yes' : 'No') : '') + (pr.complimentary != null ? ' · Complimentary ' + (pr.complimentary ? 'Yes' : 'No') : '') : '') + ((cd.fareCodes || []).length ? (pr && pr.description ? '. ' : '') + 'On the fare: ' + cd.fareCodes.join(', ') : '');
    var ruleLink = can('staff.manage') ? '<button class="btn o s" type="button" onclick="lvCreditRules()">LTI credit rules…</button>' : '';
    var extras = '<section class="lv-imsec"><header><h3>Protection, discounts and credits</h3>' + ruleLink + '</header><div class="lv-imgrid">' +
      '<label class="lv-imf span2' + (cs.tripMate === NF ? ' lv-nf' : '') + '"><span>Viking travel protection (TripMate)</span><select onchange="lvStEdit(\'tripMate\',this.value)">' + [['', 'Not on the statement / not decided'], ['bought', 'Bought: Viking TripMate'], ['declined', 'Declined']].map(function (o) { return '<option value="' + o[0] + '"' + ((b.tripMate || '') === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select><em>' + e([srcOf('tripMate'), tmG].filter(Boolean).join('. ')) + (srcOf('tripMate') || tmG ? '. ' : '') + (b.tripMate === 'bought' ? 'The travel insurance emails are skipped and the booking confirmation shows Viking TripMate.' : 'When bought, the travel insurance emails are skipped.') + '</em></label>' +
      G('achPct', 'eCheck/ACH discount (%)', b.achPct, 'number', achTxt) +
      G('sbcViking', 'Viking shipboard credit', sbc.viking, 'number', sbMore) + G('sbcSilver', 'Silver beverage package and gratuities', sbc.silver, 'number', 'Leave it empty if the PDFs do not print it.') + G('sbcCode', 'Viking promotion code', sbc.vikingCode || '', 'text', prMore) +
      G('sbcLti', 'LTI shipboard credit', sbc.lti, 'number') + G('sbcOnboard', 'New onboard booking credit', sbc.onboard, 'number') +
      G('sbcFcv', 'LTI FCV', sbc.fcv, 'number', 'Luxury Travel Institute Feature Cruise Venture') +
      '<label class="lv-imf span2 lv-check"><span>Emails go to</span><span><input type="checkbox"' + (b.emailAll !== false ? ' checked' : '') + ' onchange="lvStEdit(\'emailAll\',this.checked)"> Every traveller with an email (not just the primary)</span></label>' +
      '</div></section>';
    // 1.11.32: the Viking invoice is optional; it is saved on the trip (Invoices & receipts) and never emailed to the client
    var invF = ST.files.filter(function (f) { return f.role === 'invoice'; })[0], others = ST.files.map(function (f, i) { return { f: f, i: i }; }).filter(function (x) { return !x.f.parsed || (['statement', 'gif', 'prepurchased'].indexOf(x.f.parsed.type) < 0 && !x.f.parsed.scanned); }); // 1.11.46: never a statement, guest form or shipboard credits page
    var gst = ST.files.some(function (f) { return f.parsed && f.parsed.type === 'statement' && f.parsed.copy !== 'agency'; });
    var invoice = '<section class="lv-imsec' + (invF ? '' : ' quiet') + '"><header><h3>Viking invoice</h3></header><div class="lv-imgrid">' + (invF
      ? '<div class="lv-imf full ro"><span>Invoice</span><b>' + ic('ok', 12) + ' ' + e(invF.name) + '</b><em>Saved on the trip under Invoices &amp; receipts for your records. It is <b>not</b> emailed to the client. ' + e((p.guests[0] || {}).name || 'The client') + ' gets ' + (gst ? 'the guest statement' : 'the guest statement (upload the guest copy too; none yet)') + ' and the Viking terms with the booking confirmation. The agency statement is never attached: it shows the commission.</em></div>'
      : '<div class="lv-imf full"><span>Upload the Viking invoice</span><label class="btn o s lv-upbtn">' + ic('plus', 12) + ' Choose the invoice PDF<input type="file" accept="application/pdf,.pdf" onchange="lvStInvoice(this.files);this.value=\'\'"></label>' +
        (others.length ? '<em>Or mark one of the added PDFs: ' + others.map(function (x) { return '<button class="lnk" onclick="lvStInvPick(' + x.i + ')">' + e(x.f.name) + '</button>'; }).join(' · ') + '</em>' : '<em>Optional. It is kept on the trip for your records and never emailed to the client.</em>') + '</div>') +
      (invF ? '<div class="lv-imf full"><button class="lnk" onclick="lvStInvPick(-1)">This is not the invoice</button></div>' : '') + '</div></section>';
    // Itinerary match
    var chosen = p.templateChosen, linked = c.templateId > 0 ? chosen : (c.templateId === -1 ? p.template : null), cands = (p.templateCandidates || []).filter(function (t) { return !p.template || t.id !== p.template.id; }), sugg = p.templateSuggestions || [];
    var opts = [].concat(cands, sugg, ST.tplOpts || []).filter(function (t, i, a) { return (!p.template || t.id !== p.template.id) && a.findIndex(function (u) { return u.id === t.id; }) === i; });
    var itin = '<section class="lv-imsec' + (!linked && b.hasStatement && c.templateId !== 0 ? ' flagged' : '') + '"><header><h3>Itinerary match</h3></header><div class="lv-imgrid">' +
      R('', 'Itinerary name', e(b.cruiseName || ''), 'full', 'Named exactly as the cruise on the statement.') +
      '<div class="lv-imf full' + (!linked && b.hasStatement && c.templateId !== 0 ? ' unc' : '') + '"><span>Library itinerary' + (!linked && b.hasStatement && c.templateId !== 0 ? tag('unc') : '') + '</span>' +
      (linked ? '<b>' + ic('ok', 12) + ' ' + e(linked.title) + '</b><em>' + (c.templateId > 0 ? 'Chosen by you.' : 'Same name as the cruise' + (b.embarkPort ? ', ' + e(b.embarkPort) + ' to ' + e(b.disembarkPort || '') : '') + '. Its days, excursions and photos come with it.') + '</em>'
        : c.templateId === 0 ? '<b class="mu">None: the trip keeps only the statement’s days</b>'
        : '<b class="lv-down">No Library itinerary is named “' + e(b.cruiseName || '') + '”' + (cands.length ? ' for this route' : '') + '</b><em>' + (cands.length ? 'Same name, other route: pick one only if it is the right sailing.' : sugg.length ? 'The closest name is below. Check it before you use it.' : 'Search the Library below, or leave the trip without one.') + '</em>') +
      '<select aria-label="Library itinerary" onchange="lvStTpl(this.value)"><option value="-1"' + (c.templateId === -1 ? ' selected' : '') + '>' + (p.template ? 'Use ' + e(p.template.title) : 'Choose a Library itinerary…') + '</option>' +
        opts.map(function (t) { return '<option value="' + t.id + '"' + (c.templateId === t.id ? ' selected' : '') + '>' + e(t.title) + '</option>'; }).join('') + '<option value="0"' + (c.templateId === 0 ? ' selected' : '') + '>Don’t link a Library itinerary</option></select>' +
      '<input type="search" aria-label="Search the Library itineraries" placeholder="Search the Library (e.g. ' + e((b.cruiseName || 'Rhine Getaway').split(/\s+/).slice(0, 2).join(' ')) + ')" oninput="lvStTplQ(this.value)"></div></div></section>';
    // Workflow folder
    var k = p.counts || {}, sch = p.schedule || [], nSched = (k.send || 0) + (k.draft || 0);
    var wf = '<section class="lv-imsec"><header><h3>Workflow folder</h3></header><div class="lv-imgrid">' +
      '<label class="lv-imf span2"><span>Folder</span><select onchange="lvStFolder(this.value)">' + ['EXPEDITIONS', 'RIVERS', 'OCEANS'].map(function (f) { return '<option value="' + f + '"' + (p.folder === f ? ' selected' : '') + '>' + f + (p.folders && p.folders[f] ? ' · ' + p.folders[f] + ' steps' : '') + '</option>'; }).join('') + '</select><em>' + e(b.ship || 'The ship') + ' is ' + ({ RIVERS: 'a river', OCEANS: 'an ocean', EXPEDITIONS: 'an expedition' }[p.folder] || 'a') + ' ship.</em></label>' +
      '<label class="lv-imf"><span>Most emails a day per client</span><input type="number" min="1" max="20" value="' + c.perDay + '" onchange="lvStPerDay(this.value)"></label>' +
      (p.emailAdvisor && sch.length ? '<div class="lv-imf full ro' + (p.emailAdvisor.phone ? '' : ' unc') + '"><span>Emails signed by</span><b>' + e(p.emailAdvisor.name || '—') + (p.emailAdvisor.phone ? ' · ' + e(p.emailAdvisor.phone) : ' · <span class="lv-down">no phone number</span>') + '</b><em>' + (p.emailAdvisor.phone ? 'Their name and phone go under each email and wherever the text asks for a phone number.' : 'Add a phone number to this advisor in Staff. Until then the emails are saved as drafts.') + '</em></div>' : '') + '</div>' +
      (sch.length ? '<label class="lv-imcheck"><input type="checkbox"' + (c.schedule ? ' checked' : '') + ' onchange="lvStSchedule(this.checked)"><span><b>Schedule the ' + e(p.folder) + ' emails and tasks when I confirm</b><em>' + stSummary(k, sch, nSched) + '. Nothing is queued unless this is ticked.</em></span></label>' +
        '<details class="lv-imsched"' + (ST.schedOpen ? ' open' : '') + ' ontoggle="S.lv.st.schedOpen=this.open"><summary>Show the schedule</summary><table class="t2" data-nopaging="1"><thead><tr><th>When</th><th>Step</th><th>Status</th><th>Send</th></tr></thead><tbody>' + sch.map(function (s) { return '<tr title="' + e(s.rule) + '"><td class="lv-nowrap">' + e(s.dateLabel) + '</td><td><b>' + e(s.type === 'task' ? 'Task: ' + s.subject : s.subject || s.name) + '</b><span class="mu lv-small lv-block">' + e((s.rule || '').replace(/,\s*\d{1,2}:\d{2}\s*[AP]M.*$/, '').replace(/^./, function (c) { return c.toUpperCase(); })) + (s.type === 'task' && s.assigneeName ? ' · for ' + e(s.assigneeName) : '') + (s.reason ? ' · ' + e(s.reason) : '') + '</span></td><td>' + stPill(s.status) + '</td><td class="lv-nowrap">' + stSendCell(s) + '</td></tr>'; }).join('') + '</tbody></table></details>' : '<p class="lv-imnote mu">No emails to schedule in this folder.</p>') + '</section>';
    var warn = p.warnings.filter(function (w) { return !/No Library itinerary/.test(w); });
    var top = (nFlags || warn.length ? '<div class="lv-imsum">' + (nFlags ? '<p><b>' + nFlags + ' field' + (nFlags > 1 ? 's' : '') + ' to check</b> · highlighted below</p>' : '') + warn.map(function (w) { return '<p>' + ic('warn', 12) + ' ' + e(w) + '</p>'; }).join('') + '</div>' : '<div class="lv-imsum ok"><p>' + ic('ok', 12) + ' Every field was read. Check them against the PDF, then confirm.</p></div>');
    var side = '<section class="cd lv-imside" aria-label="What LTI read"><div class="lv-imfields" id="stFields" onscroll="S.lv.st.fp=this.scrollTop">' + top + booking + guests + money + extras + invoice + itin + wf + '</div>' +
      '<footer class="lv-imfoot">' + (ST.error ? '<div class="err" role="alert">' + e(ST.error) + '</div>' : '') + (ST.busy === 'preview' ? '<span class="mu lv-small">Updating…</span>' : '') + '<span style="flex:1"></span><button class="btn o" onclick="lvStCancel()"' + (ST.busy === 'import' ? ' disabled' : '') + '>Cancel</button>' +
      '<button class="btn g1" onclick="lvStImport(!!S.lv.st.choices.schedule,this)"' + (ST.busy ? ' disabled' : '') + '>' + (p.mode === 'update' ? 'Confirm and update' : 'Confirm and create') + '</button></footer></section>';
    stRestoreScroll();
    return head + '<div class="lv-page lv-fill"><div class="lv-imp">' + pdf + side + '</div></div>';
  }
  function stResult(r) { var s = r.schedule, list = function (a) { return a && a.length ? a.map(e).join(', ') : 'none'; };
    var gif = ST.files.some(function (f) { return f.parsed && f.parsed.type === 'gif'; });
    return '<div class="lv-strow"><section class="cd lv-card lv-stpad"><h2 class="lv-h2">' + ic('ok', 16) + (r.bookingCreated ? ' Booking imported' : ' Booking updated') + '</h2>' + (r.tripId ? '<div class="lv-autobar' + (gif ? ' ok' : '') + '" style="margin:8px 0">' + (gif ? 'The guest information form filled in the travelers’ birth dates and home state.' : 'Upload the guest information form too, to fill in birth dates for the insurance quote.') + ' <button class="btn o s" onclick="lvInsQuote(' + Number(r.tripId) + ')">Get Travel Insured quote</button></div>' : '') + '<ul class="lv-stdone">' +
      '<li><b>Trip:</b> ' + e(r.tripName) + (r.tripCreated ? ' (new)' : ' (updated)') + '</li><li><b>Booking (PNR):</b> ' + (r.bookingCreated ? 'created' : 'updated') + '</li>' +
      '<li><b>Contacts created:</b> ' + list(r.contactsCreated) + '</li><li><b>Contacts updated:</b> ' + list(r.contactsUpdated) + '</li>' +
      '<li><b>Itinerary:</b> ' + (r.itinerary && r.itinerary.days ? (r.itinerary.name ? '“' + e(r.itinerary.name) + '”, ' : '') + r.itinerary.days + ' days, ' + r.itinerary.items + ' items' + (r.template ? ' · linked to the Library itinerary “' + e(r.template) + '”' + (r.itinerary.libraryItems ? ' (' + r.itinerary.libraryItems + ' excursions from it)' : '') : ' · no Library itinerary linked') : e((r.itinerary && r.itinerary.note) || 'unchanged')) + '</li>' +
      (r.initialPayment ? '<li><b>Initial payment (auto):</b> ' + (r.initialPayment.skipped ? 'none. ' + e(r.initialPayment.skipped) : e(money2(Number(r.initialPayment.amount), 'USD')) + (r.initialPayment.created ? ' recorded on the booking, ' + fmtIso(r.initialPayment.receivedOn) : ' already recorded on ' + fmtIso(r.initialPayment.receivedOn) + ', not added again')) + '</li>' : '') +
      ((r.guestsLeftOut || []).length ? '<li><b>Guests left out:</b> ' + e(r.guestsLeftOut.map(function (n) { return n.replace(/\b\w/g, function (ch) { return ch.toUpperCase(); }); }).join(', ')) + ' (they stay out on later imports of this booking)</li>' : '') +
      '<li><b>Documents attached:</b> ' + (r.attached || 0) + (r.alreadyAttached ? ' · ' + r.alreadyAttached + ' already on the trip' : '') + (r.attachFailed ? ' · <span class="lv-down">' + r.attachFailed + ' failed</span>' : '') + '</li>' +
      (r.attach && r.attach.confirmationEmailId ? '<li><b>Booking confirmation:</b> ' + (r.attach.guestStatementAttached ? 'the guest statement and the Viking terms are attached' : 'the Viking terms are attached; <span class="lv-down">no guest statement on the trip yet</span>') + '. The Viking invoice is not attached.</li>' : '') + (r.attach && r.attach.invoiceKept ? '<li><b>Viking invoice:</b> saved on the trip under Invoices &amp; receipts (not emailed to the client).</li>' : '') +
      (s && s.notices ? '<li><b>Hannah V:</b> ' + s.notices + ' task' + (s.notices > 1 ? 's' : '') + ' (Welcome Package, Thank you card) with an email to her' + (r.attach && r.attach.noticeFiles ? '; the agency statement and guest form are attached to the Welcome Package email' : '') + '.</li>' : '') +
      (s ? '<li><b>' + e(s.folder) + ' automation:</b> ' + s.queued + ' emails scheduled' + (s.to ? ' to ' + e(s.to) : '') + ', ' + s.drafts + ' drafts to review' + (s.held ? ', Next Trip Ideas waits for the advisor to pick itineraries' : '') + ', ' + s.tasks + ' tasks' + (s.updated ? ', ' + s.updated + ' updated' : '') + (s.skipped ? ', ' + s.skipped + ' skipped (date passed)' : '') + '</li>' : '<li><b>Automation:</b> no emails scheduled</li>') +
      '</ul><div class="row" style="margin-top:12px"><button class="btn g1" onclick="lvStOpenTrip(' + Number(r.tripId) + ')">Open the trip</button><button class="btn o" onclick="go(\'tasks\')">Tasks</button><button class="btn o" onclick="lvStReset()">Import another</button></div></section>' +
      '<section class="cd lv-card lv-stpad"><h2 class="lv-h2">Next</h2><ul class="lv-steps"><li>Scheduled emails go out on their own dates. Anything that needs you (a draft, Next Trip Ideas) is in Tasks.</li><li>Hannah V gets her Welcome Package and Thank you card tasks with an email.</li><li>When Viking sends a revised statement, import it here again: the booking, itinerary and unsent emails are updated.</li></ul></section></div>'; }
  /* 1.11.19: a trip made by the import is not in the list loaded at sign-in yet, so reload once and open it from its link. */
  W.lvStOpenTrip = function (id) { if (!id) return; if (typeof tripById === 'function' && tripById('d' + id)) { S.cur = 'd' + id; S.tsec = 'Overview'; go('trip'); return; } location.hash = '#trip/' + id; location.reload(); };
  Pg.stmt = stmtPage;
  (function () { var add = function (sec, grp, after) { var n = N.find(function (x) { return x[0] === sec; }); if (!n) return; var g = n[3].find(function (x) { return x[0] === grp; }) || n[3][0]; if (!g || g[1].some(function (i) { return i[0] === 'stmt'; })) return; var at = g[1].findIndex(function (i) { return i[0] === after; }); g[1].splice(at < 0 ? g[1].length : at + 1, 0, ['stmt', 'Import statement']); };
    add('bo', 'General', 'bookings'); var tr = N.find(function (x) { return x[1] === 'Trips'; }); if (tr) add(tr[0], tr[3][0][0], 'trips'); if (typeof ICN !== 'undefined') ICN.stmt = 'file'; })();

  /* ================================================= PHOTOS IN TRIPS (1.7.0) */
  /* Shared photo picker: a floating panel (it never replaces an open dialog), with folders, search, paging and "Upload new".
   * cb receives {id, documentId, url, title}. Used for trip covers and itinerary activity images. */
  function thumbUrl(docId, w) { return './api/library/photos/' + Number(docId) + '/image' + (w ? '?w=' + w : ''); }
  var PK = { cb: null, folder: null, q: '', page: 1, title: '' };
  function pickDraw() {
    var box = document.getElementById('lvpick'); if (!box) return;
    var fs = load('pkf', '/library/folders?section=photos'), qs = '/library/templates?kind=document&tag=photo&summary=1&perPage=24&page=' + PK.page + (PK.folder ? '&folderId=' + PK.folder : '') + (PK.q ? '&q=' + encodeURIComponent(PK.q) : '');
    var ts = load('pkt', qs), folders = fs.data ? fs.data.items : [];
    var kids = folders.filter(function (f) { return (f.parentId || null) === PK.folder; }).sort(function (a, b) { return a.name.localeCompare(b.name); });
    var cur = folders.find(function (f) { return f.id === PK.folder; });
    var items = ts.data ? (ts.data.items || []).filter(function (x) { return !x.fileMissing && x.body && x.body.documentId; }) : [], total = ts.data ? (ts.data.total || items.length) : 0, pages = Math.max(1, Math.ceil(total / 24));
    box.querySelector('.lv-pk-body').innerHTML =
      '<div class="lv-pk-bar">' + (PK.folder ? '<button class="btn o s" onclick="lvPkFolder(' + (cur && cur.parentId ? cur.parentId : 'null') + ')">← ' + (cur ? e(cur.name) : 'Back') + '</button>' : '<span class="mu lv-small">All folders</span>') +
      '<input type="search" placeholder="Search photos" value="' + e(PK.q) + '" oninput="lvPkQ(this.value)" aria-label="Search photos"><label class="btn o s lv-pk-up">Upload new<input type="file" accept="image/jpeg,image/png,image/gif,image/webp" onchange="lvPkUpload(this.files[0])"></label></div>' +
      (kids.length && !PK.q ? '<div class="lv-pk-folders">' + kids.map(function (f) { return '<button class="lv-ftile" onclick="lvPkFolder(' + f.id + ')">' + ic('folder', 16) + '<b>' + e(f.name) + '</b><span class="mu">' + f.templateCount + '</span></button>'; }).join('') + '</div>' : '') +
      (ts.error ? '<div class="err">' + e(ts.error) + '</div>' : !ts.data ? '<div class="lv-loading"><span></span>Loading…</div>' : items.length ? '<div class="lv-pk-grid">' + items.map(function (x) { return '<button class="lv-pk-i" onclick="lvPkChoose(' + x.id + ',' + Number(x.body.documentId) + ')" title="' + e(x.title) + '"><img loading="lazy" src="' + thumbUrl(x.body.documentId, 400) + '" alt="' + e(x.title) + '"><span>' + e(x.title) + '</span></button>'; }).join('') + '</div>' : '<div class="em2">' + (kids.length ? 'Open a folder to see its photos.' : 'No photos here.') + '</div>') +
      (pages > 1 ? '<div class="lv-pgn"><span class="mu">Page ' + PK.page + ' of ' + pages + '</span><div class="row"><button class="btn o s" ' + (PK.page <= 1 ? 'disabled' : '') + ' onclick="lvPkPage(-1)">←</button><button class="btn o s" ' + (PK.page >= pages ? 'disabled' : '') + ' onclick="lvPkPage(1)">→</button></div></div>' : '');
    PK.items = items;
  }
  W.lvPickPhoto = function (cb, opts) { PK.cb = cb; PK.page = 1; PK.q = ''; PK.title = (opts && opts.title) || 'Choose a photo from the Library';
    var box = document.getElementById('lvpick'); if (!box) { box = document.createElement('div'); box.id = 'lvpick'; document.body.appendChild(box); }
    box.innerHTML = '<div class="lv-pk-back" onclick="lvPkClose()"></div><div class="lv-pk" role="dialog" aria-label="' + e(PK.title) + '"><header><h2>' + e(PK.title) + '</h2><button class="ib" aria-label="Close" onclick="lvPkClose()">' + ic('x', 14) + '</button></header><div class="lv-pk-body"></div></div>';
    pickDraw(); };
  W.lvPkClose = function () { var b = document.getElementById('lvpick'); if (b) b.remove(); PK.cb = null; };
  W.lvPkFolder = function (id) { PK.folder = id; PK.page = 1; pickDraw(); };
  var pkT = null; W.lvPkQ = function (v) { clearTimeout(pkT); pkT = setTimeout(function () { PK.q = v.trim(); PK.page = 1; pickDraw(); var i = document.querySelector('#lvpick input[type=search]'); if (i) { i.focus(); i.setSelectionRange(i.value.length, i.value.length); } }, 300); };
  W.lvPkPage = function (d) { PK.page += d; pickDraw(); };
  W.lvPkChoose = function (id, docId) { var x = (PK.items || []).find(function (i) { return i.id === id; }) || { title: '' }; var cb = PK.cb; lvPkClose(); if (cb) cb({ id: id, documentId: docId, url: thumbUrl(docId, 1600), title: x.title }); };
  W.lvPkUpload = function (f) { if (!f) return; var lab = document.querySelector('#lvpick .lv-pk-up'); if (lab) lab.classList.add('busy');
    lvUploadPhoto(f, PK.folder).then(function (r) { var cb = PK.cb; lvPkClose(); drop('pkt', 'pht'); if (cb) cb(r); }).catch(function (x) { toast(errText(x)); if (lab) lab.classList.remove('busy'); }); };
  /* Saves an image to Library › Photos (shared, in the given folder) and returns {id, documentId, url, title}. */
  W.lvUploadPhoto = function (f, folderId) {
    if (IMG_TYPES.indexOf(f.type) < 0) return Promise.reject(new ApiError(415, 'Only JPG, PNG, GIF or WebP images'));
    if (f.size > MAX_MB * 1048576) return Promise.reject(new ApiError(413, 'The image is larger than ' + MAX_MB + ' MB'));
    var fd = new FormData(); fd.append('file', f); fd.append('category', 'library'); fd.append('title', f.name); var doc;
    return api('POST', '/documents', fd, true).then(function (r) { doc = r.document; return api('POST', '/library/templates', { kind: 'document', title: f.name.slice(0, 190), folderId: folderId || null, tags: ['photo'], body: { type: 'photo', documentId: doc.id, mime: doc.mimeType, size: doc.size, location: '', supplier: '' } }); })
      .then(function (t) { return { id: t && t.template ? t.template.id : null, documentId: doc.id, url: thumbUrl(doc.id, 1600), title: f.name }; });
  };

  /* Trip covers: the chosen photo, or one picked automatically from the photo folder named after the cruise. */
  var covers = null, coversAt = 0, coversBusy = false;
  function loadCovers(force) { if (coversBusy || (covers && !force && Date.now() - coversAt < 120000)) return; coversBusy = true;
    ready().then(function () { return api('GET', '/trips/covers'); }).then(function (d) { covers = d.items || {}; coversAt = Date.now(); applyCovers(); }).catch(function () { covers = covers || {}; coversAt = Date.now(); }).then(function () { coversBusy = false; }); }
  function coverSrc(c, w) { if (!c) return ''; if (c.documentId) return thumbUrl(c.documentId, w); if (c.url && /^https:\/\/cdn\.tern\.travel\//.test(c.url)) return c.url; return ''; }
  function applyCovers() {
    if (!covers) return;
    document.querySelectorAll('#m .kd').forEach(function (k) { var m = /S\.cur='d(\d+)'/.exec(k.getAttribute('onclick') || ''), c = m && covers[m[1]], cv = k.querySelector('.kd-cover'), u = coverSrc(c, 800); if (!cv || !u) return;
      cv.style.backgroundImage = 'linear-gradient(180deg, rgba(11,31,58,.05) 30%, rgba(11,31,58,.78)), url("' + u + '")'; cv.classList.remove('kd-cover--plain'); cv.classList.add('lv-cover'); });
    if (['trip', 'portal', 'preview'].indexOf(S.pg) < 0) return;
    var id = String(S.cur || '').replace(/^d/, ''), c = covers[id], big = coverSrc(c, 1600);
    if (c && c.route) { [document.getElementById('m')].filter(Boolean).forEach(function (box) { var w = document.createTreeWalker(box, NodeFilter.SHOW_TEXT), n; while ((n = w.nextNode())) { if (n.nodeValue.indexOf('Destination to be set') >= 0) n.nodeValue = n.nodeValue.replace('Destination to be set', c.route); } }); }
    var el = document.querySelector('#m .cover.sm');
    if (el) { if (big) { el.style.background = 'center / cover no-repeat url("' + big + '")'; var sp = el.querySelector(':scope > span'); if (sp) sp.style.display = 'none'; }
      if (can('trips.edit') && !el.querySelector('.lv-coverbtn') && /^\d+$/.test(id)) { el.style.position = 'relative'; var b = document.createElement('button'); b.type = 'button'; b.className = 'btn o s lv-coverbtn'; b.textContent = c && c.source === 'chosen' ? 'Change cover photo' : 'Choose cover photo';
        b.title = c && c.source === 'itinerary' ? 'Now showing the photo of the itinerary ' + (c.template || '') : ''; 
        b.onclick = function (ev) { ev.stopPropagation(); lvPickPhoto(function (p) { api('PUT', '/trips/' + id + '/cover', { documentId: p.documentId }).then(function () { toast('Cover photo saved'); loadCovers(true); draw(); }).catch(function (x) { toast(errText(x)); }); }, { title: 'Choose a cover photo for this trip' }); };
        el.appendChild(b); } }
    var pc = document.querySelector('#m .pcover'); if (pc && big) { pc.style.backgroundImage = 'url("' + big + '")'; pc.style.backgroundSize = 'cover'; pc.style.backgroundPosition = 'center'; var pi = pc.querySelector('.pcov-in'); if (pi) pi.style.background = 'linear-gradient(180deg, rgba(11,31,58,.25), rgba(11,31,58,.82))'; }
  }

  /* ================================================= AGENCY DETAILS (1.7.0) */
  /* Name, contact details and the Seller of Travel registration numbers (shown at the foot of every email and available as {{agency.seller_of_travel}}). */
  function agencyPage() {
    var s = load('sett', '/settings');
    return hd('Agency details', '', 'How your agency appears to clients in emails, documents and the client portal') + view(s, function (d) { var a = d.agency || {}, sot = (a.sellerOfTravel || []).slice(), edit = d.canEdit;
      if (!sot.length) sot.push({ state: '', number: '' });
      var f = function (id, label, v, extra) { return '<div><label for="' + id + '">' + label + '</label><input id="' + id + '" value="' + e(v || '') + '" ' + (extra || '') + (edit ? '' : ' disabled') + '></div>'; };
      return '<div class="lv-page lv-fill"><div class="lv-mailrow"><section class="cd lv-card lv-mail"><h2 class="lv-h2">Agency</h2>' +
        '<div class="lv-2col">' + f('agName', 'Agency name', a.name, 'maxlength="120"') + f('agEmail', 'Email', a.email, 'type="email"') + '</div>' +
        '<div class="lv-2col">' + f('agPhone', 'Phone', a.phone, 'placeholder="+1 352 000 0000"') + f('agWeb', 'Website', a.website, 'placeholder="https://"') + '</div>' +
        '<label for="agAddr">Address</label><textarea id="agAddr" rows="2"' + (edit ? '' : ' disabled') + '>' + e(a.address || '') + '</textarea>' +
        '<div class="err" id="agErr" role="alert"></div>' + (edit ? '<div class="row" style="justify-content:flex-end;margin-top:10px"><button class="btn g1" onclick="lvAgSave(this)">Save</button></div>' : '') + '</section>' +
        '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">Seller of Travel registration</h2><p class="lv-small mu">States such as California, Florida, Washington and Hawaii require the registration number on your advertising and client communication. Enter each one you hold; it is added to the foot of every email LTI sends.</p>' +
        '<div id="agSot">' + sot.map(function (x, i) { return '<div class="lv-sotrow"><input aria-label="State" maxlength="2" placeholder="FL" value="' + e(x.state) + '"' + (edit ? '' : ' disabled') + '><input aria-label="Registration number" maxlength="40" placeholder="ST00000" value="' + e(x.number) + '"' + (edit ? '' : ' disabled') + '>' + (edit ? '<button class="ib" aria-label="Remove" onclick="this.parentNode.remove()">' + ic('x', 12) + '</button>' : '') + '</div>'; }).join('') + '</div>' +
        (edit ? '<div class="row" style="justify-content:space-between;margin-top:8px"><button class="btn o s" onclick="lvAgSotAdd()">+ Add a state</button><button class="btn g1 s" onclick="lvAgSotSave(this)">Save registrations</button></div>' : '') +
        '<p class="lv-small mu" style="margin-top:10px">Not legal advice: check with your lawyer which registrations apply to your agency.</p></section>' +
        (function () { var sec = d.security || { idleMinutes: 30, options: [30, 60, 120, 240] }, lab = function (m) { return m < 60 ? m + ' minutes' : (m / 60) + (m === 60 ? ' hour' : ' hours'); };
          return '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Sign-in security</h2><label for="agIdle">Sign staff out after no activity for</label><select id="agIdle"' + (edit ? '' : ' disabled') + '>' + sec.options.map(function (m) { return '<option value="' + m + '"' + (m === sec.idleMinutes ? ' selected' : '') + '>' + lab(m) + '</option>'; }).join('') + '</select>' +
            '<p class="lv-small mu">While LTI is open and visible on screen it stays signed in. This applies when the tab sits in the background or the computer sleeps. Everyone is still signed out after 12 hours.</p>' +
            (edit ? '<div class="row" style="justify-content:flex-end;margin-top:8px"><button class="btn g1 s" onclick="lvAgIdleSave(this)">Save</button></div>' : '') + '</section>'; })() + '</div></div></div>'; });
  }
  W.lvAgSave = function (b) { var er = document.getElementById('agErr'); er.textContent = ''; b.disabled = true; var cur = (store.sett && store.sett.data && store.sett.data.agency) || {};
    api('PUT', '/settings/agency', { name: mval('agName'), email: mval('agEmail'), phone: mval('agPhone'), website: mval('agWeb'), address: (document.getElementById('agAddr') || {}).value || '', brandColor: cur.brandColor || '#c19a3b' })
      .then(function (d) { store.sett = { path: '/settings', data: d, at: Date.now() }; toast('Agency details saved'); draw(); }).catch(function (x) { er.textContent = errText(x); }).then(function () { b.disabled = false; }); };
  W.lvAgSotAdd = function () { var box = document.getElementById('agSot'); var row = document.createElement('div'); row.className = 'lv-sotrow'; row.innerHTML = '<input aria-label="State" maxlength="2" placeholder="FL"><input aria-label="Registration number" maxlength="40" placeholder="ST00000"><button class="ib" aria-label="Remove" onclick="this.parentNode.remove()">' + ic('x', 12) + '</button>'; box.appendChild(row); row.querySelector('input').focus(); };
  W.lvAgSotSave = function (b) { var list = [].slice.call(document.querySelectorAll('#agSot .lv-sotrow')).map(function (r) { var i = r.querySelectorAll('input'); return { state: i[0].value.trim().toUpperCase(), number: i[1].value.trim() }; }).filter(function (x) { return x.state || x.number; });
    b.disabled = true; api('PUT', '/settings/sot', { sellerOfTravel: list }).then(function (d) { store.sett = { path: '/settings', data: d, at: Date.now() }; toast('Seller of Travel registrations saved'); draw(); }).catch(function (x) { toast(errText(x)); }).then(function () { b.disabled = false; }); };
  W.lvAgIdleSave = function (b) { b.disabled = true; api('PUT', '/settings/security', { idleMinutes: Number(mval('agIdle')) }).then(function (d) { store.sett = { path: '/settings', data: d, at: Date.now() }; toast('Sign-in security saved'); draw(); }).catch(function (x) { toast(errText(x)); }).then(function () { b.disabled = false; }); };
  Pg.agency = agencyPage;
  /* Clearer names for the two staff pages (they are different: people vs. what each role may do). */
  (function () { var bo = N.find(function (n) { return n[0] === 'bo'; }); if (!bo) return; bo[3].forEach(function (g) { g[1].forEach(function (i) { if (i[0] === 'staff') i[1] = 'Staff'; if (i[0] === 'roles') i[1] = 'Roles & permissions'; }); });
    var g = bo[3].find(function (x) { return x[0] === 'Settings'; }); if (g && !g[1].some(function (i) { return i[0] === 'agency'; })) g[1].unshift(['agency', 'Agency details']); })();

  /* ================================================= PRODUCTION CLEAN-UP (1.8.0) */
  /* Every trip section reads the database; no leftover sample records or wording. */
  function fdt(s) { if (!s) return '—'; var d = new Date(String(s).replace(' ', 'T') + (String(s).length > 10 && !/Z|[+-]\d\d:?\d\d$/.test(s) ? 'Z' : '')); if (isNaN(d)) return e(s); return d.toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: String(s).length > 10 ? 'numeric' : undefined, minute: String(s).length > 10 ? '2-digit' : undefined }); }
  var RUNST = { pending: ['Scheduled', ''], running: ['Running', ''], completed: ['Done', 'ok'], failed: ['Failed', 'bad'], skipped: ['Skipped', ''] };
  var MAILST = { draft: ['Draft — needs review', 'warn'], queued: ['Scheduled', ''], sending: ['Sending', ''], accepted: ['Sent', 'ok'], failed: ['Failed', 'bad'], unknown: ['Check outcome', 'warn'] };
  function pill(t, k) { return '<span class="lv-pill' + (k ? ' lv-pill-' + k : '') + '">' + e(t) + '</span>'; }
  function tbl(head, rows) { return '<div class="tw"><table class="t2"><thead><tr>' + head.map(function (h) { return '<th>' + e(h) + '</th>'; }).join('') + '</tr></thead><tbody>' + rows.join('') + '</tbody></table></div>'; }
  /* 1.11.45: the trip's Emails tab from the server: the real status of each email (Cancelled after archiving), the client recipients,
   * and "Fill in recipients and schedule" when automation drafts are waiting for an email address. */
  function tripEmails(t) {
    var s = load('temails:' + t.db, '/emails?perPage=200&tripId=' + t.db, 10000);
    return view(s, function (d) { var items = d.items || [], ST2 = { draft: ['Draft', 'warn'], queued: ['Scheduled', ''], sending: ['Sending', ''], accepted: ['Sent', 'ok'], failed: ['Failed', 'bad'], unknown: ['Check outcome', 'warn'], cancelled: ['Cancelled', 'Draft'] };
      var waiting = items.filter(function (m) { return m.status === 'draft' && (m.toMissing || !m.to); }).length, arch = t.arch || ['Archived', 'Cancelled'].indexOf(t.st) >= 0;
      var fill = waiting && !arch && can('trips.edit') ? '<div class="lv-autobar"><span>' + waiting + ' draft' + (waiting > 1 ? 's have' : ' has') + ' no recipient yet. Add the email to the traveller’s contact, or:</span> <button class="btn s" onclick="lvFillRecipients(' + t.db + ',this)">Fill in recipients and schedule</button></div>' : '';
      var rows = items.map(function (m) { var st = ST2[m.status] || [m.statusLabel || m.status, '']; var when = m.status === 'accepted' ? (m.sentAt || m.scheduledAt) : (m.scheduledAt || m.createdAt);
        var acts = (m.direction || 'outbound') === 'outbound' && can('email.send') ? ' <span class="lv-small" style="white-space:nowrap">' + (['accepted', 'failed', 'cancelled', 'unknown'].indexOf(m.status) >= 0 ? '<button class="lnk" onclick="lvMailResend(' + m.id + ')">Resend</button> · ' : '') + '<button class="lnk" onclick="lvMailDup(' + m.id + ')">Duplicate &amp; edit</button></span>' : '';
        return '<tr><td><a class="lk" onclick="cmEmail(' + m.id + ')">' + e(m.subject || '(no subject)') + '</a>' + acts + '</td><td>' + e(m.to || '—') + (m.toFromContact ? ' <span class="mu lv-small">(from the contact)</span>' : '') + '</td><td>' + (when ? fdt(when) : '—') + '</td><td>' + pill(st[0], st[1]) + '</td></tr>'; }).join('');
      return '<section class="cd"><div class="hd2"><h3 class="lv-h2">Emails</h3>' + (can('email.send') && !arch ? '<button class="btn s" onclick="obCompose(\'\',{ref:\'trip:' + String(t.id).replace(/[^\w-]/g, '') + '\'})">Compose</button>' : '') + '</div>' + fill +
        (rows ? '<div class="tw"><table class="t2"><thead><tr><th>Subject</th><th>To</th><th>When</th><th>Status</th></tr></thead><tbody>' + rows + '</tbody></table></div>' : emp('mail', 'No emails', 'Messages linked to this trip appear here.')) + '</section>'; }); }
  /* 1.11.45: owner only. Void a test or duplicate booking; delete a test or duplicate trip for good (audit log keeps both). */
  W.lvVoidBooking = function (id) { cl(); dlg('Void this booking?', '<p>The booking is cancelled, its confirmation number is freed (so a real Viking import never matches it) and its open commission is cancelled. The audit log keeps who voided it and when.</p><label for="vdR">Reason</label><input id="vdR" maxlength="200" placeholder="Test booking"><label for="vdC">Type <b>VOID</b> to confirm</label><input id="vdC" autocomplete="off"><div class="err" id="vdE" role="alert"></div>', 'Void booking', function () {
      return api('POST', '/bookings/' + id + '/void', { confirm: (document.getElementById('vdC') || {}).value || '', reason: (document.getElementById('vdR') || {}).value || '' }).then(function () { cl(); toast('Booking voided'); drop('lvbk'); draw(); }, function (x) { var el = document.getElementById('vdE'); if (el) el.textContent = errText(x); }); }); };
  W.lvDeleteTrip = function (db) { dlg('Delete this trip permanently?', '<p>For test and duplicate trips. The trip leaves every list and search, its unsent automation emails and open tasks are stopped and its bookings are voided. The audit log keeps who deleted it and when. To keep the history instead, use Archive.</p><label for="dtR">Reason</label><input id="dtR" maxlength="200" placeholder="Test trip"><label for="dtC">Type <b>DELETE</b> to confirm</label><input id="dtC" autocomplete="off"><div class="err" id="dtE" role="alert"></div>', 'Delete permanently', function () {
      return api('POST', '/trips/' + db + '/delete', { confirm: (document.getElementById('dtC') || {}).value || '', reason: (document.getElementById('dtR') || {}).value || '' }).then(function (r) { cl(); toast('Trip deleted' + (r.bookingsVoided ? ', ' + r.bookingsVoided + ' booking' + (r.bookingsVoided > 1 ? 's' : '') + ' voided' : '')); S.trips = (S.trips || []).filter(function (x) { return x.db !== db; }); S.cur = null; go('trips'); }, function (x) { var el = document.getElementById('dtE'); if (el) el.textContent = errText(x); }); }); };
  /* 1.11.48: Resend (a copy goes out now) and Duplicate & edit (a copy opens as a draft), with the same recipient, text and attachments */
  W.lvMailResend = function (id) { api('POST', '/emails/' + id + '/duplicate', {}).then(function (d) { cl(); toast('A copy is ready to review: check it, then send it from the draft'); drop('temails:' + d.email.tripId); draw(); if (W.cmEmail) W.cmEmail(d.email.id); }, function (x) { toast(errText(x)); }); };
  W.lvMailDup = function (id) { api('POST', '/emails/' + id + '/duplicate', {}).then(function (d) { toast('Copy saved as a draft'); drop('temails:' + d.email.tripId); draw(); if (W.cmEmail) W.cmEmail(d.email.id); }, function (x) { toast(errText(x)); }); };
  /* 1.11.48: Compose: attach documents from the trip, and Send (save + queue) next to Save as draft */
  var CMATT = { ids: [], have: [] };
  W.lvCmAttInit = function (em) { CMATT = { ids: [], have: [] }; var tid = (document.getElementById('em3') || {}).value || (em && em.tripId) || '';
    if (em && em.id) api('GET', '/emails/' + em.id + '/attachments').then(function (r) { CMATT.have = (r.items || r.attachments || []).map(function (a) { return Number(a.documentId || a.id); }); W.lvCmAttTrip(tid); }, function () { W.lvCmAttTrip(tid); }); else W.lvCmAttTrip(tid); };
  W.lvCmAttTrip = function (tid) { var box = document.getElementById('cmAttBox'); if (!box) return; if (!tid) { box.innerHTML = '<p class="mu lv-small">Pick a trip to attach its documents.</p>'; return; }
    box.innerHTML = '<p class="mu lv-small">Loading the trip’s documents…</p>';
    api('GET', '/documents?perPage=200&tripId=' + tid).then(function (d) { var items = (d.items || []).filter(function (x) { return x.category !== 'library'; });
      box.innerHTML = '<label>Attach documents from the trip</label>' + (items.length ? '<div style="max-height:150px;overflow:auto;border:1px solid #dde3ec;border-radius:6px;padding:6px 8px">' + items.map(function (x) { var on = CMATT.have.indexOf(x.id) >= 0 || CMATT.ids.indexOf(x.id) >= 0; var internal = /agency statement|invoice/i.test(x.name || '') || x.category === 'invoices_receipts';
        return '<label class="lv-small" style="display:block"><input type="checkbox" class="cmatt" value="' + x.id + '"' + (on ? ' checked' : '') + (CMATT.have.indexOf(x.id) >= 0 ? ' disabled' : '') + '> ' + e(x.name || x.originalName) + (internal ? ' <span style="color:#8a5a00">(internal: agency copy / invoice)</span>' : '') + (CMATT.have.indexOf(x.id) >= 0 ? ' <span class="mu">attached</span>' : '') + '</label>'; }).join('') + '</div>' : '<p class="mu lv-small">This trip has no documents yet.</p>'); }, function () { box.innerHTML = ''; }); };
  W.lvCmAfterSave = function (id) { var ids = [].slice.call(document.querySelectorAll('.cmatt:checked:not(:disabled)')).map(function (x) { return Number(x.value); });
    return ids.reduce(function (ch, d) { return ch.then(function () { return api('POST', '/emails/' + id + '/attachments', { documentId: d }).catch(function (x) { toast(errText(x)); }); }); }, Promise.resolve()); };
  W.lvCmSend = function () { var v = function (k) { return (document.getElementById(k) || {}).value || ''; }, em = W.__cmEdit;
    var body = { contactId: v('em1') ? Number(v('em1')) : null, to: v('em2') || null, tripId: v('em3') ? Number(v('em3')) : null, templateId: v('em4') ? Number(v('em4')) : null, subject: v('em5'), body: v('em6') }; if (em) body.version = em.version;
    if (!body.subject.trim() || !body.body.trim()) { toast('Add a subject and a message'); return; }
    api(em ? 'PUT' : 'POST', '/emails' + (em ? '/' + em.id : ''), body).then(function (r) { return W.lvCmAfterSave(r.email.id).then(function () { return api('POST', '/emails/' + r.email.id + '/queue', {}); }); })
      .then(function () { cl(); toast('Email queued to send'); if (body.tripId) drop('temails:' + body.tripId); drop('emails'); draw(); }, function (x) { toast(errText(x)); }); };
  /* 1.11.48: email templates without code. Subject and message are edited as formatted text with field chips such as [First name]; the
   * stored text (**bold**, *italic*, - lists, [link](url), {{fields}}) is kept behind the scenes and never shown. */
  var FLD = { 'contact.first_name': 'First name', 'contact.last_name': 'Last name', 'client.first_name': 'First name', 'client.last_name': 'Last name', 'booking.ship': 'Ship', 'trip.departure_date': 'Departure date', 'trip.return_date': 'Return date', 'booking.confirmation': 'Confirmation #',
    'booking.cruise_name': 'Cruise name', 'trip.name': 'Trip name', 'trip.destination': 'Destination', 'booking.stateroom': 'Stateroom', 'booking.category': 'Stateroom category', 'booking.final_payment_date': 'Final payment date',
    'booking.balance': 'Balance due', 'booking.embark_port': 'Embarkation port', 'advisor.name': 'Advisor name', 'agency.name': 'Agency name', 'agency.phone': 'Agency phone', 'trip.month': 'Departure month', 'trip.link': 'Trip link',
    'booking.reference': 'Booking reference', 'trip.start_date': 'Trip start date', 'trip.end_date': 'Trip end date', 'invoice.number': 'Invoice number', 'invoice.balance': 'Invoice balance', 'agency.seller_of_travel': 'Seller of Travel numbers' };
  var FLDX = {};
  function fldLabel(k) { return FLD[k] || FLDX[k] || k; }
  W.lvTplLabel = function (t) { return String(t || '').replace(/\{\{\s*([^{}]+?)\s*\}\}/g, function (a, k) { return '[' + fldLabel(k) + ']'; }); };
  function rteEsc(t) { return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
  function rteInline(t) { var h = rteEsc(t);
    h = h.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/g, function (a, x, u) { return '<a href="' + u.replace(/"/g, '%22') + '">' + x + '</a>'; });
    h = h.replace(/\*\*(?=\S)(.+?)(?<=\S)\*\*/g, '<b>$1</b>').replace(/(^|[^*\w])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![*\w])/g, '$1<i>$2</i>');
    return h.replace(/\{\{\s*([^{}]+?)\s*\}\}/g, function (a, k) { return '<span class="lv-chip" contenteditable="false" data-token="' + rteEsc(k) + '">[' + rteEsc(fldLabel(k)) + ']</span>'; }); }
  function rteToHtml(plain, one) { var lines = String(plain || '').replace(/\r\n?/g, '\n').split('\n'); if (one) return rteInline(lines.join(' '));
    var out = '', list = []; var flush = function () { if (list.length) { out += '<ul>' + list.map(function (l) { return '<li>' + rteInline(l) + '</li>'; }).join('') + '</ul>'; list = []; } };
    lines.forEach(function (l) { var m = /^\s*[-•*]\s+(.*)$/.exec(l); if (m) { list.push(m[1]); return; } flush(); out += '<div>' + (l.trim() ? rteInline(l) : '<br>') + '</div>'; }); flush(); return out; }
  function rteToPlain(node, one) { var out = '';
    (function walk(n) { [].forEach.call(n.childNodes, function (c) {
      if (c.nodeType === 3) { out += c.nodeValue.replace(/ /g, ' '); return; } if (c.nodeType !== 1) return; var tg = c.tagName;
      if (c.classList.contains('lv-chip')) { out += '{{' + c.getAttribute('data-token') + '}}'; return; }
      if (tg === 'BR') { out += '\n'; return; }
      if (tg === 'B' || tg === 'STRONG') { out += '**'; walk(c); out += '**'; return; }
      if (tg === 'I' || tg === 'EM') { out += '*'; walk(c); out += '*'; return; }
      if (tg === 'A') { var t0 = out; out = ''; walk(c); var tx = out; out = t0 + '[' + tx + '](' + (c.getAttribute('href') || '') + ')'; return; }
      if (tg === 'UL' || tg === 'OL') { if (out && !/\n$/.test(out)) out += '\n'; [].forEach.call(c.children, function (li) { out += '- '; walk(li); out += '\n'; }); return; }
      if (tg === 'DIV' || tg === 'P') { if (out && !/\n$/.test(out)) out += '\n'; walk(c); if (!/\n$/.test(out)) out += '\n'; return; }
      walk(c); }); })(node);
    out = out.replace(/\*\*\*\*/g, '').replace(/\*\*(\s*\{\{[^{}]+\}\}\s*)\*\*/g, '$1'); // bold around a field chip stays one bold run
    var tidy = function (mk) { var q = mk.replace(/\*/g, '\\*'); return function (str) { return str.replace(new RegExp(q + '([^*\\n]*?)' + q, 'g'), function (m, x) { var c = x.trim(); if (!c) return x; return x.match(/^\s*/)[0] + mk + c + mk + x.match(/\s*$/)[0]; }); }; };
    out = tidy('**')(out); out = out.replace(/[ \t]+\n/g, '\n'); return one ? out.replace(/\s*\n\s*/g, ' ').trim() : out.replace(/\n{3,}/g, '\n\n').replace(/\n+$/, ''); }
  var RTE_LAST = null;
  /* 1.11.49: Email templates page: the templates that would fail (blanks such as (Port 1), "Stateroom Category: ,", code), so they can be fixed before an automation sends them */
  var TPLCHK = null, TPLCHK_AT = 0;
  function tplCheckCard() { if (S.pg !== 'emt') return; var m = document.getElementById('m'); if (!m) return;
    if (!TPLCHK || Date.now() - TPLCHK_AT > 60000) { if (TPLCHK !== 'loading') { TPLCHK = 'loading'; api('GET', '/email-templates/check').then(function (r) { TPLCHK = r.templates || []; TPLCHK_AT = Date.now(); if (S.pg === 'emt') draw(); }, function () { TPLCHK = []; TPLCHK_AT = Date.now(); }); } return; }
    if (TPLCHK === 'loading' || !TPLCHK.length || document.getElementById('lvTplChk')) return; var c = document.createElement('section'); c.id = 'lvTplChk'; c.className = 'cd'; c.setAttribute('role', 'alert'); c.style.cssText = 'padding:12px 16px;margin:10px 0;border-left:4px solid #e0a800';
    c.innerHTML = '<b>' + TPLCHK.length + ' template' + (TPLCHK.length > 1 ? 's need' : ' needs') + ' fixing before ' + (TPLCHK.length > 1 ? 'they go' : 'it goes') + ' to clients</b><ul class="lv-small" style="margin:6px 0 0 18px;padding:0">' + TPLCHK.map(function (t) { return '<li><button class="lnk" onclick="cmTpl(' + t.id + ')">' + e(t.name + (t.folder ? ' (' + t.folder + ')' : '')) + '</button>: ' + e(t.problems.join(' ')) + '</li>'; }).join('') + '</ul>';
    var h = m.querySelector('.cd'); if (h && h.parentNode) h.parentNode.insertBefore(c, h); else m.insertBefore(c, m.firstChild); }
  W.lvTplEditor = function (vars, t) { TPLCHK_AT = 0; rteMount('tp3', 'em6', vars, /Allowed variables/); };
  W.lvRteCompose = function (vars) { rteMount('em5', 'em6', vars, /Variables:/); }; // 1.11.49: Compose gets the same editor (friendly fields, no codes)
  W.lvRteRefresh = function () { ['tp3', 'em5', 'em6'].forEach(function (id) { var el = document.getElementById(id); if (el && el.__ed) el.__ed.innerHTML = rteToHtml(el.value, el.__one); }); };
  /* 1.11.49: a template that cannot be saved: the server's words inside the dialog, and the blanks marked in the text */
  W.lvTplErr = function (x) { var msg = errText(x), dl = document.querySelector('#ov [role=dialog]') || document.getElementById('ov'); if (!dl) return;
    var box = dl.querySelector('#lvTplErr'); if (!box) { box = document.createElement('div'); box.id = 'lvTplErr'; box.className = 'err'; box.setAttribute('role', 'alert'); box.style.cssText = 'margin:8px 0;padding:8px 10px;border:1px solid #e0a800;background:#fff8e6;border-radius:6px;color:#7a4b00'; var h = dl.querySelector('h2'); if (h) h.parentNode.insertBefore(box, h.nextSibling); else dl.insertBefore(box, dl.firstChild); }
    box.textContent = msg; var m = /as text: (.+?)\. Replace/.exec(msg), list = m ? m[1].split(/,\s*(?=[(\[]|[A-Z][A-Za-z #]{2,30}:)/) : [];
    dl.querySelectorAll('.lv-rte').forEach(function (ed) { list.forEach(function (b) { b = b.trim(); if (!b) return; var w = document.createTreeWalker(ed, NodeFilter.SHOW_TEXT), n, hits = [];
      while ((n = w.nextNode())) { if (n.parentNode.closest && n.parentNode.closest('mark.lv-blank')) continue; var i = n.nodeValue.indexOf(b); if (i >= 0) hits.push([n, i]); }
      hits.forEach(function (h) { var r = document.createRange(); r.setStart(h[0], h[1]); r.setEnd(h[0], h[1] + b.length); var mk = document.createElement('mark'); mk.className = 'lv-blank'; mk.style.cssText = 'background:#ffe08a;outline:1px solid #e0a800'; try { r.surroundContents(mk); } catch (y) {} }); }); });
    box.scrollIntoView({ block: 'nearest' }); };
  function rteMount(subjId, bodyId, vars, helpRe) { (vars || []).forEach(function (v) { if (v && v.key) FLDX[v.key] = v.label; });
    var subj = document.getElementById(subjId), body = document.getElementById(bodyId); if (!subj || !body || body.__rte) return; body.__rte = 1;
    var help = body.parentElement.querySelector('p.mu'); if (help && helpRe.test(help.textContent)) help.style.display = 'none';
    var mk = function (src, one) { var ed = document.createElement('div'); ed.className = 'lv-rte' + (one ? ' one' : ''); ed.contentEditable = 'true'; ed.setAttribute('role', 'textbox'); if (!one) ed.setAttribute('aria-multiline', 'true');
      ed.innerHTML = rteToHtml(src.value, one); src.style.display = 'none'; src.parentElement.insertBefore(ed, src.nextSibling); src.__ed = ed; src.__one = one;
      var sync = function () { src.value = rteToPlain(ed, one); }; ed.addEventListener('input', sync); ed.addEventListener('blur', sync); ed.addEventListener('focus', function () { RTE_LAST = ed; });
      var keep = function () { var sl = W.getSelection(); if (sl && sl.rangeCount && ed.contains(sl.getRangeAt(0).commonAncestorContainer)) ed.__range = sl.getRangeAt(0).cloneRange(); }; ['keyup', 'mouseup', 'input', 'focus'].forEach(function (ev) { ed.addEventListener(ev, keep); }); document.addEventListener('selectionchange', keep);
      ed.addEventListener('keydown', function (ev) { if (one && ev.key === 'Enter') ev.preventDefault(); });
      ed.addEventListener('paste', function (ev) { ev.preventDefault(); var tx = (ev.clipboardData || W.clipboardData).getData('text/plain'); document.execCommand('insertText', false, one ? tx.replace(/\s*\n\s*/g, ' ') : tx); });
      ed.__sync = sync; sync(); return ed; };
    var se = mk(subj, true), be = mk(body, false); RTE_LAST = be;
    var opts = Object.keys(FLD).concat(Object.keys(FLDX).filter(function (k) { return !FLD[k]; })).filter(function (k) { return k.indexOf('client.') !== 0; }).filter(function (k) { return (vars || []).some(function (v) { return v.key === k; }) || FLD[k]; });
    var bar = document.createElement('div'); bar.className = 'lv-rtebar';
    bar.innerHTML = '<button type="button" class="btn o s" data-c="bold" title="Bold"><b>B</b></button><button type="button" class="btn o s" data-c="italic" title="Italic"><i>I</i></button><button type="button" class="btn o s" data-c="insertUnorderedList" title="List">• List</button><button type="button" class="btn o s" data-c="link" title="Link">Link</button>' +
      '<select aria-label="Insert field" class="lv-rtefld"><option value="">Insert field…</option>' + opts.map(function (k) { return '<option value="' + rteEsc(k) + '">' + rteEsc(fldLabel(k)) + '</option>'; }).join('') + '</select>';
    be.parentElement.insertBefore(bar, be);
    bar.addEventListener('mousedown', function (ev) { if (ev.target.closest('button')) ev.preventDefault(); });
    var restore = function (ed) { ed.focus(); var sl = W.getSelection(); if (ed.__range && sl) { sl.removeAllRanges(); sl.addRange(ed.__range); } };
    bar.addEventListener('click', function (ev) { var b = ev.target.closest('button'); if (!b) return; var c = b.getAttribute('data-c'); restore(RTE_LAST || be);
      if (c === 'link') { var u = W.prompt('Link address (https://…)', 'https://'); if (u && /^https?:\/\/\S+$/.test(u)) document.execCommand('createLink', false, u); } else document.execCommand(c, false, null); (RTE_LAST || be).__sync(); });
    bar.querySelector('.lv-rtefld').addEventListener('change', function () { var k = this.value; this.value = ''; if (!k) return; var ed = RTE_LAST || be; restore(ed);
      var sl = W.getSelection(), rg = sl && sl.rangeCount && ed.contains(sl.getRangeAt(0).commonAncestorContainer) ? sl.getRangeAt(0) : null;
      var chip = document.createElement('span'); chip.className = 'lv-chip'; chip.contentEditable = 'false'; chip.setAttribute('data-token', k); chip.textContent = '[' + fldLabel(k) + ']'; var sp = document.createTextNode('\u00a0');
      if (rg) { rg.deleteContents(); rg.insertNode(sp); rg.insertNode(chip); rg.setStartAfter(sp); rg.collapse(true); sl.removeAllRanges(); sl.addRange(rg); ed.__range = rg.cloneRange(); }
      else { var last = ed.lastElementChild && /^(DIV|P)$/.test(ed.lastElementChild.tagName) ? ed.lastElementChild : ed; if (last.lastChild && last.lastChild.nodeName === 'BR') last.removeChild(last.lastChild); last.appendChild(chip); last.appendChild(sp); }
      ed.__sync(); });
  };
  /* preview: a real booking's values; the formatted text, never code */
  W.lvPvBody = function (b) { return rteToHtml(String(b || ''), false).replace(/<div><br><\/div>/g, '<div>&nbsp;</div>').replace(/<\/?div>/g, function (m) { return m === '<div>' ? '' : '<br>'; }); };
  W.lvPvAuto = function (id) { api('GET', '/email-templates/preview-default').then(function (d) { if (!d || !d.tripId) return; // 1.11.49: the newest trip with a real booking, and its primary contact
      var put = function (sid, val, label) { var sel = document.getElementById(sid); if (!sel || !val) return; if (![].some.call(sel.options, function (o) { return o.value === String(val); })) { var o = document.createElement('option'); o.value = String(val); o.textContent = label || String(val); sel.appendChild(o); } sel.value = String(val); };
      put('pv2', d.tripId, d.tripName); put('pv1', d.contactId, d.contactName); if (W.cmPv) W.cmPv(id); }, function () {}); };
  W.lvFillRecipients = function (db, b) { if (b) b.disabled = true;
    api('POST', '/trips/' + db + '/automation/fill-recipients', {}).then(function (r) { toast(r.filled ? 'Recipients filled in: ' + r.filled + ' email' + (r.filled > 1 ? 's' : '') + ' scheduled' : (r.reason || 'No traveller on this trip has an email yet')); drop('temails:' + db); drop('tauto:' + db); draw(); }, function (x) { if (b) b.disabled = false; toast(errText(x)); }); };
  var TAPOLL = {}; /* 1.11.58: while a workflow run is waiting or an email is due, the Automation section checks again every 30 s (a run sent by the server shows Done and moves to "Sent and past emails" without a reload) */
  function tripAutomation(t) {
    var s = load('tauto:' + t.db, '/trips/' + t.db + '/automation', 60000);
    if (s.data && !TAPOLL[t.db]) { var nowU = new Date(Date.now() + 120000).toISOString().slice(0, 19).replace('T', ' ');
      var busy = (s.data.runs || []).some(function (r) { return r.status === 'pending' || r.status === 'running'; }) || (s.data.emails || []).some(function (m) { return m.status === 'sending' || (m.status === 'queued' && m.scheduledAt && String(m.scheduledAt) <= nowU); });
      if (busy) TAPOLL[t.db] = setTimeout(function () { TAPOLL[t.db] = 0; var cur = store['tauto:' + t.db]; if (cur && !cur.loading) drop('tauto:' + t.db); redraw(); /* 1.11.59: redraws even when a load is still running or the section shows "Loading…" */ }, 30000); }
    return view(s, function (d) {
      var now = new Date().toISOString().slice(0, 19).replace('T', ' ');
      var up = d.emails.filter(function (m) { return ['draft', 'queued', 'sending'].indexOf(m.status) >= 0; }), done = d.emails.filter(function (m) { return up.indexOf(m) < 0; });
      var stopCell = function (m) { if (!can('trips.edit') || ['draft', 'queued'].indexOf(m.status) < 0) return ''; return (m.status === 'queued' && can('email.send') ? ' <button class="btn o s" onclick="lvEditScheduled(' + m.id + ')">Edit</button>' : '') + ' <button class="btn o s" onclick="lvStopMail(' + t.db + ',' + m.id + ')">Stop</button>' + (m.step ? ' <button class="lnk lv-small" title="Stop this step on every trip and never schedule it again" onclick="lvNeverStep(' + t.db + ',\'' + m.step + '\')">Never send this step</button>' : ''); };
      var mailRow = function (m) { var st = MAILST[m.status] || [m.status, '']; if (m.status === 'cancelled' && /^Skipped:/.test(String(m.error || ''))) st = ['Skipped', '']; /* 1.11.60: paid in full / travel protection bought */ return '<tr><td><a class="lk" onclick="cmEmail(' + m.id + ')">' + e(m.subject || '(no subject)') + '</a>' + (m.fromPlan ? ' <span class="mu lv-small">· statement automation</span>' : '') + stopCell(m) + '</td><td>' + e(m.to || '—') + '</td><td>' + fdt(m.status === 'accepted' ? (m.sentAt || m.scheduledAt) : m.scheduledAt) + '</td><td>' + pill(st[0], st[1]) + (st[0] === 'Skipped' ? ' <span class="mu lv-small">' + e(String(m.error).replace(/^Skipped:\s*/, '')) + '</span>' : '') + '</td></tr>'; };
      var runRow = function (r) { var st = RUNST[r.status] || [r.status, '']; return '<tr><td>' + e(r.workflow) + '</td><td>' + e(r.entityType === 'booking' ? 'Booking' : 'Trip') + '</td><td>' + fdt(r.finishedAt || r.scheduledFor) + '</td><td>' + pill(st[0], st[1]) + (r.error ? ' <span class="mu lv-small">' + e(r.error) + '</span>' : '') + '</td></tr>'; };
      var stoppedAll = d.scheduled && !up.some(function (m) { return m.fromPlan && m.status === 'queued'; }) && (d.stoppedCount || 0) > 0; /* 1.11.58: drafts left behind (task notices, a copy) don't count */ /* 1.11.55 */
      var head = d.folder ? (d.scheduled ? (stoppedAll ? '<div class="lv-autobar">' + pill(d.folder, 'warn') + ' <span>Stopped. Press Schedule again to restart.</span>' : '<div class="lv-autobar ok">' + pill(d.folder, 'ok') + ' <span>This trip\'s ' + e(d.folder) + ' emails are scheduled. Each one is sent on its date and its task is checked off automatically.</span>') + (can('trips.edit') ? '<button class="btn o s" title="Plans the emails again from the trip and booking dates; emails stopped with Stop all are restarted (never ones already sent)" onclick="lvPlanTrip(' + t.db + ',this)">Schedule again</button>' : '') + '</div>'
          : '<div class="lv-autobar">' + pill(d.folder, 'warn') + ' <span>Tagged ' + e(d.folder) + '. Nothing is scheduled until you press Schedule:</span>' + (can('trips.edit') ? '<button class="btn g1 s" onclick="lvPlanTrip(' + t.db + ',this)">Schedule ' + e(d.folder) + ' emails</button>' : '') + '</div>')
        : '<div class="lv-autobar"><span class="mu">Choose which set of automation emails this trip gets (trips from a Viking statement get theirs automatically). A trip with another supplier gets the same emails without Viking wording.</span>' + (can('trips.edit') ? ' <select id="lvFold' + t.db + '" aria-label="Automation emails"><option value="">Choose…</option><option value="RIVERS">Rivers</option><option value="OCEANS">Oceans</option><option value="EXPEDITIONS">Expeditions</option></select> <button class="btn o s" onclick="lvSetFolder(' + t.db + ')">Use these emails</button>' : '') + '</div>'; /* 1.11.53: the automation folder is chosen here (it sets the RIVERS / OCEANS / EXPEDITIONS tag) */
      return head + '<div class="lv-tsec">' +
        '<section class="cd lv-card"><div class="row sp"><h3 class="lv-h2">Scheduled emails</h3><span class="mu lv-small">' + up.length + ' upcoming · times shown in your time zone' + (up.length && can('trips.edit') ? ' <button class="btn o s" onclick="lvStopAll(' + t.db + ')">Stop all for this trip</button>' : '') + '</span></div>' +
        (up.length ? tbl(['Email', 'To', 'Sends', 'Status'], up.map(mailRow)) : '<p class="mu">Nothing scheduled. Importing a Viking statement or an active workflow schedules emails here.</p>') + '</section>' +
        ((d.notScheduled || []).length ? '<section class="cd lv-card"><details><summary><b>Not scheduled (' + d.notScheduled.length + ')</b> <span class="mu lv-small">steps of the ' + e(d.folder) + ' email set that are not planned for this trip, and why</span></summary>' + tbl(['Step', 'Why not'], d.notScheduled.map(function (x) { return '<tr><td>' + e(x.name) + (x.type === 'task' ? ' <span class="mu lv-small">· task</span>' : '') + '</td><td class="mu">' + e(x.reason) + (x.offAll && x.key && can('bookings.manage') ? ' <button class="lnk lv-small" onclick="lvStepOn(\'' + e(x.key) + '\',' + t.db + ')">Turn back on</button>' : '') + '</td></tr>'; })) + '</details></section>' : '') + /* 1.11.54 */
        (done.length ? '<section class="cd lv-card"><h3 class="lv-h2">Sent and past emails</h3>' + tbl(['Email', 'To', 'Date', 'Status'], done.slice().reverse().map(mailRow)) + '</section>' : '') +
        '<section class="cd lv-card"><div class="row sp"><h3 class="lv-h2">Workflow runs</h3><button class="btn o s" onclick="go(\'automations\')">Manage automations</button></div>' +
        ((d.handledBySchedule || []).length ? '<p class="lv-small mu">' + d.handledBySchedule.map(function (h) { return '<b>' + e(h.name) + '</b>: ' + e(h.note); }).join('<br>') + '</p>' : '') + /* 1.11.54 */
        (d.runs.length ? tbl(['Workflow', 'On', 'When', 'Result'], d.runs.map(runRow)) : '<p class="mu">No workflow has run for this trip yet.' + (d.activeWorkflows.length ? ' ' + d.activeWorkflows.length + ' active workflow' + (d.activeWorkflows.length === 1 ? '' : 's') + ' will run when their trigger happens.' : ' Turn a workflow on under Automate › Automations.') + '</p>') + '</section></div>';
    });
  }
  /* 1.11.33: the advisor stops one automation email, every unsent one on the trip, or a step for every trip. */
  W.lvStopMail = function (tid, id) { api('POST', '/trips/' + tid + '/automation/stop', { emailId: id }).then(function () { toast('Email stopped'); drop('tauto:' + tid); draw(); }).catch(function (x) { toast(errText(x)); }); };
  W.lvStopAll = function (tid) { dlg('Stop all automation emails?', '<p>Every unsent automation email on this trip is stopped and its open tasks are archived. Sent emails are not touched. To start again, press Schedule again.</p>', 'Stop all', function () { cl(); api('POST', '/trips/' + tid + '/automation/stop', {}).then(function (r) { toast(r.stopped + ' email' + (r.stopped === 1 ? '' : 's') + ' stopped'); drop('tauto:' + tid); draw(); }).catch(function (x) { toast(errText(x)); }); }); };
  W.lvStepOn = function (k, tid) { api('PUT', '/statements/step-off', { key: k, off: false }).then(function () { toast('This step is back on. Press Schedule again to plan it for this trip.'); drop('auoff'); if (tid) drop('tauto:' + tid); draw(); }).catch(function (x) { toast(errText(x)); }); }; /* 1.11.55 */
  W.lvStepsAllOn = function (keys) { dlg('Turn every step back on?', '<p>' + keys.length + ' step' + (keys.length === 1 ? '' : 's') + ' will be scheduled again for new bookings. Trips already scheduled get them when you press Schedule again on the trip.</p>', 'Turn all back on', function () { cl(); api('PUT', '/statements/step-off', { keys: keys, off: false }).then(function (r) { toast((r.turnedOn || 0) + ' step' + (r.turnedOn === 1 ? '' : 's') + ' back on'); drop('auoff'); draw(); }).catch(function (x) { toast(errText(x)); }); }); };
  W.lvNeverStep = function (tid, k) { dlg('Never send this step?', '<p>It is stopped on every trip where it is scheduled and is not scheduled again for new bookings. You can turn it back on under Automations › Turned off for every booking.</p>', 'Never send', function () { cl(); api('PUT', '/statements/step-off', { key: k, off: true }).then(function (r) { toast('Step turned off · ' + r.stopped + ' scheduled email' + (r.stopped === 1 ? '' : 's') + ' stopped'); drop('tauto:' + tid); draw(); }).catch(function (x) { toast(errText(x)); }); }); };
  W.lvSetFolder = function (db) { var sel = document.getElementById('lvFold' + db), f = sel ? sel.value : ''; if (!f) { toast('Choose Rivers, Oceans or Expeditions'); return; }
    api('GET', '/trips/' + db).then(function (r) { var tags = ((r.trip || {}).tags || []).filter(function (x) { return ['RIVERS', 'OCEANS', 'EXPEDITIONS'].indexOf(String(x).toUpperCase()) < 0; }); tags.push(f);
      return api('PUT', '/trips/' + db, { tags: tags, version: (r.trip || {}).version }); }).then(function () { toast(f.charAt(0) + f.slice(1).toLowerCase() + ' emails chosen. Press Schedule to plan them.'); drop('tauto:' + db); var t = tripById(S.cur); if (t) t.tags = (t.tags || []).concat([f]); draw(); }).catch(function (x) { toast(errText(x)); }); };
  W.lvPlanTrip = function (id, btn) { if (btn) btn.disabled = true;
    api('POST', '/trips/' + id + '/automation/schedule', {}).then(function (r) { var x = r.result || {}; toast(r.folder + ' emails scheduled: ' + (x.queued || 0) + ' queued, ' + (x.drafts || 0) + ' to review, ' + (x.tasks || 0) + ' tasks' + (x.updated ? ', ' + x.updated + ' updated' : '') + (x.restarted ? ' (' + x.restarted + ' stopped emails restarted)' : '') + (x.skipped ? ' · ' + x.skipped + ' not scheduled' + (x.offAll ? ' (' + x.offAll + ' step' + (x.offAll === 1 ? ' is' : 's are') + ' turned off for every booking: Automations › Turned off for every booking)' : ' (see why below)') : '') + (x.stoppedKept ? ' · ' + x.stoppedKept + ' you stopped one by one stay stopped' : '')); /* 1.11.54 */ drop('tauto:' + id, 'tact:' + id); draw(); })
      .catch(function (x) { toast(errText(x)); if (btn) btn.disabled = false; }); };
  /* 1.11.41: the same question before Schedule on a trip */
  var planTripNoAsk = W.lvPlanTrip;
  W.lvSetFolder = function (db) { var sel = document.getElementById('lvFold' + db), f = sel ? sel.value : ''; if (!f) { toast('Choose Rivers, Oceans or Expeditions'); return; }
    api('GET', '/trips/' + db).then(function (r) { var tags = ((r.trip || {}).tags || []).filter(function (x) { return ['RIVERS', 'OCEANS', 'EXPEDITIONS'].indexOf(String(x).toUpperCase()) < 0; }); tags.push(f);
      return api('PUT', '/trips/' + db, { tags: tags, version: (r.trip || {}).version }); }).then(function () { toast(f.charAt(0) + f.slice(1).toLowerCase() + ' emails chosen. Press Schedule to plan them.'); drop('tauto:' + db); var t = tripById(S.cur); if (t) t.tags = (t.tags || []).concat([f]); draw(); }).catch(function (x) { toast(errText(x)); }); };
  W.lvPlanTrip = function (id, btn) { dlg('Start the automation for this trip?', '<p>LTI will schedule this trip’s automation emails and tasks for the client. Nothing is sent before each email’s date, and you can stop any of them on the trip.</p>', 'Yes, start the automation', function () { cl(); planTripNoAsk(id, btn); }); };
  /* 1.11.17: the trip's Client payments, above the payment schedule and invoices: every client payment recorded for the trip, including
   * the automatic $50 initial payment of an imported statement, with the trip's value, paid and balance due. */
  function tripClientPayments(t) {
    if (!can('finance.view')) return '';
    var s = load('cpay:' + t.db, '/trips/' + t.db + '/client-payments', 30000);
    return view(s, function (d) { var it = d.items || [], sm = d.summary || {}, ccy = sm.currency || 'USD';
      var kpi = '<div class="lti-kpis lv-cpkpi"><div><span class="mu">Trip value</span><b>' + e(money2(Number(sm.value || 0), ccy)) + '</b></div><div><span class="mu">Paid</span><b>' + e(money2(Number(sm.paid || 0), ccy)) + '</b></div><div><span class="mu">Balance due</span><b>' + e(money2(Number(sm.balance || 0), ccy)) + '</b>' + (sm.finalPaymentDate ? '<span class="mu lv-small">by ' + fmtIso(sm.finalPaymentDate) + '</span>' : '') + '</div></div>';
      var rows = it.map(function (x) { return '<tr' + (x.status === 'reversed' ? ' class="mu"' : '') + '><td class="lv-nowrap">' + fmtIso(x.receivedOn) + '</td><td><b>' + e(x.label) + '</b>' + (x.auto ? ' <span class="pl Planning">Auto</span>' : '') + (x.reference ? '<span class="mu lv-small lv-block">' + e(x.reference) + '</span>' : '') + '</td><td>' + e(x.booking || '—') + '</td><td>' + e(({ other: 'Other', bank_transfer: 'Bank transfer', cash: 'Cash', check: 'Check', card_external: 'Card (outside LTI)' })[x.method] || x.method || '') + '</td><td class="lv-num">' + e(money2(Number(x.amount), x.currency)) + (x.status === 'reversed' ? ' <span class="pl Draft">Reversed</span>' : '') + '</td></tr>'; }).join('');
      return '<section class="cd lv-card"><div class="row sp"><h2 class="lv-h2" style="margin:0">Client payments</h2><span class="mu lv-small">' + it.length + ' recorded</span></div>' + kpi +
        (it.length ? '<table class="t2" data-nopaging="1"><thead><tr><th>Date</th><th>Payment</th><th>Booking</th><th>Method</th><th class="lv-num">Amount</th></tr></thead><tbody>' + rows + '</tbody></table>' : '<p class="mu">No client payments recorded for this trip yet.</p>') + '</section>'; });
  }
  /* 1.11.17: the bell. Clicking a notification opens what it is about in a window (task, trip, booking, contact, email, invoice, statement)
   * and marks it read. "Mark all as read" sits at the top. A notification whose record was deleted says so instead of doing nothing. */
  var NB = { open: false, items: null, unread: 0 };
  var NBK = { task: 'Task', trip: 'Trip', booking: 'Booking', contact: 'Contact', email: 'Email', invoice: 'Invoice', statement: 'Commission statement' };
  var NBI = { task: 'check', trip: 'plane', booking: 'doc', contact: 'home', email: 'mail', invoice: 'dollar', statement: 'dollar' };
  function nbBadge() { var b = document.querySelector('#top button[aria-label^="Notifications"]'); if (!b) return; var n = NB.unread, g = b.querySelector('.nbadge');
    b.setAttribute('aria-label', 'Notifications' + (n ? ', ' + n + ' unread' : '')); if (!n) { if (g) g.remove(); return; } if (!g) { g = document.createElement('span'); g.className = 'nbadge'; b.append(g); } g.textContent = n > 9 ? '9+' : String(n); }
  function nbHtml() { var it = (NB.items || []).slice(0, 30);
    return '<div class="lv-nb" role="dialog" aria-label="Notifications"><header><b>Notifications</b>' + (NB.unread ? '<span class="lv-nbcount">' + NB.unread + ' unread</span>' : '') + '<span style="flex:1"></span><button class="btn o s" onclick="lvNbAll()"' + (NB.unread ? '' : ' disabled') + '>Mark all as read</button></header>' +
      (NB.items === null ? '<div class="lv-loading"><span></span>Loading…</div>' : it.length ? '<ul>' + it.map(function (n) { return '<li><button class="lv-nbi' + (n.read ? '' : ' unread') + '" onclick="lvNbOpen(' + n.id + ')">' + ic(NBI[n.refType] || 'bolt', 14) + '<span><b>' + e(n.message) + '</b><em>' + e(fdt(n.createdAt)) + (NBK[n.refType] ? ' · ' + NBK[n.refType] : '') + '</em></span></button></li>'; }).join('') + '</ul>' : '<p class="mu lv-nbempty">No notifications yet.</p>') +
      '<footer><button class="btn o s" onclick="lvNbClose();go(\'notifications\')">See all notifications</button></footer></div>'; }
  function nbRender() { var el = document.getElementById('lvNb'); if (!NB.open) { if (el) el.remove(); return; } if (!el) { el = document.createElement('div'); el.id = 'lvNb'; document.body.appendChild(el); }
    el.innerHTML = nbHtml(); var b = document.querySelector('#top button[aria-label^="Notifications"]'); if (b) { var r = b.getBoundingClientRect(); el.style.top = Math.round(r.bottom + 8) + 'px'; el.style.right = Math.max(8, Math.round(innerWidth - r.right - 8)) + 'px'; } }
  function nbLoad() { return api('GET', '/notifications').then(function (d) { NB.items = d.items || []; NB.unread = d.unread || 0; nbBadge(); }); }
  W.lvNbClose = function () { NB.open = false; nbRender(); };
  W.lvNbAll = function () { api('POST', '/notifications/read-all', {}).then(function (d) { NB.items = d.items || []; NB.unread = d.unread || 0; nbRender(); nbBadge(); drop('notifs'); }, function (x) { toast(errText(x)); }); };
  function nbGo(o) {
    if (o.type === 'task' && W.opTaskView) return W.opTaskView(o.id); if (o.type === 'email' && W.cmEmail) return W.cmEmail(o.id); if (o.type === 'contact' && W.lcOpen) return W.lcOpen(o.id);
    if (o.type === 'booking' && W.lvBkEditDb) return W.lvBkEditDb(o.id); if (o.type === 'trip' || (o.type === 'booking' && o.tripId)) { S.cur = 'd' + (o.type === 'trip' ? o.id : o.tripId); S.tsec = o.type === 'trip' ? 'Overview' : 'Bookings'; return go('trip'); }
    if (o.type === 'invoice') return W.fiOpen ? W.fiOpen('invoice', o.id) : go('invoices'); if (o.type === 'statement') return go('commission'); }
  W.lvNbOpen = function (id) { NB.open = false; nbRender();
    api('GET', '/notifications/' + id + '/item').then(function (d) { (NB.items || []).forEach(function (n) { if (n.id === id && !n.read) { n.read = true; NB.unread = Math.max(0, NB.unread - 1); } }); nbBadge(); drop('notifs');
      var n = d.notification, it = d.item;
      if (!d.exists) { dlg('This item no longer exists', '<p>' + e(n.message) + '</p><p class="mu">The ' + e((NBK[n.refType] || 'record').toLowerCase()) + ' this notification was about has been deleted, or you can no longer see it.</p>', 'Dismiss notification', function () { api('POST', '/notifications/' + n.id + '/dismiss', {}).then(function () { cl(); toast('Notification dismissed'); nbLoad(); }, function (x) { toast(errText(x)); }); }); return; }
      var lines = it.lines && it.lines.length ? '<dl class="lv-nbdl">' + it.lines.map(function (l) { return '<dt>' + e(l[0]) + '</dt><dd>' + e(l[1]) + '</dd>'; }).join('') + '</dl>' : '';
      dlg(it.kind + ': ' + it.title, '<p class="mu lv-small">' + e(n.message) + ' · ' + e(fdt(n.createdAt)) + '</p>' + lines, it.open ? 'Open ' + it.kind.toLowerCase() : 'Close', function () { cl(); if (it.open) nbGo(it.open); });
    }, function (x) { toast(errText(x)); }); };
  document.addEventListener('click', function (ev) { var t = ev.target, b = t && t.closest ? t.closest('#top button[aria-label^="Notifications"]') : null;
    if (b) { ev.preventDefault(); ev.stopPropagation(); NB.open = !NB.open; nbRender(); if (NB.open) nbLoad().then(nbRender, function () { NB.items = []; nbRender(); }); return; }
    if (NB.open && !(t && t.closest && t.closest('#lvNb'))) { NB.open = false; nbRender(); } }, true);
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && NB.open) { NB.open = false; nbRender(); } });
  /* 1.11.30: Esc closes an open window or menu; a click outside closes an open menu (Actions, row menus). */
  /* 1.11.31: no client portal — clients get a trip link that opens without signing in, any time, as often as they like. */
  (function () { try { N.forEach(function (sec) { (sec[3] || []).forEach(function (g) { (g[1] || []).forEach(function (it) { if (it[1] === 'Client portal') it[1] = 'Client view'; }); }); }); } catch (x) { } })();
  var PORTAL_TXT = [[/Click ‘Publish’ to share the itinerary on the client portal\.?/g, 'Click ‘Publish’, then ‘Send itinerary’ to email the client their link (no sign-in needed).'],
    [/Click 'Publish' to share the itinerary on the client portal\.?/g, "Click 'Publish', then 'Send itinerary' to email the client their link (no sign-in needed)."],
    [/Copy client portal link/g, 'Copy client link'], [/Client-visible documents appear in the client portal; internal ones never do\./g, 'Client-visible documents can be shared with the client; internal ones never are.'],
    [/shown to travelers in the client portal/gi, 'shown to travelers on their trip link'], [/in the client portal/gi, 'on the client link'], [/the client portal/gi, 'client links'], [/Client portal/g, 'Client view'], [/client portal/gi, 'client view']];
  function noPortal() { var roots = [document.getElementById('m'), document.getElementById('ov'), document.querySelector('.dd')]; roots.forEach(function (r) { if (!r) return;
      var w = document.createTreeWalker(r, NodeFilter.SHOW_TEXT, null), n; while ((n = w.nextNode())) { var v = n.nodeValue; if (!/portal/i.test(v)) continue; var o = v; PORTAL_TXT.forEach(function (p) { v = v.replace(p[0], p[1]); }); if (v !== o) n.nodeValue = v; } });
    var m = document.getElementById('m'); if (!m) return; var pa = m.querySelector('[data-live="portal-access"]'); if (pa) { var h = pa.previousElementSibling; if (h && /^h2$/i.test(h.tagName)) h.remove(); pa.remove(); } }
  document.addEventListener('keydown', function (ev) { if (ev.key !== 'Escape') return; var ov = document.getElementById('ov');
    if (ov && ov.querySelector('.mo')) { ev.preventDefault(); if (typeof W.cl === 'function') W.cl(); else ov.innerHTML = ''; return; }
    if (S.menu != null) { S.menu = null; draw(); } });
  document.addEventListener('click', function (ev) { if (S.menu == null) return; var t = ev.target; if (t && t.closest && (t.closest('.dd') || t.closest('[onclick*="S.menu"]') || t.closest('[onclick*="mn("]'))) return; S.menu = null; draw(); }, true);
  function tripActivity(t) {
    var s = load('tact:' + t.db, '/activity?entityType=trip&entityId=' + t.db, 60000);
    return view(s, function (d) { var it = d.items || [];
      if (!it.length) return '<section class="cd lv-card"><p class="mu">No activity recorded for this trip yet. Changes, emails, approvals and payments appear here as they happen.</p></section>';
      return '<section class="cd lv-card"><ol class="lv-feed">' + it.map(function (a) { return '<li><span class="lv-feed-at">' + fdt(a.at) + '</span><span>' + e(a.summary || a.type) + '</span><span class="mu lv-small">' + e(a.by || 'System') + '</span></li>'; }).join('') + '</ol></section>'; });
  }
  function wrapTsec() {
    if (typeof W.tsecX !== 'function' || W.tsecX.__lv) return;
    var prev = W.tsecX; W.tsecX = function (t, sec) { if (t && t.db) { if (sec === 'Emails') return tripEmails(t); if (sec === 'Automations' || sec === 'Workflows') return tripAutomation(t); if (sec === 'Activity') return tripActivity(t); if (sec === 'Payments') return tripClientPayments(t) + String(prev(t, sec)).replace('No invoices or payments for this trip yet.', 'No invoices for this trip yet.'); } return prev(t, sec); }; W.tsecX.__lv = 1;
    try { TSEC.forEach(function (g) { g[1] = g[1].filter(function (i) { return i[0] !== 'Workflows'; }); }); } catch (x) { }
  }

  /* Proposal: publish, then open a real email draft to the primary traveler for review before it is queued. */
  var protoPropSend = W.propSend;
  W.propSend = function (id) { var t = tripById(id); if (!t || !t.db) return protoPropSend && protoPropSend(id);
    if (!can('trips.publish')) { toast('Your role cannot publish trips'); return; }
    var c = (S.cm || []).find(function (x) { return x.id === t.cid; }), cid = c && /^dc\d+$/.test(c.id) ? Number(c.id.slice(2)) : null;
    // 1.11.9: the client gets a direct link to the trip (laid out like the itinerary preview), no sign-in needed
    var link = '';
    Promise.resolve(W.itPublish ? W.itPublish(id) : null).then(function () { return tripLink(t.db); }).then(function (u) { link = u;
      return api('POST', '/emails', { tripId: t.db, contactId: cid, to: c && c.e ? c.e : '', subject: 'Your itinerary: ' + t.n,
        body: 'Hi ' + ((c && c.f) || 'there') + ',\n\nYour itinerary for ' + t.n + ' is ready. You can view it here, on your phone or computer, with no sign-in needed:\n' + u + '\n\nA PDF copy is attached, to save or print.\n\nIf you would like any changes, just reply to this email.\n\nWarm regards,\n' + (X.me || '') });
    }).then(function (r) { // 1.11.29: attach the itinerary as a PDF too
        if (!r || !r.email) return r; return api('POST', '/trips/' + t.db + '/itinerary-pdf', {}).then(function (pdf) { return api('POST', '/emails/' + r.email.id + '/attachments', { documentId: pdf.documentId }); })
          .then(function () { return r; }, function (x) { toast('Itinerary sent without the PDF: ' + errText(x)); return r; }); })
      .then(function (r) { drop('tauto:' + t.db); toast('Itinerary published, with the PDF attached. Review the email and queue it.'); if (r && r.email && W.cmEmail) W.cmEmail(r.email.id); })
      .catch(function (x) { toast(errText(x)); }); };

  /* 1.11.9: the client's trip link (itinerary.html#t<token>): the same page as the itinerary preview, no sign-in */
  var TLINK = {};
  function tripLink(db) { if (TLINK[db]) return Promise.resolve(TLINK[db]);
    return api('POST', '/trips/' + db + '/share-link', {}).then(function (r) { var u = new URL('itinerary.html', location.origin + location.pathname).href + '#' + r.token; TLINK[db] = u; return u; }); }
  W.lvTripLinkCopy = function (db) { tripLink(db).then(function (u) { try { navigator.clipboard.writeText(u); toast('Client link copied'); } catch (x) { prompt('Client link', u); } }, function (x) { toast(errText(x)); }); };
  W.lvTripLinkCopyLim = function (db) { api('POST', '/trips/' + db + '/share-link', { limited: true }).then(function (r) { var u = new URL('itinerary.html', location.origin + location.pathname).href + '#' + r.token; try { navigator.clipboard.writeText(u); toast('Link for Limited travelers copied (no prices or payments)'); } catch (x) { prompt('Link for Limited travelers', u); } }, function (x) { toast(errText(x)); }); }; /* 1.11.53 */
  W.lvTripLinkOpen = function (db) { var w = W.open('about:blank', '_blank'); tripLink(db).then(function (u) { if (w) w.location = u; else location.href = u; }, function (x) { if (w) w.close(); toast(errText(x)); }); };
  function portalLink() {
    var trips = (S.trips || []).filter(function (x) { return x.db && x.st !== 'Archived'; }); var t = tripById(S.cur); if (!t || !t.db) t = trips[0];
    if (!t) return hd('Client portal') + emp('eye', 'No trips yet', 'Create a trip to see what the client will see.');
    S.cur = t.id; var db = t.db, u = TLINK[db];
    if (!u) { tripLink(db).then(function () { if (S.pg === 'portal' || S.pg === 'clientview') draw(); }, function (x) { toast(errText(x)); }); }
    var pick = '<select aria-label="Trip" onchange="S.cur=this.value;draw()">' + trips.map(function (x) { return '<option value="' + e(x.id) + '"' + (x.id === t.id ? ' selected' : '') + '>' + e(x.n) + '</option>'; }).join('') + '</select>';
    var bar = '<div class="lv-cpbar">' + pick + '<span style="flex:1"></span><button class="btn o s" onclick="S.pg=\'trip\';draw()">Back to trip</button><button class="btn o s" onclick="lvPrevBg(' + db + ')">' + ic('image', 14) + ' Change background photo</button>' +
      '<button class="btn o s" onclick="lvTripLinkCopy(' + db + ')">Copy client link</button><button class="btn o s" title="The same trip with no prices, totals or payments" onclick="lvTripLinkCopyLim(' + db + ')">Copy link for Limited travelers</button><button class="btn o s" onclick="lvTripLinkOpen(' + db + ')">Open as the client sees it</button>' + (can('trips.publish') ? '<button class="btn s" onclick="propSend(\'' + e(t.id) + '\')">Send to client</button>' : '') + '</div>';
    var frame = u ? '<iframe class="lv-cpframe" title="Client view of ' + e(t.n) + '" src="' + e(u) + '" loading="lazy"></iframe>' : '<div class="lv-loading" role="status"><span></span>Loading…</div>';
    return hd('Client portal', '', 'Exactly what the client sees when you send the trip: the same page as the itinerary preview. Internal notes, confirmation numbers and commission are never included.') + bar + frame;
  }
  var PORTAL0 = Pg.portal;
  Pg.portal = function () { return X.role === 'Traveler' ? (PORTAL0 ? PORTAL0() : '') : portalLink(); };
  /* Traveler permissions are saved to the trip. */
  W.trvPerm = function (i, v) { var t = tripById(S.cur); if (!t || !t.tvx || !t.tvx[i]) return;
    if (v === 'Primary') t.tvx.forEach(function (x) { if (x.perm === 'Primary') x.perm = 'Full'; });
    t.tvx[i].perm = v; if (v === 'Primary') t.cid = t.tvx[i].cid; draw(); if (!t.db) return;
    var map = { Primary: 'primary', Full: 'full', Limited: 'limited' };
    api('PUT', '/trips/' + t.db + '/travelers', { travelers: t.tvx.filter(function (x) { return /^dc\d+$/.test(String(x.cid)); }).map(function (x) { return { contactId: Number(String(x.cid).slice(2)), permission: map[x.perm] || 'full' }; }) })
      .then(function () { toast('Traveler permission saved'); }).catch(function (x) { toast('Not saved: ' + errText(x)); }); };

  /* CSV imports write to the database. */
  function csvRows(txt) { var rows = [], row = [], f = '', q = false; txt = String(txt || '').replace(/\r\n?/g, '\n');
    for (var i = 0; i < txt.length; i++) { var ch = txt[i]; if (q) { if (ch === '"' && txt[i + 1] === '"') { f += '"'; i++; } else if (ch === '"') q = false; else f += ch; }
      else if (ch === '"') q = true; else if (ch === ',') { row.push(f.trim()); f = ''; } else if (ch === '\n') { row.push(f.trim()); rows.push(row); row = []; f = ''; } else f += ch; }
    if (f || row.length) { row.push(f.trim()); rows.push(row); } return rows.filter(function (r) { return r.some(function (x) { return x; }); }); }
  function csvDialog(title, help, ph, run) {
    dlgW(title, '<p class="mu">' + help + '</p><textarea id="lvcsv" rows="7" placeholder="' + e(ph) + '"></textarea><label class="btn o s lv-pk-up" style="margin-top:8px">Choose a CSV file<input type="file" accept=".csv,text/csv" onchange="var r=new FileReader();r.onload=function(){document.getElementById(\'lvcsv\').value=r.result};r.readAsText(this.files[0])"></label><div id="lvcsvres" class="lv-small" style="margin-top:8px"></div><div class="err" id="er"></div>', 'Import', function () {
      var rows = csvRows((document.getElementById('lvcsv') || {}).value); if (rows.length && /name|trip|supplier/i.test(rows[0].join(' '))) rows.shift();
      if (!rows.length) { document.getElementById('er').textContent = 'Paste at least one row.'; return; }
      var out = document.getElementById('lvcsvres'), ok = 0, bad = [];
      rows.reduce(function (p, r, i) { return p.then(function () { out.textContent = 'Importing ' + (i + 1) + ' of ' + rows.length + '…'; return run(r).then(function () { ok++; }).catch(function (x) { bad.push('Row ' + (i + 1) + ' (' + (r[0] || '') + '): ' + errText(x)); }); }); }, Promise.resolve())
        .then(function () { out.innerHTML = '<b>' + ok + ' imported.</b>' + (bad.length ? '<br>' + bad.map(e).join('<br>') : ''); toast(ok + ' imported' + (bad.length ? ', ' + bad.length + ' skipped' : '')); if (W.lcReload) try { W.lcReload(); } catch (x) { } });
    }, 640);
  }
  var SUPCAT = { lodging: 'hotel', hotel: 'hotel', accommodation: 'hotel', airline: 'airline', air: 'airline', flight: 'airline', cruise: 'cruise', 'cruise line': 'cruise', transport: 'ground_transport', transfer: 'ground_transport', 'ground transport': 'ground_transport', tour: 'tour_operator', 'tour operator': 'tour_operator', restaurant: 'restaurant', dining: 'restaurant', dmc: 'dmc', activity: 'activity', activities: 'activity', insurance: 'insurance' };
  W.supImportCsv = function () { if (!can('suppliers.manage')) { toast('Your role cannot add suppliers'); return; }
    csvDialog('Import suppliers (CSV)', 'One supplier per row: <b>name, category, commission %, email, phone</b>. Categories: hotel, airline, cruise, transport, tour operator, restaurant, DMC, activity, insurance, other. Suppliers that already exist are skipped.', 'Viking River Cruises, cruise, 15',
      function (r) { if (!r[0]) return Promise.reject(new ApiError(422, 'Name is missing'));
        if ((S.sup || []).some(function (s) { return String(s[0]).toLowerCase() === r[0].toLowerCase(); })) return Promise.reject(new ApiError(409, 'Already exists'));
        return api('POST', '/suppliers', { name: r[0], category: SUPCAT[String(r[1] || '').toLowerCase()] || 'other', commissionRate: r[2] === '' || r[2] == null ? null : Number(String(r[2]).replace('%', '')), email: r[3] || '', phone: r[4] || '' })
          .then(function (d) { var s = d.supplier; if (s) { var n = [s.name, 0, 'ds' + s.id, 'Other', '', 1]; n.db = s.id; S.sup.push(n); } }); }); };
  var BKCAT = { hotel: 'accommodation', lodging: 'accommodation', accommodation: 'accommodation', flight: 'flight', air: 'flight', cruise: 'cruise', transfer: 'transfer', activity: 'activity', tour: 'tour', dining: 'dining', insurance: 'insurance' };
  W.bkImportCsv = function () { if (!can('bookings.manage')) { toast('Your role cannot create bookings'); return; }
    csvDialog('Import bookings (CSV)', 'One booking per row: <b>trip name, supplier, type, amount, start date (YYYY-MM-DD), confirmation number, commission %</b>. The trip must already exist in LTI. A supplier that isn\'t in LTI yet is created.', 'Bailey Mississippi River, Viking River Cruises, cruise, 12450, 2026-07-25, 8841023, 16',
      function (r) { var t = (S.trips || []).find(function (x) { return x.db && String(x.n).toLowerCase() === String(r[0] || '').toLowerCase(); });
        if (!t) return Promise.reject(new ApiError(422, 'No trip named “' + (r[0] || '') + '”. Create the trip first'));
        var sp = r[1] ? (S.sup || []).find(function (s) { return s.db && String(s[0]).toLowerCase() === r[1].toLowerCase(); }) : null;
        var supP = !r[1] || sp ? Promise.resolve(sp ? sp.db : null) : api('POST', '/suppliers', { name: r[1], category: 'other' }).then(function (d) { var s = d.supplier, n = [s.name, 0, 'ds' + s.id, 'Other', '', 1]; n.db = s.id; S.sup.push(n); return s.id; });
        return supP.then(function (sid) { return api('POST', '/bookings', { tripId: t.db, supplierId: sid, category: BKCAT[String(r[2] || '').toLowerCase()] || 'other', amount: r[3] ? Number(String(r[3]).replace(/[$,]/g, '')) : null, startDate: r[4] || null, confirmationNumber: r[5] || '', commissionRate: r[6] ? Number(String(r[6]).replace('%', '')) : null, status: r[5] ? 'confirmed' : 'pending' }); }); }); };

  /* Help: how the live system works (no tour of sample data). */
  W.tourStart = function () { var steps = [['Dashboard', 'Your sales, commission, payments due and tasks, calculated from your records.', 'dashboard'], ['Trips', 'Every trip, by status. Drag a card to change its status, or open it to build the itinerary.', 'trips'], ['Import statement', 'Upload a Viking agency or client statement: LTI creates the contacts, trip and booking and schedules the client emails.', 'stmt'], ['Automations', 'Workflows that send emails and create tasks when something happens on a trip.', 'automations'], ['Library', 'Your itineraries, photos and templates, ready to reuse.', 'libit']];
    var i = 0; var show = function () { var s = steps[i]; go(s[2]); dlg('Tour ' + (i + 1) + '/' + steps.length + ' · ' + s[0], '<p>' + e(s[1]) + '</p>', i < steps.length - 1 ? 'Next' : 'Finish', function () { i++; if (i < steps.length) show(); else { cl(); toast('Tour complete'); } }); }; show(); };

  /* Replace leftover sample settings with the agency's own details and staff. */
  var prodDone = false;
  function prodData() { if (prodDone || !X || !X.set) return; var s = store.sett && store.sett.data; if (!s) { load('sett', '/settings'); return; } prodDone = true;
    var a = s.agency || {}; X.set.agency = a.name || X.set.agency; X.set.agencyEmail = a.email || ''; X.set.agencyPhone = a.phone || '';
    X.set.profile = { name: X.me || '', title: '', email: '', phone: '' }; X.set.aiUsed = 0;
    var team = {}; (S.users || []).forEach(function (u) { var n = Array.isArray(u) ? u[0] : (u && (u.name || u.fullName)); if (n) team[n] = { role: 'Advisor', title: '', spec: '', tz: (s.regional && s.regional.timezone) || 'America/New_York' }; }); X.team = team; X.splits = {};
    /* Trip tag choices: the cruise automation folders, Viking, and every tag already used on a trip (the old list was sample tags). */
    var used = {}; ['RIVERS', 'OCEANS', 'EXPEDITIONS', 'Viking'].concat.apply([], (S.trips || []).map(function (t) { return t.tg || []; })).forEach(function (x) { if (x) used[x] = 1; });
    ['RIVERS', 'OCEANS', 'EXPEDITIONS', 'Viking'].forEach(function (x) { used[x] = 1; });
    X.tripTags = Object.keys(used).sort(function (a, b) { var A = /^(RIVERS|OCEANS|EXPEDITIONS)$/.test(a), B = /^(RIVERS|OCEANS|EXPEDITIONS)$/.test(b); return A === B ? a.localeCompare(b) : A ? -1 : 1; });
    Object.keys(X.supx || {}).forEach(function (k) { if (/\(demo\)/.test(k) || !X.supx[k]._db && !(S.sup || []).some(function (x) { return x[0] === k; })) delete X.supx[k]; });
  }

  try { wrapTsec(); } catch (x) { }
  /* ================================================= UI POLISH (1.9.0) */
  /* Menu: drop only true duplicates (each page stays reachable from its main place); fix group labels. */
  (function () {
    try {
      var drop = { bo: ['stmt', 'tags', 'terms'], li: ['libau'] };   // Import statement lives under Trips; Tags/Terms are Settings tabs; Automations lives under Automate
      N.forEach(function (n) {
        (n[3] || []).forEach(function (g) {
          if (drop[n[0]]) g[1] = g[1].filter(function (i) { return drop[n[0]].indexOf(i[0]) < 0; });
          if (n[1] === 'Reporting' && g[0] === 'Library') g[0] = 'Reports';
          g[1].forEach(function (i) { if (i[0] === 'libta') i[1] = 'Task templates'; if (i[0] === 'libwf') i[1] = 'Workflow references'; });
        });
        n[3] = (n[3] || []).filter(function (g) { return g[1].length; });
      });
    } catch (x) { }
  })();
  /* Plain-language page subtitles instead of technical ones. */
  var SUBS = { 'Live records from the LTI database': 'Clients, travelers and suppliers', 'Agency configuration stored in the database': 'How LTI works for your agency',
    'Messages composed in LTI, their send attempts and results': 'Emails sent, scheduled and waiting for review', 'Live reports calculated from recorded data': 'Sales, bookings and commission' };
  function uiPolish() {
    var m = document.getElementById('m'); if (!m) return;
    m.querySelectorAll('.hd p, .hd .mu, .hd span').forEach(function (p) { var t = (p.textContent || '').trim(); if (SUBS[t]) p.textContent = SUBS[t]; });
    // scope pills (All / My / Shared) sit under the page title, not above it
    var a = m.firstElementChild, b = a && a.nextElementSibling;
    if (a && b && a.classList.contains('lti-pills') && b.classList.contains('hd')) m.insertBefore(b, a);
    try { N.forEach(function (n) { (n[3] || []).forEach(function (g) { g[1].forEach(function (i) { if (i[0] === 'libta') i[1] = 'Task templates'; if (i[0] === 'libwf') i[1] = 'Workflow references'; }); }); }); } catch (x) { }
    document.body.classList.toggle('lv-ui', true);
  }

  /* Email setup: one-click settings for Brevo (free, built for automated email) or the Network Solutions mailbox. */
  W.lvMailPreset = function (p) {
    var P = { brevo: { host: 'smtp-relay.brevo.com', port: 587, enc: 'tls', user: 'Brevo SMTP login', pass: 'Brevo SMTP key' },
      netsol: { host: 'netsol-smtp-oxcs.hostingplatform.com', port: 587, enc: 'tls', user: 'The full mailbox address', pass: 'The mailbox password' } }[p]; if (!P) return;
    var s = function (id, v) { var el = document.getElementById(id); if (el) el.value = v; };
    s('msHost', P.host); s('msPort', P.port); s('msEnc', P.enc);
    var u = document.getElementById('msUser'), pw = document.getElementById('msPass');
    if (u) { if (p === 'brevo' && /@luxurytravelinstitute\.com$/i.test(u.value)) u.value = ''; u.placeholder = P.user; }
    if (pw) pw.placeholder = P.pass;
    var h = document.getElementById('msPresetHint'); if (h) h.innerHTML = p === 'brevo' ? 'Brevo filled in. Enter your <b>SMTP login</b> and <b>SMTP key</b> from Brevo › SMTP &amp; API, keep <b>Send from</b> as an address on your verified domain, then <b>Save</b> and send a test.' : 'Network Solutions filled in. Enter the mailbox address and password, then <b>Save</b> and send a test.';
    toast(p === 'brevo' ? 'Brevo settings filled in' : 'Network Solutions settings filled in');
  };

  /* ================================================= 1.10.0 */
  var V = { tab: 'Account', staff: null };
  function put(key, path, d) { store[key] = { path: path, data: d, error: null, loading: false, at: Date.now() }; }
  function me() { return W.__LTI_USER || {}; }
  function isAdmin() { var r = me().role; return r === 'owner' || r === 'admin'; }
  function fld(id, label, v, extra, hint) { return '<div><label for="' + id + '">' + label + '</label><input id="' + id + '" value="' + e(v == null ? '' : v) + '" ' + (extra || '') + '>' + (hint ? '<p class="lv-small mu">' + hint + '</p>' : '') + '</div>'; }
  function val2(id) { var x = document.getElementById(id); return x ? x.value.trim() : ''; }
  function busy(b, on) { if (!b) return; b.disabled = !!on; b.classList.toggle('busy', !!on); }
  function showErr(id, x) { var el = document.getElementById(id); if (el) el.textContent = errText(x); else toast(errText(x)); }

  /* ---- Profile settings (avatar menu), like Tern: account, password, integrations ---- */
  function profilePage() {
    var tabsList = ['Account', 'Password', 'Appearance'].concat(isAdmin() ? ['Travel Insured', 'Quo phone'] : []);
    if (tabsList.indexOf(V.tab) < 0) V.tab = 'Account';
    var bar = '<div class="lv-ptabs" role="tablist">' + tabsList.map(function (t) { return '<button role="tab" class="' + (V.tab === t ? 'on' : '') + '" onclick="lvPTab(\'' + t + '\')">' + t + '</button>'; }).join('') + '</div>';
    return hd('Profile settings', '', 'Your account and the apps LTI connects to') + '<div class="lv-page">' + bar + profBody(V.tab) + '</div>';
  }
  function profBody(tab) {
    var body = '', V0 = { tab: tab };
    if (V0.tab === 'Account') body = view(load('prof', '/profile'), function (d) { var p = d.profile;
      var ini = String(p.fullName || p.email || '?').split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join('').toUpperCase();
      var photo = '<section class="cd lv-card lv-mail lv-photo"><h2 class="lv-h2">Profile photo</h2><div class="lv-photo-row"><div class="lv-avatar lv-avatar-lg">' + (p.avatarUrl ? '<img src="' + e(p.avatarUrl) + '&w=400" alt="Your profile photo">' : '<span>' + e(ini) + '</span>') + '</div>' +
        '<div><p class="lv-small mu" style="margin:0 0 10px">Shown on your profile button and in the staff list. JPG, PNG or WebP, up to 5 MB. A square photo looks best.</p><div class="row" style="gap:8px"><label class="btn o s" style="cursor:pointer">' + (p.avatarUrl ? 'Change photo' : 'Upload photo') + '<input type="file" accept="image/jpeg,image/png,image/webp" style="display:none" onchange="lvAvatarUp(this.files)"></label>' +
        (p.avatarUrl ? '<button class="btn o s" onclick="lvAvatarDel(this)">Remove</button>' : '') + '</div><div class="err" id="avErr" role="alert"></div></div></div></section>';
      return photo + '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Your account</h2><div class="lv-2col">' + fld('pfName', 'Full name', p.fullName, 'maxlength="120" autocomplete="name"') + fld('pfPhone', 'Phone', p.phone, 'autocomplete="tel"') + '</div>' +
        '<div class="lv-2col">' + fld('pfEmail', 'Email (used to sign in)', p.email, 'type="email" autocomplete="email"', 'Each account has its own email.') + fld('pfCur', 'Current password', '', 'type="password" autocomplete="current-password"', 'Only needed when you change your email.') + '</div>' +
        '<p class="lv-small mu">Role: ' + e(p.roleName || '') + '</p><div class="err" id="pfErr" role="alert"></div><div class="row" style="justify-content:flex-end"><button class="btn g1" onclick="lvProfSave(this)">Save</button></div></section>'; });
    else if (V0.tab === 'Appearance') body = lvAppearance();
    else if (V0.tab === 'Password') body = '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Change your password</h2><div class="lv-2col">' + fld('pwCur', 'Current password', '', 'type="password" autocomplete="current-password"') + '<div></div>' + fld('pwNew', 'New password', '', 'type="password" autocomplete="new-password" minlength="12"', 'At least 12 characters.') + fld('pwNew2', 'Repeat new password', '', 'type="password" autocomplete="new-password"') + '</div><div class="err" id="pwErr" role="alert"></div><div class="row" style="justify-content:flex-end"><button class="btn g1" onclick="lvPwSave(this)">Change password</button></div></section>';
    else if (V0.tab === 'Travel Insured') body = view(load('ti', '/integrations/travelinsured'), function (t) {
      return '<div class="lv-mailrow"><section class="cd lv-card lv-mail"><div class="row sp"><h2 class="lv-h2">Travel Insured International</h2>' + (t.configured ? '<span class="pl Confirmed">Connected</span>' : '<span class="pl Draft">Not connected</span>') + '</div>' +
        '<p class="lv-small mu">Get trip insurance quotes from a trip, using the travelers’ names, birth dates and home state (filled in from the guest information form).</p>' +
        '<div class="lv-2col">' + fld('tiAgency', 'Agency number', t.agencyNumber, 'maxlength="40" spellcheck="false"') + fld('tiAgent', 'Agent ID (optional)', t.agentId, 'maxlength="40" spellcheck="false"') + '</div>' +
        fld('tiEndpoint', 'API address (GraphQL endpoint)', t.endpoint, 'placeholder="https://…travelinsured.com/…" spellcheck="false"', 'Given by your Travel Insured account manager.') +
        '<div class="lv-2col">' + fld('tiKey', 'Access key', '', 'type="password" autocomplete="off" placeholder="' + (t.accessKeySaved ? '•••••••• saved, leave empty to keep' : 'x-api-key') + '"') + fld('tiTok', 'API key', '', 'type="password" autocomplete="off" placeholder="' + (t.apiTokenSaved ? '•••••••• saved, leave empty to keep' : 'API key (API token)') + '"') + '</div>' +
        '<div class="err" id="tiErr" role="alert"></div><p class="lv-small ' + (t.lastTest && !t.lastTest.ok ? 'lv-down' : 'mu') + '">' + (t.lastTest ? 'Last test ' + e(t.lastTest.at) + ': ' + e(t.lastTest.message) : 'Not tested yet.') + '</p>' +
        '<div class="row" style="justify-content:flex-end;gap:8px"><button class="btn o" onclick="lvTiTest(this)"' + (t.configured ? '' : ' disabled') + '>Test connection</button><button class="btn g1" onclick="lvTiSave(this)">Save</button></div></section>' +
        '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">How to connect</h2><ol class="lv-small lv-dns"><li>Your agent login (TAP) is not enough for an app to quote: ask your Travel Insured account manager for <b>API access</b> for your agency.</li><li>They send your <b>agency number</b>, <b>agent ID</b>, an <b>API key</b>, an <b>access key</b> and the <b>API address</b>.</li><li>Enter them here with your agency number, then Test connection.</li><li>Open a trip › Overview › <b>Travel insurance quote</b>.</li></ol><p class="lv-small mu">Keys are stored encrypted and never shown again.</p></section></div></div>'; });
    else if (V0.tab === 'Quo phone') body = view(load('quo', '/integrations/quo'), function (q) {
      return '<div class="lv-mailrow"><section class="cd lv-card lv-mail"><div class="row sp"><h2 class="lv-h2">Quo (formerly OpenPhone)</h2>' + (q.configured ? '<span class="pl Confirmed">Connected</span>' : '<span class="pl Draft">Not connected</span>') + '</div>' +
        '<p class="lv-small mu">Incoming and outgoing calls on your Quo numbers appear in Calls › Call history, matched to the contact by phone number. Missed calls ring the bell.</p>' +
        fld('quoKey', 'Quo API key', '', 'type="password" autocomplete="off" placeholder="' + (q.apiKeySaved ? '•••••••• saved, leave empty to keep' : 'From Quo › Settings › API') + '"') +
        '<label for="quoUrl">Webhook URL (paste into Quo)</label><div class="row" style="gap:6px"><input id="quoUrl" readonly value="' + e(q.webhookUrl || 'Save once to create it') + '" onfocus="this.select()" style="flex:1"><button class="btn o s" onclick="lvCopy(\'quoUrl\')"' + (q.webhookUrl ? '' : ' disabled') + '>Copy</button></div>' +
        fld('quoSecret', 'Webhook signing secret (recommended)', '', 'type="password" autocomplete="off" placeholder="' + (q.signingSecretSaved ? '•••••••• saved, leave empty to keep' : 'Shown by Quo after you create the webhook') + '"') +
        '<label class="lv-check"><input type="checkbox" id="quoMiss"' + (q.notifyMissed ? ' checked' : '') + '> Notify owners and admins about missed calls</label>' +
        '<div class="err" id="quoErr" role="alert"></div><p class="lv-small mu">' + (q.lastEventAt ? 'Last call event: ' + e(q.lastEventType) + ' at ' + e(q.lastEventAt) : 'No call events received yet.') + (q.lastTest ? ' · Last test: ' + e(q.lastTest.message) : '') + '</p>' +
        '<div class="row" style="justify-content:flex-end;gap:8px"><button class="btn o" onclick="lvQuoTest(this)"' + (q.apiKeySaved ? '' : ' disabled') + '>Test connection</button><button class="btn g1" onclick="lvQuoSave(this)">Save</button></div></section>' +
        '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">How to connect</h2><ol class="lv-small lv-dns"><li>In Quo, open <b>Settings › API</b> and create a key named LTI. Paste it here and Save.</li><li>Copy the <b>Webhook URL</b> above.</li><li>In Quo, open <b>Settings › Webhooks › Create webhook</b>, paste the URL and pick the call events: <i>call.ringing, call.completed, call.recording.completed, call.summary.completed</i>.</li><li>Copy the signing secret Quo shows into the field here and Save.</li><li>Use Quo’s <b>Send test request</b>, or make a call, and check Calls › Call history.</li></ol><p class="lv-small mu">To call a client, click their phone number: your Quo app opens and dials.</p></section></div></div>'; });
    return body;
  }
  W.lvPTab = function (t) { V.tab = t; draw(); };
  W.lvCopy = function (id) { var el = document.getElementById(id); if (!el) return; el.select(); try { navigator.clipboard.writeText(el.value); } catch (x) { document.execCommand('copy'); } toast('Copied'); };
  W.lvProfSave = function (b) { busy(b, 1); var body = { fullName: val2('pfName'), phone: val2('pfPhone'), email: val2('pfEmail'), currentPassword: (document.getElementById('pfCur') || {}).value || '' };
    api('PUT', '/profile', body).then(function (r) { put('prof', '/profile', r); if (W.__LTI_USER) { W.__LTI_USER.fullName = r.profile.fullName; W.__LTI_USER.email = r.profile.email; } toast('Saved'); draw(); }, function (x) { busy(b, 0); showErr('pfErr', x); }); };
  function avatarSet(url) { if (W.__LTI_USER) W.__LTI_USER.avatarUrl = url; drop('prof', 'staff'); draw(); }
  W.lvAvatarUp = function (files) { var f = files && files[0]; if (!f) return; if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { toast('Use a JPG, PNG or WebP photo'); return; } if (f.size > 5 * 1048576) { toast('The photo must be smaller than 5 MB'); return; }
    var fd = new FormData(); fd.append('file', f, f.name); api('POST', '/profile/avatar', fd, true).then(function (r) { avatarSet(r.avatarUrl); toast('Profile photo saved'); }, function (x) { var el = document.getElementById('avErr'); if (el) el.textContent = errText(x); else toast(errText(x)); }); };
  W.lvAvatarDel = function (b) { busy(b, 1); api('DELETE', '/profile/avatar').then(function () { avatarSet(null); toast('Profile photo removed'); }, function (x) { busy(b, 0); toast(errText(x)); }); };
  W.lvPwSave = function (b) { var n = (document.getElementById('pwNew') || {}).value || '', n2 = (document.getElementById('pwNew2') || {}).value || '';
    if (n !== n2) { document.getElementById('pwErr').textContent = 'The two new passwords are different'; return; } busy(b, 1);
    api('POST', '/profile/password', { currentPassword: (document.getElementById('pwCur') || {}).value || '', password: n }).then(function () { toast('Password changed'); ['pwCur', 'pwNew', 'pwNew2'].forEach(function (i) { var x = document.getElementById(i); if (x) x.value = ''; }); busy(b, 0); }, function (x) { busy(b, 0); showErr('pwErr', x); }); };
  W.lvTiSave = function (b) { busy(b, 1); api('PUT', '/integrations/travelinsured', { agencyNumber: val2('tiAgency'), agentId: val2('tiAgent'), endpoint: val2('tiEndpoint'), accessKey: val2('tiKey'), apiToken: val2('tiTok') })
    .then(function (r) { put('ti', '/integrations/travelinsured', r); toast('Saved'); draw(); }, function (x) { busy(b, 0); showErr('tiErr', x); }); };
  W.lvTiTest = function (b) { busy(b, 1); api('POST', '/integrations/travelinsured/test', {}).then(function (r) { toast(r.message); drop('ti'); draw(); }, function (x) { busy(b, 0); showErr('tiErr', x); }); };
  W.lvQuoSave = function (b) { busy(b, 1); api('PUT', '/integrations/quo', { apiKey: val2('quoKey'), signingSecret: val2('quoSecret'), notifyMissed: !!(document.getElementById('quoMiss') || {}).checked })
    .then(function (r) { put('quo', '/integrations/quo', r); toast('Saved'); draw(); }, function (x) { busy(b, 0); showErr('quoErr', x); }); };
  W.lvQuoTest = function (b) { busy(b, 1); api('POST', '/integrations/quo/test', {}).then(function (r) { toast(r.message); drop('quo'); draw(); }, function (x) { busy(b, 0); showErr('quoErr', x); }); };
  Pg.profile = profilePage;

  /* ============================================================ 1.11.5: Profile › Settings laid out like Tern's
     Personal: Account Settings · Notifications · Security · Subscriptions
     Business: Business Settings · Branding · Agency Affiliations · Waivers & Agreements · Trip Settings · Integrations · Email & Scheduling · Tags · Referrals
     Every integration and setting has its place here; the Back office links still work. */
  var PS = { sec: 'account', sub: null };
  var PS_NAV = [['Personal', [['account', 'Account Settings', 'user'], ['notifications', 'Notifications', 'bell'], ['security', 'Security', 'check'], ['subscriptions', 'Subscriptions', 'card']]],
    ['Business', [['business', 'Business Settings', 'bld'], ['branding', 'Branding', 'image'], ['affiliations', 'Agency Affiliations', 'users'], ['waivers', 'Waivers & Agreements', 'scroll'], ['tripsettings', 'Trip Settings', 'map'], ['staff', 'Staff', 'users', 'staff.view'], ['roles', 'Roles & Permissions', 'check', 'staff.view'], ['integrations', 'Integrations', 'plug'], ['email', 'Email & Scheduling', 'mail'], ['calendar', 'Calendar Sync', 'cal'], ['tags', 'Tags', 'tag'], ['referrals', 'Referrals', 'star']]]];
  function psTitle(k) { var t = ''; PS_NAV.forEach(function (g) { g[1].forEach(function (x) { if (x[0] === k) t = x[1]; }); }); return t; }
  function psEmbed(html) { return '<div class="lv-pset-embed">' + html + '</div>'; }
  function psSettingsTab(name) { if (typeof Pg.settings !== 'function') return ''; S.tab = S.tab || {}; S.tab.set9 = name; try { return '<div class="lv-pset-st"><h2 class="lv-h2">' + e(name === 'Agency & branding' ? 'Agency logo & colours' : name === 'Regional' ? 'Regional settings' : name) + '</h2>' + psEmbed(Pg.settings()) + '</div>'; } catch (x) { return ''; } }
  function psPage(fn) { try { return psEmbed(fn()); } catch (x) { return '<p class="err">' + e(x.message || x) + '</p>'; } }
  function psCard(o) { return '<div class="lv-int"><div class="lv-int-logo" aria-hidden="true">' + o.logo + '</div><div class="lv-int-txt"><b>' + e(o.name) + (o.badge ? ' <span class="lv-int-badge">' + e(o.badge) + '</span>' : '') + '</b><p>' + o.text + '</p></div><div class="lv-int-act">' + (o.state ? '<span class="lv-int-state ' + (o.stateK || '') + '">' + e(o.state) + '</span>' : '') + (o.btn || '') + '</div></div>'; }
  function psIntegrations() {
    if (PS.sub === 'ti') return '<p><a class="lk" onclick="lvPsSub(null)">‹ Integrations</a></p>' + profBody('Travel Insured');
    if (PS.sub === 'quo') return '<p><a class="lk" onclick="lvPsSub(null)">‹ Integrations</a></p>' + profBody('Quo phone');
    if (PS.sub === 'pcom') return '<p><a class="lk" onclick="lvPsSub(null)">‹ Integrations</a></p>' + pcomForm();
    var adm = isAdmin(), ti = adm ? load('ti', '/integrations/travelinsured', 60000) : { data: null }, quo = adm ? load('quo', '/integrations/quo', 60000) : { data: null }, pcom = adm ? load('pcom', '/integrations/phonecom', 60000) : { data: null }, ml = load('psmail', '/settings/mail', 60000), cal = load('pscal', '/settings/calendar', 60000), imap = load('psimap', '/settings/imap', 60000);
    var st = function (s, on, off, wait) { return !s.data ? [s.error ? 'Admin only' : (wait || 'Checking…'), ''] : on(s.data) ? ['Connected', 'ok'] : [off || 'Not connected', '']; };
    var tiS = st(ti, function (d) { return d.configured; }, 'Waiting for keys'), quoS = st(quo, function (d) { return d.configured; }, 'Not connected'), pcS = st(pcom, function (d) { return d.configured; }, 'Not connected');
    var mlS = st(ml, function (d) { return d.configured; }), calS = st(cal, function (d) { return d.connected; }), imS = st(imap, function (d) { return d.enabled; }, 'Off');
    var btn = function (label, js, solid) { return '<button class="btn ' + (solid ? '' : 'o ') + 's" onclick="' + js + '">' + label + '</button>'; };
    var grp = function (h, cards) { return '<h2 class="lv-int-h">' + h + '</h2>' + cards.join(''); };
    var logo = function (t, bg) { return '<span style="background:' + bg + '">' + t + '</span>'; };
    return '<p class="mu lv-small" style="margin-top:-6px">Connect your tools to LTI. Keys are stored encrypted on your server and are never shown again.</p>' +
      grp('Travel Insurance', [psCard({ name: 'Travel Insured International', logo: logo('TI', '#1E7F4F'), text: 'Quote Travel Insured plans from a trip, with the travelers’ names, birth dates and home state.', state: adm ? tiS[0] : 'Owner or admin only', stateK: tiS[1], btn: adm ? btn(tiS[1] === 'ok' ? 'Manage' : 'Connect', 'lvPsSub(\'ti\')', tiS[1] !== 'ok') : '' })]) +
      grp('Phone', [psCard({ name: 'Phone.com', logo: logo('P', '#0B5CAD'), text: 'Your agency softphone. The phone button opens Phone.com beside LTI, and calls from your Phone.com log show in Calls, matched to the contact. Missed calls ring the bell.', badge: 'Softphone', state: adm ? pcS[0] : 'Owner or admin only', stateK: pcS[1], btn: (adm ? btn(pcS[1] === 'ok' ? 'Manage' : 'Connect', 'lvPsSub(\'pcom\')', pcS[1] !== 'ok') + ' ' : '') + btn('Open Phone.com', 'lvQuo()') }),
        psCard({ name: 'Call settings', logo: logo('C', '#0B1F3A'), text: 'Calling capability, call dispositions and recording.', btn: btn('Open', "go('callset')") })]) +
      grp('Email & Calendar', [psCard({ name: 'Outgoing email (SMTP / Brevo)', logo: logo('@', '#0B1F3A'), text: 'Sends automation emails, invoices and client messages from your agency address.', state: mlS[0], stateK: mlS[1], btn: btn('Manage', "lvPsGo('email')") }),
        psCard({ name: 'Inbound email (IMAP)', logo: logo('IN', '#1E3A5F'), text: 'Reads replies into Emails so they are linked to the contact and trip.', state: imS[0], stateK: imS[1], btn: btn('Manage', "lvPsGo('email')") }),
        psCard({ name: 'Calendar sync (Google / Outlook)', logo: logo('31', '#8A6418'), text: 'Puts trips, departures and tasks on your Google or Outlook calendar.', state: calS[0], stateK: calS[1], btn: btn('Manage', "lvPsGo('calendar')") })]) +
      grp('Not used by LTI', [psCard({ name: 'Stripe, ALG Vacations, Project Expedition, Arch RoamRight, Faye, Chubb, Trawick, Travelex, Travel Guard', logo: logo('…', '#5B6577'), text: 'Tern lists these. They are paid services that LTI does not connect to; tell us if you want one added.', state: 'Not available' })]); }

  /* ---- 1.11.38: click-to-call. Each staff member gets their Phone.com extension; clicking a number rings that extension, then calls the client. ---- */
  function pcStaffExt(q) { if (!q.configured) return ''; var st = load('lvstaff', '/contacts/staff-options'), ex = load('pcext', '/integrations/phonecom/extensions'), map = q.staffExt || {}, auto = ((ex.data || {}).auto || {});
    var staff = ((st.data || {}).items || []), exts = ((ex.data || {}).items || []);
    var opts = function (cur) { return '<option value="">— Not set —</option>' + exts.map(function (x) { return '<option value="' + e(x.id) + '"' + (String(cur || '') === String(x.id) ? ' selected' : '') + '>Ext ' + e(x.number) + (x.name ? ' · ' + e(x.name) : '') + '</option>'; }).join('') + (cur && !exts.some(function (x) { return String(x.id) === String(cur); }) ? '<option value="' + e(cur) + '" selected>ID ' + e(cur) + '</option>' : ''); };
    return '<h3 class="lv-h2" style="margin-top:14px">Staff extensions (click-to-call)</h3><p class="lv-small mu">When someone clicks a client’s number in LTI, Phone.com rings <b>their</b> extension first, then calls the client. LTI finds each person’s extension automatically from Phone.com (by their email or name). Change one only if it’s wrong, then Save.</p>' +
      (ex.error ? '<p class="lv-small lv-down">Could not load the extensions from Phone.com: ' + e(ex.error) + '</p>' : '') +
      (staff.length ? '<div class="lv-pcext" style="display:grid;grid-template-columns:1fr 1.4fr;gap:6px 12px;align-items:center;margin-bottom:8px">' + staff.map(function (u) { return '<label for="pcx' + u.id + '" class="lv-small">' + e(u.fullName || u.name || ('Staff ' + u.id)) + (!map[u.id] && auto[u.id] ? ' <span class="mu">(auto-detected)</span>' : (!map[u.id] ? ' <span class="lv-down">(no match)</span>' : '')) + '</label><select id="pcx' + u.id + '" data-uid="' + u.id + '" class="lv-pcx">' + opts(map[u.id] || auto[u.id]) + '</select>' + (!map[u.id] && auto[u.id] ? '' : ''); }).join('') + '</div>' : '<p class="lv-small mu">Loading staff…</p>'); }
  /* ---- 1.11.9: Phone.com connection (call log sync every 5 minutes; the token is typed by the owner and stored encrypted) ---- */
  function pcomForm() { return view(load('pcom', '/integrations/phonecom'), function (q) {
    return '<div class="lv-mailrow"><section class="cd lv-card lv-mail"><div class="row sp"><h2 class="lv-h2">Phone.com</h2>' + (q.configured ? '<span class="pl Confirmed">Connected</span>' : '<span class="pl Draft">Not connected</span>') + '</div>' +
      '<p class="lv-small mu">LTI reads your Phone.com call log every 5 minutes. Each call shows in Calls › Call history and on the contact, matched by phone number. Missed calls ring the bell.</p>' +
      fld('pcVoip', 'Phone.com account ID (VoIP ID)', q.voipId, 'inputmode="numeric" autocomplete="off" placeholder="For example 2788290"', 'In Phone.com, it is shown as <b>VoIP ID</b> on the account page.') +
      fld('pcTok', 'API access token', '', 'type="password" autocomplete="off" placeholder="' + (q.tokenSaved ? '•••••••• saved, leave empty to keep' : 'From your Phone.com account admin') + '"') +
      fld('pcExt', 'Only this extension (optional)', q.extension, 'inputmode="numeric" autocomplete="off" placeholder="Leave empty for every extension"') +
      '<label class="lv-check"><input type="checkbox" id="pcSync"' + (q.autoSync ? ' checked' : '') + '> Check for new calls every 5 minutes</label>' +
      '<label class="lv-check"><input type="checkbox" id="pcMiss"' + (q.notifyMissed ? ' checked' : '') + '> Notify owners and admins about missed calls</label>' +
      pcStaffExt(q) +
      '<div class="err" id="pcErr" role="alert"></div><p class="lv-small ' + (q.lastError || (q.lastTest && !q.lastTest.ok) ? 'lv-down' : 'mu') + '">' +
      (q.lastSyncAt ? 'Last check ' + e(q.lastSyncAt) + ' UTC: ' + (q.lastError ? e(q.lastError) : e(q.lastSyncCount || 0) + ' new call(s)') : 'Not checked yet.') + (q.lastTest ? ' · Last test: ' + e(q.lastTest.message) : '') + '</p>' +
      '<div class="row" style="justify-content:flex-end;gap:8px"><button class="btn o" onclick="lvPcTest(this)"' + (q.configured ? '' : ' disabled') + '>Test connection</button><button class="btn o" onclick="lvPcSync(this)"' + (q.configured ? '' : ' disabled') + '>Check for calls now</button><button class="btn g1" onclick="lvPcSave(this)">Save</button></div></section>' +
      '<div class="lv-mailside"><section class="cd lv-card"><h2 class="lv-h2">How to connect</h2><ol class="lv-small lv-dns"><li>Ask your Phone.com <b>account admin</b> to create an <b>API access token</b> with access to call logs (Phone.com support at api@phone.com can also issue one). A regular user login cannot create it.</li><li>Type the account ID and the token here yourself and Save. The token is stored encrypted and never shown again.</li><li>Click <b>Test connection</b>, then <b>Check for calls now</b>.</li><li>New calls then appear in Calls › Call history within 5 minutes.</li></ol><p class="lv-small mu">The phone button at the top opens Phone.com in a small window beside LTI. Clicking a client’s number dials it with your Phone.com app.</p><p><button class="btn o s" onclick="lvQuo()">Open Phone.com</button></p></section></div></div>'; }); }
  W.lvPcSave = function (b) { busy(b, 1); var sx = null; document.querySelectorAll('select.lv-pcx').forEach(function (el) { sx = sx || {}; sx[el.getAttribute('data-uid')] = el.value; }); var body = { voipId: val2('pcVoip'), token: val2('pcTok'), extension: val2('pcExt'), autoSync: !!(document.getElementById('pcSync') || {}).checked, notifyMissed: !!(document.getElementById('pcMiss') || {}).checked }; if (sx) body.staffExt = sx; api('PUT', '/integrations/phonecom', body)
    .then(function (r) { put('pcom', '/integrations/phonecom', r); toast('Saved'); draw(); }, function (x) { busy(b, 0); showErr('pcErr', x); }); };
  W.lvPcTest = function (b) { busy(b, 1); api('POST', '/integrations/phonecom/test', {}).then(function (r) { toast(r.message); drop('pcom'); draw(); }, function (x) { busy(b, 0); showErr('pcErr', x); }); };
  W.lvPcSync = function (b) { busy(b, 1); api('POST', '/integrations/phonecom/sync', {}).then(function (r) { toast(r.message); drop('pcom'); draw(); }, function (x) { busy(b, 0); showErr('pcErr', x); drop('pcom'); }); };
  /* 1.11.14: a task ticked, unticked or archived leaves (or comes back to) every open view at once: Dashboard, trip overview, Tasks, Calendar */
  W.__lvTasksChanged = function () { Object.keys(store).forEach(function (k) { if (/^(tsum|dash|advs|tasks|cal|inbox)/.test(k)) delete store[k]; }); };
  function advShareCard() { if (!can('finance.view')) return ''; var st = load('advshare', '/settings/advisor-share', 60000), own = me().role === 'owner';
    return '<section class="cd lv-card lv-mail" style="margin-top:16px"><h2 class="lv-h2">Advisor payout</h2>' + view(st, function (d) {
      return '<p class="lv-small mu" style="margin:0 0 10px">The share of the agency commission paid to the advisor on the booking, once the commission is received. Used for Payouts, Ready to pay and the owner dashboard. A commission rule for a supplier can set a different share.</p>' +
        '<div class="row" style="gap:10px;align-items:flex-end"><div><label for="advPct">Advisor share (%)</label><input id="advPct" type="number" min="0" max="100" step="0.5" value="' + e(d.pct) + '" style="width:120px"' + (own ? '' : ' disabled') + '></div>' + (own ? '<button class="btn" onclick="lvAdvShare(this)">Save</button>' : '<span class="mu lv-small">Only an owner can change this.</span>') + '</div><div class="err" id="advErr" role="alert"></div>'; }) + '</section>'; }
  W.lvAdvShare = function (b) { busy(b, 1); api('PUT', '/settings/advisor-share', { pct: Number(val2('advPct')) }).then(function (r) { drop('advshare', 'advs'); toast('Advisor payout set to ' + r.pct + '%' + (r.updated ? ' · ' + r.updated + ' open commission(s) updated' : '')); draw(); }, function (x) { busy(b, 0); showErr('advErr', x); }); };
  function psSection() {
    var k = PS.sec;
    if (k === 'account') return psPage(function () { return profBody('Account'); }) + psSettingsTab('Regional');
    if (k === 'notifications') return psPage(Pg.notifications);
    if (k === 'security') return psPage(function () { return profBody('Password'); }) + '<section class="cd lv-card lv-mail" style="margin-top:16px"><h2 class="lv-h2">Sessions</h2><p class="lv-small mu">Signing out ends this session. LTI signs you out after a period without activity.</p><button class="btn o" onclick="ltiLogout()">Sign out</button></section>';
    if (k === 'subscriptions') return '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Your plan</h2><p><b>LTI Advisor</b> runs on your own hosting. There is no subscription and no per-seat fee.</p><h2 class="lv-h2">Add-ons</h2><p class="mu">None. LTI uses only free tools.</p><h2 class="lv-h2">AI usage</h2><p class="mu">LTI does not use paid AI services.</p></section>';
    if (k === 'business') return psPage(Pg.agency) + advShareCard();
    if (k === 'branding') return psPage(lvAppearance) + psSettingsTab('Agency & branding');
    if (k === 'affiliations') { var ag = ((load('sett', '/settings').data || {}).agency) || {}, u = me();
      return '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Agency affiliations</h2><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Agency</th><th>Your role</th><th>Since</th><th></th></tr></thead><tbody><tr><td><b>' + e(ag.name || 'Luxury Travel Institute') + '</b></td><td>' + e(u.roleName || u.role || '') + '</td><td>—</td><td style="text-align:right">' + (can('staff.view') ? '<button class="btn o s" onclick="go(\'staff\')">Staff</button> <button class="btn o s" onclick="go(\'roles\')">Roles & permissions</button>' : '') + '</td></tr></tbody></table></div></section>'; }
    if (k === 'waivers') return psSettingsTab('Terms') + psSettingsTab('Client portal');
    if (k === 'tripsettings') return '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Statuses</h2><p class="lv-small mu">Trips move through these statuses, as in Tern. Automations can start when a trip changes status.</p><div class="lv-status-row">' + ['Inquiry', 'Planning', 'Proposal', 'Approved', 'Booked', 'Traveling', 'Traveled', 'Archived'].map(function (x) { return '<span class="pl ' + x + '">' + x + '</span>'; }).join('') + '</div></section>' + psSettingsTab('Booking controls');
    if (k === 'integrations') return psIntegrations();
    if (k === 'email') return psPage(mailSetup) + psSettingsTab('Email') + '<p style="margin-top:16px"><button class="btn o" onclick="lvPsGo(\'calendar\')">Calendar sync</button></p>';
    if (k === 'staff') return psPage(staffPage);
    if (k === 'roles') return HUB.roles ? psPage(HUB.roles) : '<p class="mu">Loading…</p>';
    if (k === 'calendar') return psPage(calSetup);
    if (k === 'tags') return psSettingsTab('Tags');
    if (k === 'referrals') return psPage(referralsPage);
    return ''; }
  function settingsHub() {
    var nav = '<aside class="lv-pset-nav" aria-label="Settings sections">' + PS_NAV.map(function (g) { return '<div class="lv-pset-grp">' + g[0] + '</div>' + g[1].filter(function (x) { return !x[3] || can(x[3]); }).map(function (x) { return '<button class="' + (PS.sec === x[0] ? 'on' : '') + '"' + (PS.sec === x[0] ? ' aria-current="page"' : '') + ' onclick="lvPsGo(\'' + x[0] + '\')">' + ic(x[2], 15) + ' ' + x[1] + '</button>'; }).join(''); }).join('') + '</aside>';
    return '<div class="lv-pset">' + nav + '<div class="lv-pset-main"><h1 class="lv-pset-h1">' + e(psTitle(PS.sec)) + '</h1>' + psSection() + '</div></div>'; }
  W.lvPsGo = function (k) { PS.sec = k; PS.sub = null; if (S.pg !== 'profile') go('profile'); else draw(); try { document.getElementById('m').scrollTop = 0; } catch (x) { } };
  W.lvPsSub = function (k) { PS.sub = k; draw(); };
  Pg.profile = settingsHub;
  Pg.integ = function () { PS.sec = 'integrations'; return settingsHub(); };
  /* 1.11.7: Staff, Roles & permissions, Integrations, Email setup and Calendar sync live in Profile › Settings only (not in the Back office
     sidebar). Old links (#staff, #roles, #mailsetup, #calsync, #integ) open the same section of Settings. Commission is in the top bar. */
  var HUB = { roles: null }, HUB_KEYS = { staff: 'staff', roles: 'roles', team: 'roles', integ: 'integrations', mailsetup: 'email', calsync: 'calendar' };
  function hubPage(sec) { return function () { PS.sec = sec; PS.sub = null; return settingsHub(); }; }
  function hubBind() { Object.keys(HUB_KEYS).forEach(function (k) { var f = Pg[k]; if (f && f.__hub) return; if (k === 'roles' && f && !HUB.roles) HUB.roles = f; var h = hubPage(HUB_KEYS[k]); h.__hub = 1; Pg[k] = h; }); }
  function pruneBo() { var bo = N.find(function (n) { return n[0] === 'bo'; }); if (!bo) return; var n0 = 0; bo[3].forEach(function (g) { var l = g[1].length; g[1] = g[1].filter(function (i) { return ['staff', 'roles', 'team', 'integ', 'mailsetup', 'calsync', 'commission'] /* 1.11.20: Back office › Commission stays in the menu, as in Tern */.indexOf(i[0]) < 0; }); n0 += l - g[1].length; }); bo[3] = bo[3].filter(function (g) { return g[1].length; }); return n0; }
  W.__lvHubBind = function () { hubBind(); return pruneBo(); };

  /* ---- Staff: owners create accounts, edit name/email/role, set or reset passwords ---- */
  var ROLE_OPTS = [['advisor', 'Advisor'], ['sales', 'Sales'], ['operations', 'Operations'], ['finance', 'Finance'], ['supervisor', 'Supervisor'], ['admin', 'Administrator'], ['owner', 'Owner']];
  function staffPage() {
    if (!can('staff.view')) return hd('Staff') + emp('lock', 'Restricted for your role', 'Only administrators can see staff accounts.');
    var s = load('staff', '/staff'), mng = can('staff.manage');
    return hd('Staff', mng ? '<button class="btn" onclick="sfNew()">+ Add staff member</button>' : '', 'Everyone who signs in to LTI. Each person has their own email and password.') + view(s, function (d) {
      var rows = (d.items || []).map(function (u) { var ini = String(u.fullName || '?').split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join('').toUpperCase(); return '<tr><td><span class="lv-staffname"><span class="lv-avatar">' + (u.avatarUrl ? '<img src="' + e(u.avatarUrl) + '&w=80" alt="">' : e(ini)) + '</span><b>' + e(u.fullName) + '</b></span></td><td>' + e(u.email) + '</td><td>' + e(u.phone || '—') + '</td><td>' + e(u.roleName || u.role) + '</td><td>' + (u.isActive ? '<span class="pl Confirmed">Active</span>' : '<span class="pl Draft">Off</span>') + '</td><td class="mu">' + e(u.lastLoginAt ? String(u.lastLoginAt).slice(0, 16) : 'Never') + '</td><td style="white-space:nowrap">' +
        (mng ? '<button class="btn o s" onclick="lvSfEdit(' + u.id + ')">Edit</button> <button class="btn o s" onclick="lvSfPw(' + u.id + ')">Set password</button> <button class="btn o s" onclick="sfReset(' + u.id + ')">Reset link</button> <button class="btn o s" onclick="lvSfActive(' + u.id + ',' + (u.isActive ? 0 : 1) + ')">' + (u.isActive ? 'Turn off' : 'Turn on') + '</button>' : '') + '</td></tr>'; }).join('');
      return '<div class="cd"><div class="tw"><table class="t2"><thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Role</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead><tbody>' + rows + '</tbody></table></div></div>'; });
  }
  function staffById(id) { var d = store.staff && store.staff.data; return d ? (d.items || []).find(function (u) { return u.id === id; }) : null; }
  W.lvSfEdit = function (id) { var u = staffById(id); if (!u) return; var owner = me().role === 'owner';
    dlg('Edit ' + u.fullName, fld('se1', 'Full name', u.fullName, 'maxlength="120"') + fld('se2', 'Email (used to sign in)', u.email, 'type="email"', 'Must be different from every other account.') + fld('se3', 'Phone', u.phone || '') +
      '<label for="se4">Role</label><select id="se4">' + ROLE_OPTS.filter(function (r) { return owner || ['admin', 'owner'].indexOf(r[0]) < 0 || r[0] === u.role; }).map(function (r) { return '<option value="' + r[0] + '"' + (r[0] === u.role ? ' selected' : '') + '>' + r[1] + '</option>'; }).join('') + '</select><div class="err" id="er" role="alert"></div>', 'Save', function () {
      api('PUT', '/staff/' + id, { fullName: val2('se1'), email: val2('se2'), phone: val2('se3'), role: val2('se4') }).then(function () { cl(); drop('staff'); toast('Saved'); draw(); }, function (x) { showErr('er', x); }); }); };
  W.lvSfPw = function (id) { var u = staffById(id); if (!u) return;
    dlg('Set a new password for ' + u.fullName, '<p class="mu lv-small">Tell them the new password in person or by phone, and ask them to change it in Profile settings after they sign in.</p>' + fld('sp1', 'New password', '', 'type="password" autocomplete="new-password" minlength="12"', 'At least 12 characters.') + fld('sp2', 'Repeat new password', '', 'type="password" autocomplete="new-password"') + '<div class="err" id="er" role="alert"></div>', 'Set password', function () {
      var a = (document.getElementById('sp1') || {}).value || '', b = (document.getElementById('sp2') || {}).value || ''; if (a !== b) { document.getElementById('er').textContent = 'The two passwords are different'; return; }
      api('POST', '/staff/' + id + '/password', { password: a }).then(function () { cl(); toast('Password changed for ' + u.fullName); }, function (x) { showErr('er', x); }); }); };
  W.lvSfActive = function (id, on) { api('PATCH', '/staff/' + id, { isActive: !!on }).then(function () { drop('staff'); toast(on ? 'Account turned on' : 'Account turned off'); draw(); }, function (x) { toast(errText(x)); }); };

  /* ---- Referrals: "Referred by" on a contact, the reward owed to the referrer, and a list of everyone they referred ---- */
  function refMoney(v) { return v == null ? '—' : '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
  function refStatus(s) { return { paid: '<span class="pl Confirmed">Paid</span>', void: '<span class="pl Draft">Void</span>' }[s] || '<span class="pl Planning">Pending</span>'; }
  function contactIdOnPage() { var m = /^#lcontact-(\d+)$/.exec(location.hash); return m ? Number(m[1]) : null; }
  function referralCard() {
    var cid = contactIdOnPage(); if (S.pg !== 'lcontact' || !cid) return;
    var m = document.getElementById('m'); if (!m) return; var box = document.getElementById('lvRef');
    var st = load('ref' + cid, '/contacts/' + cid + '/referral', 60000);
    var html = view(st, function (r) {
      var rb = r.referredBy, by = rb ? (rb.kind === 'staff' ? '<b>' + e(rb.name) + '</b> <span class="mu">(staff)</span>' : '<a class="lk" onclick="lcOpen(' + rb.id + ')">' + e(rb.name) + '</a>') + (r.reward != null ? ' · reward ' + refMoney(r.reward) + ' ' + refStatus(r.status) : '') +
        '<dl class="lv-refby"><dt>Name</dt><dd>' + (rb.kind === 'contact' || rb.contactId ? '<a class="lk" onclick="lcOpen(' + (rb.kind === 'contact' ? rb.id : rb.contactId) + ')">' + e(rb.name) + '</a>' : e(rb.name)) + '</dd><dt>Phone</dt><dd>' + (rb.phone ? '<a class="lk" href="tel:' + e(String(rb.phone).replace(/[^\d+]/g, '')) + '">' + e(W.lvPh ? W.lvPh(rb.phone) : rb.phone) + '</a>' : '—') + '</dd><dt>Email</dt><dd>' + (rb.email ? '<a class="lk" href="mailto:' + e(rb.email) + '">' + e(rb.email) + '</a>' : '—') + '</dd><dt>Home address</dt><dd>' + e(rb.address || '—') + '</dd><dt>Birthday</dt><dd>' + (rb.birthday ? e(fdate(rb.birthday)) : '—') + '</dd><dt>Lead status</dt><dd>' + e(rb.leadStatus ? String(rb.leadStatus).replace(/^./, function (t) { return t.toUpperCase(); }) : '—') + '</dd></dl>' : '<span class="mu">Nobody</span>';
      var list = r.referrals.length ? '<table class="t2" data-nopaging><thead><tr><th>Referred</th><th>Since</th><th>Reward</th><th>Status</th></tr></thead><tbody>' + r.referrals.map(function (x) { return '<tr><td><a class="lk" onclick="lcOpen(' + x.id + ')">' + e(x.name) + '</a></td><td>' + e(x.since) + '</td><td>' + refMoney(x.reward) + '</td><td>' + refStatus(x.status) + '</td></tr>'; }).join('') + '</tbody></table><p class="lv-small mu">' + r.totals.count + ' referred · ' + refMoney(r.totals.owed) + ' owed · ' + refMoney(r.totals.paid) + ' paid</p>' : '<p class="lv-small mu">Has not referred anyone yet.</p>';
      return '<div class="row sp"><h3 class="lv-h2" style="margin:0">Referral</h3>' + (can('contacts.edit') ? '<button class="btn o s" onclick="lvRefEdit(' + cid + ')">Edit</button>' : '') + '</div><p style="margin:8px 0"><b>Referred by:</b> ' + by + '</p>' + list; });
    if (!box) { box = document.createElement('section'); box.id = 'lvRef'; box.className = 'cd lv-card lv-refcard'; var first = m.querySelector('.cd'); if (first && first.parentNode) first.parentNode.insertBefore(box, first); else m.appendChild(box); }
    if (box.__h !== html) { box.innerHTML = html; box.__h = html; }
  }
  W.lvRefEdit = function (cid) { var r = (store['ref' + cid] || {}).data || {};
    var rb = r.referredBy, staffOpts = ((store.lvstaff && store.lvstaff.data && store.lvstaff.data.items) || []).map(function (u) { return '<option value="u' + u.id + '"' + (rb && rb.kind === 'staff' && rb.id === u.id ? ' selected' : '') + '>' + e(u.fullName) + ' (staff)</option>'; }).join('');
    if (!store.lvstaff || !store.lvstaff.data) { load('lvstaff', '/contacts/staff-options'); setTimeout(function () { if (document.getElementById('rf1')) { cl(); W.lvRefEdit(cid); } }, 700); }
    dlg('Referral', '<label for="rf1">Referred by (a client or a staff member)</label><input id="rf1q" type="search" placeholder="Search contacts by name" oninput="lvRefSearch(this.value)" value="' + e(rb && rb.kind !== 'staff' ? rb.name : '') + '"><select id="rf1" size="6" style="margin-top:6px"><option value="">— Nobody —</option>' + (rb && rb.kind !== 'staff' ? '<option value="' + rb.id + '" selected>' + e(rb.name) + '</option>' : '') + (staffOpts ? '<optgroup label="Staff">' + staffOpts + '</optgroup>' : '') + '</select>' +
      '<div class="lv-2col">' + fld('rf2', 'Reward to the referrer ($)', r.reward == null ? '200' : r.reward, 'type="number" min="0" step="1"', 'e.g. $200 money back') + '<div><label for="rf3">Status</label><select id="rf3">' + [['pending', 'Pending'], ['paid', 'Paid'], ['void', 'Void']].map(function (o) { return '<option value="' + o[0] + '"' + ((r.status || 'pending') === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></div></div><div class="err" id="er" role="alert"></div>', 'Save', function () {
      var pick = val2('rf1') || ''; api('PUT', '/contacts/' + cid + '/referral', pick.charAt(0) === 'u' ? { referredByUserId: Number(pick.slice(1)), referredByContactId: null, reward: val2('rf2'), status: val2('rf3') } : { referredByContactId: pick || null, referredByUserId: null, reward: val2('rf2'), status: val2('rf3') }).then(function (x) { put('ref' + cid, '/contacts/' + cid + '/referral', x); drop('refs'); cl(); toast('Referral saved'); draw(); }, function (x) { showErr('er', x); }); }); };
  var refT; W.lvRefSearch = function (q) { clearTimeout(refT); refT = setTimeout(function () { if (q.trim().length < 2) return; api('GET', '/contacts?perPage=20&q=' + encodeURIComponent(q.trim())).then(function (d) { var sel = document.getElementById('rf1'); if (!sel) return; var cur = sel.value; var cid = contactIdOnPage();
    var og = sel.querySelector('optgroup'); var keep = og ? og.outerHTML : '';
    sel.innerHTML = '<option value="">— Nobody —</option>' + (d.items || []).filter(function (c) { return c.id !== cid; }).map(function (c) { return '<option value="' + c.id + '"' + (String(c.id) === cur ? ' selected' : '') + '>' + e(((c.firstName || '') + ' ' + (c.lastName || '')).trim() + (c.email ? ' · ' + c.email : '')) + '</option>'; }).join('') + keep; }); }, 250); };
  function referralsPage() {
    return hd('Referrals', '', 'Who referred whom, and the rewards owed') + view(load('refs', '/referrals', 60000), function (d) {
      var owed = 0; (d.items || []).forEach(function (x) { if (x.status === 'pending' && x.reward) owed += x.reward; });
      return (d.items || []).length ? '<p class="mu" style="margin:0 0 10px">' + d.items.length + ' referral(s) · ' + refMoney(owed) + ' still owed</p><div class="cd"><div class="tw"><table class="t2"><thead><tr><th>Referred by</th><th>New contact</th><th>Since</th><th>Reward</th><th>Status</th></tr></thead><tbody>' + d.items.map(function (x) { return '<tr><td>' + (x.referredBy && x.referredBy.kind === 'staff' ? e(x.referredBy.name) + ' <span class="mu">(staff)</span>' : '<a class="lk" onclick="lcOpen(' + x.referredBy.id + ')">' + e(x.referredBy.name) + '</a>') + '<div class="lv-small mu">' + e([x.referredBy.phone, x.referredBy.email, x.referredBy.address].filter(Boolean).join(' · ')) + '</div></td><td><a class="lk" onclick="lcOpen(' + x.id + ')">' + e(x.name) + '</a></td><td>' + e(x.since) + '</td><td>' + refMoney(x.reward) + '</td><td>' + refStatus(x.status) + '</td></tr>'; }).join('') + '</tbody></table></div></div>'
        : emp('users', 'No referrals yet', 'Open a contact and use Referral › Edit to record who referred them.'); });
  }
  Pg.referrals = referralsPage;
  try { var co = N.find(function (n) { return n[0] === 'co'; }) || N.find(function (n) { return n[1] === 'Contacts'; }); if (co && co[3] && co[3][0] && !co[3][0][1].some(function (i) { return i[0] === 'referrals'; })) co[3][0][1].splice(1, 0, ['referrals', 'Referrals']); ICN.referrals = 'users'; } catch (x) { }

  /* ---- Email attachments (booking confirmations carry the guest statement, guest form and Viking T&C automatically) ---- */
  var baseCmEmail = W.cmEmail;
  if (typeof baseCmEmail === 'function') W.cmEmail = function (id) { var r = baseCmEmail.apply(this, arguments); Promise.resolve(r).then(function () { emailAttach(id); }); return r; };
  function emailAttach(id) { var ov = document.getElementById('ov'); if (!ov || !ov.innerHTML.trim()) return;
    var mo0 = ov.querySelector('.mo, [role=dialog]'); var live = function () { return !!(mo0 && mo0.isConnected && ov.querySelector('.mo, [role=dialog]') === mo0); }; /* 1.11.59: this email's window only (it may be closed, or another one open, by the time the answer comes) */
    /* 1.11.55: a body with photos or ### headings (Next Voyage ideas) is shown as the client sees it */
    var pre = ov.querySelector('pre'); if (pre && /(^|\n)\s*(###\s|!\[)/.test(pre.textContent || '')) api('GET', '/emails/' + id).then(function (r) { var h = r.email && r.email.bodyHtml; if (!h || !pre.parentNode || !live()) return; var box = document.createElement('div'); box.className = 'lv-mailprev'; box.style.cssText = 'margin-top:10px;border-radius:6px;overflow:hidden;max-height:60vh;overflow-y:auto'; box.innerHTML = h; pre.parentNode.replaceChild(box, pre); }, function () { });
    api('GET', '/emails/' + id + '/attachments').then(function (d) { if (!live()) return; var host = mo0.querySelector('.dlg, .modal, [role=dialog]') || mo0; var box = host.querySelector('#lvAtt'); if (!box) { box = document.createElement('div'); box.id = 'lvAtt'; box.className = 'lv-att'; var act = host.querySelector('.row:last-of-type'); if (act && act.parentNode) act.parentNode.insertBefore(box, act); else host.appendChild(box); }
      var list = (d.items || []).map(function (a) { return '<li>' + ic('doc', 13) + ' ' + e(a.name) + ' <button class="btn o s" onclick="lvAttDel(' + id + ',' + a.id + ')" aria-label="Remove">✕</button></li>'; }).join('');
      var opts = (d.available || []).filter(function (a) { return !(d.items || []).some(function (x) { return x.id === a.id; }); });
      box.innerHTML = '<h4>Attachments</h4>' + (list ? '<ul>' + list + '</ul>' : '<p class="lv-small mu">None.</p>') + (d.guestStatementMissing ? '<p class="lv-small" style="color:#8a5a00">No guest statement on this trip yet: add the Viking guest statement under Documents and it is attached here. The agency statement is never sent to the client.</p>' : '') +
        '' + (opts.length ? '<div class="row" style="gap:6px"><select id="attSel"><option value="">Attach a document…</option>' + opts.map(function (a) { return '<option value="' + a.id + '">' + e(a.name) + (a.category === 'agency_terms' ? ' (agency terms)' : '') + '</option>'; }).join('') + '</select><button class="btn o s" onclick="lvAttAdd(' + id + ')">Attach</button></div>' : '');
      // 1.11.49: Resend in the email dialog for sent, failed or cancelled emails (opens a copy to review; nothing is sent by itself)
      if ((d.direction || 'outbound') === 'outbound' && ['accepted', 'failed', 'cancelled', 'unknown', 'queued'].indexOf(d.status) >= 0 && can('email.send') && !host.querySelector('#lvResendBtn')) { var row = host.querySelector('.row:last-of-type') || box; var rb = document.createElement('button'); rb.id = 'lvResendBtn'; rb.className = 'btn o'; rb.type = 'button'; rb.textContent = d.status === 'queued' ? 'Send a copy' : 'Resend'; rb.title = d.status === 'queued' ? 'Opens a copy to send now; the scheduled email still goes on its date' : ''; rb.onclick = function () { W.lvMailResend(id); }; row.insertBefore(rb, row.firstChild); }
      /* 1.11.60: a scheduled email can be edited before it goes out */
      if ((d.direction || 'outbound') === 'outbound' && d.status === 'queued' && can('email.send') && !host.querySelector('#lvEditSched')) { var row2 = host.querySelector('.row:last-of-type') || box; var eb = document.createElement('button'); eb.id = 'lvEditSched'; eb.className = 'btn'; eb.type = 'button'; eb.textContent = 'Edit before it is sent'; eb.onclick = function () { W.lvEditScheduled(id); }; row2.insertBefore(eb, row2.firstChild); } }, function () { });
  }
  /* 1.11.60: edit a scheduled email (subject and message) before the automation sends it; it keeps its date */
  W.lvEditScheduled = function (id) { Promise.all([api('GET', '/emails/' + id), api('GET', '/email-templates/variables').then(function (r) { return r.variables || []; }, function () { return []; })]).then(function (res) { var m = res[0].email || {}, vars = res[1];
      if (m.status !== 'queued' && m.status !== 'draft') { toast('This email has already gone out or was stopped'); return; }
      var when = m.scheduledAt ? (utcLocal(m.scheduledAt) || m.scheduledAt) : '';
      cl(); dlgW('Edit before it is sent', '<p class="mu lv-small">' + (m.status === 'queued' ? 'Still scheduled' + (when ? ' for ' + e(when) : '') + ' to ' + e(m.to || '') + '. Your changes are sent as written; the automation will not rewrite this email.' : 'Draft') + '</p><div class="fm"><label for="em5">Subject</label><input id="em5" value="' + e(m.subject || '') + '"><label for="em6">Message</label><textarea id="em6" rows="14">' + e(m.body || '') + '</textarea><p class="mu lv-small">Variables: fields are filled in from the trip when it is sent.</p><div class="err" id="lvEsErr" role="alert"></div></div>', 'Save changes', function () {
        var sj = ((document.getElementById('em5') || {}).value || '').trim(), bd = (document.getElementById('em6') || {}).value || '', er = document.getElementById('lvEsErr');
        return api('PUT', '/emails/' + id, { subject: sj, body: bd, version: m.version }).then(function (r) { cl(); toast(m.status === 'queued' ? 'Saved. It still goes out' + (when ? ' on ' + when : ' on its date') + '.' : 'Draft saved'); try { var t = tripById(S.cur); if (t && t.db) { drop('tauto:' + t.db); drop('temails:' + t.db); } } catch (x) { } draw(); if (W.cmEmail) W.cmEmail(id); },
          function (x) { if (er) er.textContent = errText(x); else toast(errText(x)); }); }, 760);
      if (W.lvRteCompose) try { W.lvRteCompose(vars); } catch (x) { } }, function (x) { toast(errText(x)); }); };
  W.lvAttAdd = function (id) { var v = val2('attSel'); if (!v) return; api('POST', '/emails/' + id + '/attachments', { documentId: Number(v) }).then(function () { emailAttach(id); toast('Attached'); }, function (x) { toast(errText(x)); }); };
  W.lvAttDel = function (id, doc) { api('DELETE', '/emails/' + id + '/attachments/' + doc).then(function () { emailAttach(id); }, function (x) { toast(errText(x)); }); };

  /* ---- Agency details: the terms (e.g. Viking T&C) attached to every booking confirmation ---- */
  function termsCard() { if (S.pg !== 'agency') return; var side = document.querySelector('#m .lv-mailside') || document.querySelector('#m .lv-page'); if (!side || document.getElementById('lvTerms')) return;
    var box = document.createElement('section'); box.id = 'lvTerms'; box.className = 'cd lv-card'; box.innerHTML = '<h2 class="lv-h2">Booking confirmation attachments</h2><p class="lv-small mu">Loading…</p>'; side.appendChild(box);
    api('GET', '/documents?category=agency_terms&perPage=20').then(function (d) { var items = d.items || [];
      box.innerHTML = '<h2 class="lv-h2">Booking confirmation attachments</h2><p class="lv-small mu">Sent with every booking confirmation email, together with the trip’s guest statement and guest information form.</p>' + (items.length ? '<ul class="lv-att">' + items.map(function (x) { return '<li>' + ic('doc', 13) + ' ' + e(x.title || x.originalName || x.name || 'Document') + (can('settings.manage') ? ' <button class="btn o s" onclick="lvTermsDel(' + x.id + ')">Remove</button>' : '') + '</li>'; }).join('') + '</ul>' : '<p class="lv-small">No terms uploaded yet.</p>') +
        (can('documents.manage') ? '<label class="btn o s" style="margin-top:6px">Upload Viking T&amp;C (PDF)<input type="file" accept="application/pdf" hidden onchange="lvTermsUp(this.files[0])"></label>' : ''); }, function () { box.querySelector('p').textContent = 'Could not load documents.'; }); }
  W.lvTermsUp = function (f) { if (!f) return; var fd = new FormData(); fd.append('file', f, f.name); fd.append('category', 'agency_terms'); fd.append('visibility', 'client'); fd.append('title', f.name.replace(/\.pdf$/i, '')); api('POST', '/documents', fd, true).then(function () { toast('Uploaded'); var b = document.getElementById('lvTerms'); if (b) b.remove(); termsCard(); }, function (x) { toast(errText(x)); }); };
  W.lvTermsDel = function (id) { api('POST', '/documents/' + id + '/archive', {}).then(function () { var b = document.getElementById('lvTerms'); if (b) b.remove(); termsCard(); }, function (x) { toast(errText(x)); }); };

  var CC = { hungary: 'HU', budapest: 'HU', austria: 'AT', vienna: 'AT', germany: 'DE', netherlands: 'NL', amsterdam: 'NL', france: 'FR', paris: 'FR', switzerland: 'CH', basel: 'CH', italy: 'IT', venice: 'IT', rome: 'IT', greece: 'GR', athens: 'GR', croatia: 'HR', spain: 'ES', portugal: 'PT', lisbon: 'PT', porto: 'PT', norway: 'NO', iceland: 'IS', egypt: 'EG', slovakia: 'SK', serbia: 'RS', romania: 'RO', bulgaria: 'BG', belgium: 'BE', 'czech': 'CZ', prague: 'CZ', denmark: 'DK', sweden: 'SE', finland: 'FI', estonia: 'EE', 'united kingdom': 'GB', england: 'GB', scotland: 'GB', ireland: 'IE', japan: 'JP', vietnam: 'VN', cambodia: 'KH', antarctica: 'AQ', chile: 'CL', argentina: 'AR', canada: 'CA', mexico: 'MX', alaska: 'US', australia: 'AU', 'new zealand': 'NZ', turkey: 'TR', israel: 'IL', morocco: 'MA', malta: 'MT', montenegro: 'ME', luxembourg: 'LU' };
  var RIVER = { rhine: ['CH', 'FR', 'DE', 'NL'], danube: ['DE', 'AT', 'SK', 'HU'], 'grand european': ['NL', 'DE', 'AT', 'SK', 'HU'], seine: ['FR'], rhone: ['FR'], douro: ['PT', 'ES'], elbe: ['DE', 'CZ'], moselle: ['DE', 'LU', 'FR'], adriatic: ['IT', 'HR', 'ME', 'GR'], 'british isles': ['GB', 'IE'], mediterranean: ['ES', 'FR', 'IT', 'GR'] };
  function guessCountries(txt) { var t = ' ' + String(txt || '').toLowerCase() + ' ', out = [];
    Object.keys(RIVER).forEach(function (k) { if (t.indexOf(k) >= 0) RIVER[k].forEach(function (c) { if (out.indexOf(c) < 0) out.push(c); }); });
    Object.keys(CC).forEach(function (k) { if (t.indexOf(k) >= 0 && out.indexOf(CC[k]) < 0) out.push(CC[k]); }); return out.join(', '); }
  /* ---- Trip › Overview: Travel Insured quote ---- */
  function insuranceCard() { if (S.pg !== 'trip') return; var t = tripById(S.cur); if (!t || !t.db) return; var m = document.getElementById('m'); if (!m || document.getElementById('lvIns')) return;
    var sec = S.tab && (S.tab.tsec || S.tab.tr); if (sec && sec !== 'Overview') return;
    var host = [].slice.call(m.querySelectorAll('.cd')).filter(function (c) { var h = c.firstElementChild; return h && /^\s*Details\s*$/.test(h.textContent || ''); })[0] || m; var box = document.createElement('div'); box.id = 'lvIns'; box.className = 'lv-inscard' + (host === m ? ' cd lv-card' : '');
    box.innerHTML = '<div class="row sp"><h3 class="lv-h2" style="margin:0">Travel insurance</h3><button class="btn o s" onclick="lvInsQuote(' + t.db + ')">Get Travel Insured quote</button></div><p class="lv-small mu">Uses the travelers’ names, birth dates and home state from their contact (filled in from the guest information form).</p>'; host.appendChild(box); }
  W.lvInsQuote = function (tid) { api('GET', '/trips/' + tid + '/insurance/quote-input').then(function (d) {
    var miss = d.travelers.filter(function (x) { return x.missing.length; });
    var rows = d.travelers.map(function (x, i) { return '<tr><td>' + e(x.firstName + ' ' + x.lastName) + '</td><td>' + e(x.dateOfBirth || '—') + '</td><td>' + e(x.state || '—') + '</td><td><input id="tc' + i + '" type="number" min="0" step="1" style="width:110px" value="' + Math.round(d.tripCostTotal / Math.max(1, d.travelers.length)) + '"></td></tr>'; }).join('');
    dlg('Travel Insured quote', (d.connected ? '' : '<div class="err">Travel Insured is not connected yet: Profile settings › Travel Insured.</div>') + '<p class="lv-small mu">' + e(d.departureDate || '?') + ' to ' + e(d.returnDate || '?') + (d.destination ? ' · ' + e(d.destination) : '') + '</p>' +
      '<table class="t2" data-nopaging><thead><tr><th>Traveler</th><th>Birth date</th><th>State</th><th>Trip cost ($)</th></tr></thead><tbody>' + (rows || '<tr><td colspan="4" class="mu">No travelers on this trip yet.</td></tr>') + '</tbody></table>' +
      (miss.length ? '<p class="err">Missing: ' + miss.map(function (x) { return e(x.firstName) + ' (' + x.missing.join(', ') + ')'; }).join('; ') + '. Add it to the contact first.</p>' : '') +
      fld('insDest', 'Destination countries (2-letter codes)', guessCountries((d.destination || '') + ' ' + ((tripById('d' + tid) || {}).n || '')), 'placeholder="e.g. FR, DE, NL" spellcheck="false"', 'Filled in from the trip; check before quoting.') + '<div id="insOut"></div><div class="err" id="er" role="alert"></div>', 'Get quote', function () {
      var costs = d.travelers.map(function (x, i) { return Number(val2('tc' + i)) || 0; }), dest = val2('insDest').split(/[\s,;]+/).filter(Boolean);
      document.getElementById('er').textContent = ''; document.getElementById('insOut').innerHTML = '<p class="mu">Asking Travel Insured…</p>';
      api('POST', '/trips/' + tid + '/insurance/quote', { destinations: dest, tripCosts: costs }).then(function (r) { var q = r.quote || {};
        document.getElementById('insOut').innerHTML = '<p><b>Quote ' + e(q.quoteNumber || '') + '</b></p><ul>' + (q.products || []).map(function (p) { return '<li>' + e(p.productName || p.productCode) + ' <span class="mu">(' + e(p.productCode || '') + ')</span></li>'; }).join('') + '</ul><p class="lv-small mu">Open the quote in Travel Insured (TAP) with this quote number to see prices and send it to the client.</p>'; },
        function (x) { document.getElementById('insOut').innerHTML = ''; showErr('er', x); }); }); }, function (x) { toast(errText(x)); }); };

  /* ---- Client preview: change the background photo the client sees, and send it ---- */
  function previewTools() { if (['preview'].indexOf(S.pg) < 0) return; var t = tripById(S.cur); if (!t || !t.db || X.role === 'Traveler') return; var m = document.getElementById('m'); if (!m || document.getElementById('lvPrevTools')) return;
    var bar = document.createElement('div'); bar.id = 'lvPrevTools'; bar.className = 'lv-prevtools';
    bar.innerHTML = '<span class="mu">Client view of <b>' + e(t.n) + '</b></span><span style="flex:1"></span>' + (S.pg === 'clientview' ? '<button class="btn o s" onclick="go(\'portal\')">Portal (phone view)</button>' : '<button class="btn o s" onclick="go(\'clientview\')">Full-page client view</button>') + '<button class="btn o s" onclick="lvPrevBg(' + t.db + ')">' + ic('image', 14) + ' Change background photo</button>' + (typeof W.propSend === 'function' ? '<button class="btn s" onclick="propSend(\'' + t.id + '\')">Send to client</button>' : '');
    m.insertBefore(bar, m.firstChild); }
  W.lvPrevBg = function (tid) { if (typeof W.lvPickPhoto !== 'function') return; W.lvPickPhoto(function (x) { api('PUT', '/trips/' + tid + '/cover', { documentId: x.documentId || x.docId || x }).then(function () { toast('Background photo changed'); try { loadCovers(true); } catch (y) { } setTimeout(draw, 400); }, function (y) { toast(errText(y)); }); }, { title: 'Background photo for the client view' }); };

  /* ---- Client view, laid out like Tern's: full-width cover photo, advisor card, Full itinerary / Daily overview / Pricing ---- */
  var CV = { tab: 'Full itinerary' };
  function cvDate(sd, i) { if (!sd) return ''; var d = new Date(sd + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + i); return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' }); }
  function cvMoney(v) { return v ? '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : ''; }
  function clientView() {
    var t = tripById(S.cur) || (S.trips || []).find(function (x) { return x.db && x.st !== 'Archived'; }); if (!t) return hd('Client view') + emp('eye', 'No trips yet', 'Create a trip to preview what the client will see.');
    S.cur = t.id; var db = t.db;
    var it = X.itx && X.itx[t.id] && X.itx[t.id].opts ? X.itx[t.id] : null;
    var itS = !it && db ? load('cvit' + db, '/trips/' + db + '/itinerary') : null;
    var opts = it ? it.opts : (itS && itS.data ? itS.data.options || [] : []);
    var opt = (it && it.sel && opts.find(function (o) { return o.id === it.sel; })) || opts[0] || { days: [] };
    var ag = ((load('sett', '/settings').data || {}).agency) || {};
    var cvu = (db && covers && coverSrc(covers[db], 1600)) || (db && PMAP[db] && PMAP[db].cover) || '';
    var bk = db ? load('cvbk' + db, '/bookings?tripId=' + db + '&perPage=100', 60000) : null;
    var hero = '<div class="cv-hero"' + (cvu ? ' style="background-image:linear-gradient(180deg,rgba(11,31,58,.05) 35%,rgba(11,31,58,.82)),url(\'' + e(cvu) + '\')"' : '') + '><div class="cv-hero-in"><img class="cv-logo" src="./logo.png" alt="' + e(ag.name || 'Luxury Travel Institute') + '"><h1>' + e(t.n) + '</h1><p>' + e(fdr(t.sd, t.ed)) + (t.dest ? ' · ' + e(t.dest) : '') + '</p></div></div>';
    var adv = '<aside class="cv-adv cd"><img src="./logo.png" alt=""><div><b>' + e(t.ow || ag.name || 'Your advisor') + '</b><div class="mu">' + e(ag.name || 'Luxury Travel Institute') + '</div>' + (ag.email ? '<div><a class="lk" href="mailto:' + e(ag.email) + '">' + e(ag.email) + '</a></div>' : '') + (ag.phone ? '<div>' + e(ag.phone) + '</div>' : '') + '</div>' + (ag.email ? '<a class="btn o s" href="mailto:' + e(ag.email) + '?subject=' + encodeURIComponent(t.n) + '">Message advisor</a>' : '') + '</aside>';
    var tabs = '<div class="lv-ptabs cv-tabs">' + ['Full itinerary', 'Daily overview', 'Pricing'].map(function (x) { return '<button class="' + (CV.tab === x ? 'on' : '') + '" onclick="lvCvTab(\'' + x + '\')">' + x + '</button>'; }).join('') + '</div>';
    var body;
    if (!opts.length && itS && !itS.data) body = view(itS, function () { return ''; });
    else if (CV.tab === 'Full itinerary') body = (opt.days || []).map(function (d, i) { return '<section class="cv-day"><div class="cv-dayhd"><span class="cv-dn">Day ' + (i + 1) + '</span><span class="mu">' + e(cvDate(t.sd, i)) + '</span></div><h3>' + e(d.t || d.title || '') + '</h3>' +
        ((d.acts || []).map(function (a) { var img = a.img || (a.photo && a.photo.url) || ''; return '<div class="cv-act">' + (img ? '<img src="' + e(img) + '" alt="" loading="lazy">' : '') + '<div><b>' + e(a.title || '') + '</b>' + (a.time ? ' <span class="mu">· ' + e(a.time) + '</span>' : '') + (a.desc || a.d ? '<p>' + e(a.desc || a.d).replace(/\n/g, '<br>') + '</p>' : '') + (a.supplier ? '<div class="mu lv-small">' + e(a.supplier) + '</div>' : '') + '</div></div>'; }).join('') || '<p class="mu">Free time to explore.</p>') + '</section>'; }).join('') || emp('plane', 'No itinerary yet', 'Add days in the trip’s Itinerary.');
    else if (CV.tab === 'Daily overview') body = '<div class="cd"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Day</th><th>Date</th><th>Where</th><th>Plans</th></tr></thead><tbody>' + (opt.days || []).map(function (d, i) { return '<tr><td>' + (i + 1) + '</td><td>' + e(cvDate(t.sd, i)) + '</td><td>' + e(d.t || '') + '</td><td>' + e((d.acts || []).map(function (a) { return a.title; }).filter(Boolean).join(' · ') || '—') + '</td></tr>'; }).join('') + '</tbody></table></div></div>';
    else body = view(bk, function (b) { var items = (b.items || []).filter(function (x) { return x.status !== 'cancelled'; }), tot = 0;
      var rows = items.map(function (x) { tot += x.amount || 0; return '<tr><td>' + e(x.supplierName || x.category || 'Booking') + '</td><td>' + e(x.category || '') + '</td><td style="text-align:right">' + cvMoney(x.amount) + '</td></tr>'; }).join('');
      return rows ? '<div class="cd"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Item</th><th>Type</th><th style="text-align:right">Price</th></tr></thead><tbody>' + rows + '<tr><td colspan="2"><b>Total</b></td><td style="text-align:right"><b>' + cvMoney(tot) + '</b></td></tr></tbody></table></div></div><p class="lv-small mu">Commission and internal notes are never shown to the client.</p>' : emp('doc', 'No pricing yet', 'Prices appear here once bookings are added to the trip.'); });
    var banner = t.pub ? '' : '<div class="cv-banner">You are viewing an unpublished version. The client sees this once the trip is published.</div>';
    return '<div id="lvCv" class="cv">' + banner + hero + '<div class="cv-grid"><div>' + tabs + body + '</div>' + adv + '</div></div>';
  }
  W.lvCvTab = function (x) { CV.tab = x; draw(); };
  Pg.clientview = function () { return portalLink(); }; void clientView; try { ALIAS.clientview = 'portal'; ICN.clientview = 'eye'; } catch (x) { }

  /* ============================================================ 1.11.4 client portal: real photos and a cleaner layout */
  /* The cover and a photo for each activity come from the itinerary the trip follows (the same photos as in Tern). */
  var PMAP = {}, PMAPBusy = {};
  function photoMapFor(db) { if (PMAP[db] || PMAPBusy[db]) return PMAP[db] || null; PMAPBusy[db] = 1;
    api('GET', (X.role === 'Traveler' ? '/portal/trips/' : '/trips/') + db + '/photo-map').then(function (d) { PMAP[db] = d || { photos: {} }; if (S.pg === 'clientview') draw(); else portalPhotos(); }, function () { PMAP[db] = { photos: {} }; }).then(function () { delete PMAPBusy[db]; });
    return null; }
  function pkey(x) { return String(x || '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim(); }
  function portalPhotos() {
    if (['portal', 'preview', 'clientview'].indexOf(S.pg) < 0) return; var m = document.getElementById('m'); if (!m) return;
    m.querySelectorAll('.portal .pact').forEach(function (a) { var box = a.querySelector('div[style*="flex:1"]') || a.children[1]; if (!box) return; var d = box.querySelector(':scope > .mu'); if (d && !d.classList.contains('lv-pdesc') && d.textContent.length > 180) { d.classList.add('lv-pdesc'); d.title = 'Show more'; } });
    var t = tripById(S.cur); if (!t || !t.db) return; var pm = photoMapFor(t.db); if (!pm) return; var ph = pm.photos || {};
    var pc = m.querySelector('.portal .pcover'); if (pc && pm.cover && !(covers && coverSrc(covers[t.db], 1600))) { pc.style.backgroundImage = 'url("' + pm.cover + '")'; pc.style.backgroundSize = 'cover'; pc.style.backgroundPosition = 'center'; }
    var find = function (texts) { for (var i = 0; i < texts.length; i++) { var k = pkey(texts[i]); if (k && ph[k]) return ph[k]; var c = k.split(' ').slice(0, 2).join(' '); if (k.indexOf(' ') > 0 && ph[c]) return ph[c]; } return ''; };
    m.querySelectorAll('.portal .pact').forEach(function (a) { if (a.querySelector('.pimg')) return; var b = a.querySelector('b'), locs = [].map.call(a.querySelectorAll('.mu'), function (x) { return x.textContent; }).filter(function (x) { return x.length < 80; });
      var u = find([b ? b.textContent : ''].concat(locs)); if (!u) return; var img = document.createElement('img'); img.className = 'pimg lv-pimg'; img.alt = ''; img.loading = 'lazy'; img.src = u; var ico = a.querySelector('.pico'); if (ico) ico.parentNode.replaceChild(img, ico); else a.insertBefore(img, a.firstChild); });
    m.querySelectorAll('#lvCv .cv-act').forEach(function (a) { if (a.querySelector('img')) return; var b = a.querySelector('b'); var u = find([b ? b.textContent : '']); if (!u) return; var img = document.createElement('img'); img.alt = ''; img.loading = 'lazy'; img.src = u; a.insertBefore(img, a.firstChild); });
  }
  document.addEventListener('click', function (ev) { var d = ev.target && ev.target.closest ? ev.target.closest('.lv-pdesc') : null; if (d) d.classList.toggle('open'); });
  /* ---- Trips board: ‹ › scroll buttons, steady drag and drop, scroll position kept between redraws ---- */
  var BOARD = { x: 0, dragging: false, raf: 0 };
  function boardEnhance() { if (S.pg !== 'trips') return; var kb = document.querySelector('#m .kb'); if (!kb) return;
    if (kb.__lv) { return; } kb.__lv = true;
    kb.scrollLeft = BOARD.x; kb.addEventListener('scroll', function () { BOARD.x = kb.scrollLeft; arrows(); }, { passive: true });
    kb.querySelectorAll('img').forEach(function (i) { i.draggable = false; });
    kb.querySelectorAll('.kd').forEach(function (k) { k.addEventListener('dragstart', function () { BOARD.dragging = true; k.classList.add('lv-dragging'); document.body.classList.add('lv-boarddrag'); });
      k.addEventListener('dragend', function () { k.classList.remove('lv-dragging'); document.body.classList.remove('lv-boarddrag'); setTimeout(function () { BOARD.dragging = false; }, 120); kb.querySelectorAll('.dov').forEach(function (c) { c.classList.remove('dov'); }); });
      k.addEventListener('click', function (ev) { if (BOARD.dragging) { ev.stopImmediatePropagation(); ev.preventDefault(); } }, true); });
    kb.querySelectorAll('.kc').forEach(function (c) { c.addEventListener('dragleave', function (ev) { if (ev.relatedTarget && c.contains(ev.relatedTarget)) { ev.stopImmediatePropagation(); c.classList.add('dov'); } }, true); });
    kb.addEventListener('dragover', function (ev) { var r = kb.getBoundingClientRect(), edge = 80, dx = ev.clientX < r.left + edge ? -18 : ev.clientX > r.right - edge ? 18 : 0; if (dx) kb.scrollLeft += dx; });
    var seg = document.querySelector('#m .seg'), wrap = (seg && seg.parentNode) || kb.parentNode; if (!wrap.querySelector('.lv-kbnav')) { var nav = document.createElement('div'); nav.className = 'lv-kbnav'; nav.innerHTML = '<button class="lv-kbbtn prev" aria-label="Scroll the board left" title="Earlier columns" onclick="lvKb(-1)">‹</button><button class="lv-kbbtn next" aria-label="Scroll the board right" title="More columns" onclick="lvKb(1)">›</button>'; wrap.appendChild(nav); }
    function arrows() { var p = wrap.querySelector('.lv-kbbtn.prev'), n = wrap.querySelector('.lv-kbbtn.next'); if (!p) return; p.disabled = kb.scrollLeft < 4; n.disabled = kb.scrollLeft + kb.clientWidth >= kb.scrollWidth - 4; }
    arrows(); }
  W.lvKb = function (d) { var kb = document.querySelector('#m .kb'); if (!kb) return; var col = kb.querySelector('.kc'); var step = col ? col.getBoundingClientRect().width + 14 : 320; kb.scrollBy({ left: d * step * Math.max(1, Math.floor(kb.clientWidth / step) - 0), behavior: 'smooth' }); };

  /* ---- Click to call through Quo (the Quo app answers tel: links) ---- */
  function telLinks() { if (S.pg !== 'lcontact') return; document.querySelectorAll('#m a[href^="tel:"]').forEach(function (a) { a.title = 'Call with Phone.com'; });
    document.querySelectorAll('#m td, #m dd, #m .lc-val').forEach(function (n) { if (n.__tel || n.querySelector('a,button,input,select')) return; var t = (n.textContent || '').trim(); if (/^\+?[\d\s().\-]{10,}$/.test(t)) { n.__tel = true; n.innerHTML = '<a class="lk" href="tel:' + t.replace(/[^\d+]/g, '') + '" title="Call with Phone.com" onclick="event.preventDefault();lvQuo(\'' + t.replace(/[^\d+]/g, '') + '\')">' + e(t) + '</a>'; } }); }


  /* ---- Trips board drop (1.10.1): save the status straight to the server, so a trip never jumps back to its old column ---- */
  var baseTrDrop = W.trDrop;
  W.trDrop = function (id, st) { var t = tripById(id); S.dg = null;
    if (!t || !t.db || st === 'Cancelled' || typeof baseTrDrop !== 'function') return baseTrDrop && baseTrDrop.apply(this, arguments);
    if (t.st === st || t.__saving) return; if (!can('trips.edit')) { toast('Your role cannot change trips'); return; }
    t.__saving = true; var from = t.st;
    var card = [].slice.call(document.querySelectorAll('#m .kd')).filter(function (k) { return (k.getAttribute('onclick') || '').indexOf("'" + id + "'") >= 0; })[0];
    var col = [].slice.call(document.querySelectorAll('#m .kc')).filter(function (c) { return (c.getAttribute('aria-label') || '') === st + ' column'; })[0];
    if (card && col) { card.classList.add('lv-saving'); col.insertBefore(card, (col.querySelector('h4') || {}).nextSibling || null); }
    api('PUT', '/trips/' + t.db, { status: st }).then(function (r) { var nt = r && r.trip || {};
      // use the status we asked for: the live host's answer can still show the old row for a moment
      var cur = tripById(id) || t; [t, cur].forEach(function (o) { o.st = st; try { o.s = STATUS_LEGACY[st] || o.s; } catch (x) { } o.arch = st === 'Archived' ? 1 : 0; if (nt.version && nt.version > (o.rev || 0)) o.rev = nt.version; o.__saving = false; });
      toast(t.n + ' → ' + st); draw();
      setTimeout(function () { api('GET', '/trips/' + t.db).then(function (g) { var x = g && g.trip; var o = tripById(id); if (!x || !o) return; if (x.version) o.rev = Math.max(o.rev || 0, x.version); if (x.status && x.status !== o.st) { o.st = x.status; draw(); } }).catch(function () { }); }, 1500); },
      function (x) { t.__saving = false; t.st = from; toast('Not moved: ' + errText(x)); draw(); }); };

  /* ---- Staff: the owner can set the password when adding someone ---- */
  W.sfNew = function () { var owner = me().role === 'owner';
    dlg('Add staff member', fld('sn1', 'Full name', '', 'maxlength="120" autocomplete="off"') + fld('sn2', 'Email (used to sign in, must be their own)', '', 'type="email" autocomplete="off"') +
      '<label for="sn3">Role</label><select id="sn3">' + ROLE_OPTS.filter(function (r) { return owner || ['admin', 'owner'].indexOf(r[0]) < 0; }).map(function (r) { return '<option value="' + r[0] + '"' + (r[0] === 'advisor' ? ' selected' : '') + '>' + r[1] + '</option>'; }).join('') + '</select>' +
      '<div class="lv-2col">' + fld('sn4', 'Password', '', 'type="password" autocomplete="new-password" minlength="12"', 'At least 12 characters. Leave empty to send them a set-password link instead.') + fld('sn5', 'Repeat password', '', 'type="password" autocomplete="new-password"') + '</div><div class="err" id="er" role="alert"></div>', 'Add', function () {
      var pw = (document.getElementById('sn4') || {}).value || '', pw2 = (document.getElementById('sn5') || {}).value || '';
      if (pw !== pw2) { document.getElementById('er').textContent = 'The two passwords are different'; return; }
      api('POST', '/staff', { fullName: val2('sn1'), email: val2('sn2'), role: val2('sn3'), password: pw || undefined }).then(function (r) { cl(); drop('staff'); draw();
        if (r.resetUrl) dlg('Staff member added', '<p><b>' + e(r.staff.fullName) + '</b> can now set a password with this one-time link (it expires in 60 minutes). Send it through a trusted channel.</p><input readonly aria-label="Password link" value="' + e(r.resetUrl) + '" onfocus="this.select()">', null);
        else toast(r.staff.fullName + ' can now sign in with the password you set'); }, function (x) { showErr('er', x); }); }); };

  /* ---- Quo dialer beside LTI: the phone icon opens the Quo web app in a small window; clicking a number dials through Quo ---- */
  var quoWin = null;
  W.lvQuo = function (num) { var url = 'https://my.phone.com/'; var w = 420, h = Math.min(820, screen.availHeight - 40), left = Math.max(0, screen.availWidth - w - 10);
    try { if (quoWin && !quoWin.closed) quoWin.focus(); else quoWin = W.open(url, 'lti-phonecom', 'popup=yes,width=' + w + ',height=' + h + ',left=' + left + ',top=20'); } catch (x) { }
    if (!quoWin) toast('Allow pop-ups for traveladvisor.pro to open Phone.com'); };
  /* 1.11.38: clicking a number places the call through Phone.com (your extension rings first); without an extension set, the phone app is asked as before */
  var quoOpen = W.lvQuo;
  // every phone link in LTI (contacts, trips, travelers, call history) dials through Phone.com
  if (!W.__lvTelHook) { W.__lvTelHook = 1; document.addEventListener('click', function (ev) { var a = ev.target && ev.target.closest ? ev.target.closest('a[href^="tel:"]') : null; if (!a || ev.ctrlKey || ev.metaKey || ev.shiftKey) return; ev.preventDefault(); ev.stopPropagation(); W.lvQuo(a.getAttribute('href').slice(4)); }, true); }
  W.lvQuo = function (num) { if (!num) return quoOpen(); var n = String(num).replace(/[^\d+]/g, '');
    toast('Calling ' + n + ' through Phone.com…');
    api('POST', '/calls/dial', { number: n }).then(function (r) { toast(r.message || 'Phone.com is ringing your phone'); }, function (x) { var m = errText(x);
      toast(m); if (/No Phone\.com extension/.test(m)) quoOpen(); }); };
  function quoButtons() { /* 1.11.9: the phone button opens Phone.com beside LTI; Shift-click opens LTI's own call panel */ var b = document.querySelector('#top button[aria-label*="hone" i], #top button[aria-label*="Softphone" i], #top button[aria-label*="call" i]');
    if (b && !b.__quo) { b.__quo = true; b.title = 'Open Phone.com (Shift-click for LTI calls)'; b.addEventListener('click', function (ev) { if (ev.shiftKey) return; ev.stopImmediatePropagation(); ev.preventDefault(); lvQuo(); }, true); } }
  function v110Draw() {
    try { document.documentElement.classList.toggle('lv-fullprev', S.pg === 'lvtprev'); } catch (x) { }
    if (!(Pg.staff && Pg.staff.__hub) || W.__lvHubBind()) { W.__lvHubBind(); draw(); return; }
    if (S.pg === 'preview') { S.pg = 'clientview'; draw(); return; }
    if (S.pg === 'clientview' && !CV.waited) { var tt = tripById(S.cur); if (tt && tt.db && !covers) { CV.waited = true; var iv = setInterval(function () { if (covers || S.pg !== 'clientview') { clearInterval(iv); CV.waited = false; if (covers && covers[tt.db] && S.pg === 'clientview') draw(); } }, 400); } }
    try { advisorsCard(); } catch (x) { }
    try { referralCard(); termsCard(); insuranceCard(); previewTools(); boardEnhance(); telLinks(); quoButtons(); } catch (x) { if (W.console) console.warn('[LTI 1.10]', x); }
  }


  /* ============================================================ 1.10.2: itinerary templates like Tern (Overview · Itinerary · Bookings, full-page Preview) */
  var BUDGETS = ['$1,000 - 5,000', '$5,001 - $7,500', '$7,501 - $10,000', '$10,001 - $15,000', '$15,001 - $20,000', '$20,001+'];
  var TP = { tab: 'Full Itinerary', det: null };
  /* 1.11.18: itinerary videos (Vimeo or YouTube embed links copied from Tern), shown under the Overview text like Tern. Links only: no file
   * is re-hosted. The player URL is rebuilt from the video id, so a stored value can never inject anything else. */
  function vidSrc(u) { u = String(u && u.url || u || '').trim(); var m;
    if ((m = /^https:\/\/player\.vimeo\.com\/video\/(\d+)/.exec(u)) || (m = /^https:\/\/(?:www\.)?vimeo\.com\/(\d+)/.exec(u))) return 'https://player.vimeo.com/video/' + m[1] + '?dnt=1&title=0&byline=0';
    if ((m = /^https:\/\/(?:www\.)?youtube(?:-nocookie)?\.com\/(?:embed\/|watch\?v=)([\w-]{6,})/.exec(u)) || (m = /^https:\/\/youtu\.be\/([\w-]{6,})/.exec(u))) return 'https://www.youtube-nocookie.com/embed/' + m[1] + '?rel=0';
    return ''; }
  function vidHtml(list) { return (list || []).map(function (v) { var src = vidSrc(v); return src ? '<div class="lv-video"><iframe src="' + e(src) + '" title="' + e((v && v.title) || 'Itinerary video') + '" loading="lazy" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div>' : ''; }).join(''); }
  W.lvTplVideoAdd = function () { var i = document.getElementById('lvtvid'), v = i ? i.value.trim() : ''; if (!vidSrc(v)) { toast('Paste a Vimeo or YouTube link'); return; } TPL.body.videos = (TPL.body.videos || []).concat([{ url: v, title: '', source: 'Added' }]); markDirty(); draw(); };
  W.lvTplVideoDel = function (i) { (TPL.body.videos || []).splice(i, 1); markDirty(); draw(); };
  function tplOverviewHtml(b) {
    if (b.overviewHtml) return String(b.overviewHtml);
    var t = String(b.overview || '').trim(); if (!t) return '';
    return t.split(/\n+/).map(function (p, i) { return i === 0 && p.length < 90 ? '<h2>' + e(p) + '</h2>' : '<p>' + e(p) + '</p>'; }).join('');
  }
  function cleanHtml(h) { // keep simple formatting only
    var d = document.createElement('div'); d.innerHTML = String(h || '');
    d.querySelectorAll('script,style,iframe,object,embed,form,input,button').forEach(function (n) { n.remove(); });
    d.querySelectorAll('*').forEach(function (n) { [].slice.call(n.attributes).forEach(function (a) { var k = a.name.toLowerCase(); if (k.indexOf('on') === 0 || (k === 'href' && /^\s*javascript:/i.test(a.value)) || (k === 'src' && !/^(https?:|\.\/api\/|data:image\/)/i.test(a.value)) || ['href', 'src', 'alt', 'style', 'target'].indexOf(k) < 0) n.removeAttribute(a.name); }); if (n.tagName === 'A') { n.setAttribute('target', '_blank'); n.setAttribute('rel', 'noopener'); } });
    return d.innerHTML;
  }
  var PHMAP = null;
  function photoMap() { // place name → library photo, so templates without photos still show the right pictures (like Tern)
    if (PHMAP && PHMAP.done) return PHMAP.m; var m = {}, done = true;
    for (var pg = 1; pg <= 10; pg++) { var s = load('tpph' + pg, '/library/templates?kind=document&tag=photo&summary=1&perPage=500&page=' + pg, 1800000); if (!s.data) { done = false; break; }
      (s.data.items || []).forEach(function (x) { var b = x.body || {}; if (!b.documentId || x.fileMissing) return; var k = String(b.location || '').toLowerCase().trim(); if (k && !m[k]) m[k] = b.documentId; var k2 = String(x.title || '').replace(/\.(jpe?g|png|webp|gif)$/i, '').toLowerCase().trim(); if (k2 && !m['t:' + k2]) m['t:' + k2] = b.documentId; });
      if ((s.data.items || []).length < 500) break; }
    PHMAP = { m: m, done: done }; if (!done) PHMAP = null; return m; }
  function matchPhoto(place) { if (!place) return null; var m = photoMap(), k = String(place).toLowerCase().trim(); return m[k] || m['t:' + k] || m[k.split(',')[0].trim()] || null; }
  function itemImg(it, w) { if (it.photoDocumentId) return photoUrl(it.photoDocumentId, w || 800); if (it.imageUrl && /^https:\/\//.test(it.imageUrl)) return it.imageUrl; return ''; } // no guessing by place name: an item shows its own photo (as in Tern) or none
  function tplCover(b, days, w) { if (b.coverDocumentId) return photoUrl(b.coverDocumentId, w || 1800); if (b.coverUrl && /^https:\/\//.test(b.coverUrl)) return b.coverUrl;
    for (var i = 0; i < days.length; i++) { if (days[i].coverDocumentId) return photoUrl(days[i].coverDocumentId, w || 1800); }
    for (var j = 0; j < days.length; j++) { var it = days[j].items && days[j].items[0]; if (it) { var u = itemImg(it, w || 1800); if (u) return u; } } return ''; }
  /* 1.11.4 hero: one sharp photo when the cover is big enough; otherwise three of the itinerary's own photos side by side, so nothing is stretched or blurry. */
  function tplMainCover(b) { if (b.coverDocumentId) return photoUrl(b.coverDocumentId, 2400); if (b.coverUrl && /^https:\/\//.test(b.coverUrl)) return b.coverUrl; return ''; }
  function heroPicks(days) { var all = [], seen = {};
    days.forEach(function (d) { var u = d.coverDocumentId ? photoUrl(d.coverDocumentId, 1600) : ''; if (!u) { for (var k = 0; k < (d.items || []).length && !u; k++) u = itemImg(d.items[k], 1600); } if (u && !seen[u]) { seen[u] = 1; all.push(u); } });
    if (all.length <= 3) return all; var n = all.length; return [all[0], all[Math.floor((n - 1) / 2)], all[n - 1]]; }
  function heroStrip(list, extra) { return '<div class="tp-hero tp-strip tp-strip' + list.length + '">' + list.map(function (u) { return '<img src="' + e(u) + '" alt="">'; }).join('') + (extra || '') + '</div>'; }
  function heroHtml(main, picks, extra) {
    if (!main && picks.length >= 2) return heroStrip(picks.slice(0, 3), extra);
    main = main || picks[0] || '';
    if (!main) return '<div class="tp-hero tp-hero-none">' + (extra || '') + '</div>';
    var alt = picks.filter(function (u) { return u !== main; }).slice(0, 2);
    return '<div class="tp-hero"><img class="tp-hero-img" src="' + e(main) + '" alt="" onload="lvHeroChk(this)" data-alt="' + e(JSON.stringify(alt)) + '">' + (extra || '') + '</div>'; }
  W.lvHeroChk = function (img) { try { var box = img.parentNode, need = Math.min(1400, box.clientWidth * 0.85); if (!box || img.naturalWidth >= need) return;
      var alt = JSON.parse(img.getAttribute('data-alt') || '[]'), extra = box.querySelector('.tp-chbg');
      if (alt.length >= 1) { var tmp = document.createElement('div'); tmp.innerHTML = heroStrip([img.getAttribute('src')].concat(alt).slice(0, 3), extra ? extra.outerHTML : ''); box.parentNode.replaceChild(tmp.firstChild, box); }
      else box.classList.add('tp-hero-small'); } catch (x) { } };
  function tpMoney(n) { return '$' + (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function priceOf(x) { var v = parseFloat(String(x == null ? '' : x).replace(/[^0-9.\-]/g, '')); return isNaN(v) ? 0 : v; }
  function folderName(t) { try { var p = folderTree(store.itf.data.items).path(t.folderId); return p.length ? p[p.length - 1].name : 'Itinerary templates'; } catch (x) { return 'Itinerary templates'; } }
  function ensureFolders() { if (!store.itf || !store.itf.data) load('itf', '/library/folders?section=itinerary'); }

  /* --- template page shell --- */
  var oldBuilder = Pg.lvtpl;
  function tplPage() {
    if (!TPL || TPL.error || TPL.loading || !TPL.t) return oldBuilder();
    ensureFolders();
    var t = TPL.t, manage = can('library.manage'), tab = TPL.tab === 'Itinerary' || TPL.tab === 'Bookings' ? TPL.tab : 'Overview';
    var side = '<aside class="lvt-side" aria-label="Template sections"><a class="lvt-back" onclick="lvTplBack()">‹ ' + e(folderName(t).toUpperCase()) + '</a>' +
      '<div class="lvt-grp">General</div>' + [['Overview', 'list'], ['Itinerary', 'doc']].map(function (x) { return '<button class="lvt-nav' + (tab === x[0] ? ' on' : '') + '" onclick="lvTplTab(\'' + x[0] + '\')">' + ic(x[1], 15) + ' ' + x[0] + '</button>'; }).join('') +
      '<div class="lvt-grp">Finances</div><button class="lvt-nav' + (tab === 'Bookings' ? ' on' : '') + '" onclick="lvTplTab(\'Bookings\')">' + ic('dollar', 15) + ' Bookings</button></aside>';
    var head = '<div class="lvt-head"><div class="lvt-title">' + (manage ? '<input aria-label="Template name" value="' + e(t.title) + '" oninput="lvTplTitle(this.value)"><span class="lvt-pen" aria-hidden="true">✎</span>' : '<h1>' + e(t.title) + '</h1>') + '</div>' +
      '<div class="row" style="gap:8px;align-items:center;flex-wrap:nowrap"><span id="lvsave" class="mu lv-small" role="status">' + (TPL.saving ? 'Saving…' : TPL.dirty ? 'Unsaved changes' : 'All changes saved') + '</span>' +
      menu('tplmore', [['Create Trip from Template', 'lvTplCreateTrip()'], ['Make a Copy', 'lvTplCopy()'], ['Move Template', 'lvItMove(' + t.id + ')'], ['Archive Template', 'lvItArchive(' + t.id + ')', 1]]) +
      (typeof W.lbShare === 'function' ? '<button class="btn o" onclick="lbShare(\'templates\',' + t.id + ')">Share</button>' : '') +
      '<button class="btn o" onclick="lvTplPreview()">' + ic('eye', 14) + ' Preview</button>' +
      (manage ? '<button id="lvtplsave" class="btn" onclick="lvTplSave()"' + (TPL.dirty && !TPL.saving ? '' : ' disabled') + '>Save</button>' : '') + '</div></div>';
    var body;
    if (tab === 'Itinerary') { var full = oldBuilder(), at = full.indexOf('<div class="lv-builder'); body = at >= 0 ? full.slice(at) : full; }
    else if (tab === 'Bookings') body = tplBookings();
    else body = tplOverview(manage);
    return '<div class="lvt">' + side + '<div class="lvt-main">' + head + body + '</div></div>';
  }
  function tplOverview(manage) {
    var b = TPL.body, cov = b.coverDocumentId ? photoUrl(b.coverDocumentId, 900) : (b.coverUrl || '');
    var sup = load('lvsup', '/suppliers?perPage=200', 300000), supList = sup.data ? (sup.data.items || sup.data.suppliers || []) : [];
    var tb = function (cmd, label, icon, arg) { return '<button type="button" class="lvt-tb" title="' + label + '" aria-label="' + label + '" onmousedown="event.preventDefault()" onclick="lvOvCmd(\'' + cmd + '\'' + (arg ? ',\'' + arg + '\'' : '') + ')">' + icon + '</button>'; };
    var toolbar = manage ? '<div class="lvt-toolbar" role="toolbar" aria-label="Formatting">' + tb('undo', 'Undo', '↶') + tb('redo', 'Redo', '↷') + '<span class="lvt-sep"></span>' +
      '<select aria-label="Text style" onmousedown="lvOvSave()" onchange="lvOvCmd(\'formatBlock\',this.value);this.selectedIndex=0"><option value="">¶ Paragraph</option><option value="P">Paragraph</option><option value="H2">Heading 1</option><option value="H3">Heading 2</option><option value="BLOCKQUOTE">Quote</option></select><span class="lvt-sep"></span>' +
      tb('bold', 'Bold', '<b>B</b>') + tb('italic', 'Italic', '<i>I</i>') + tb('underline', 'Underline', '<u>U</u>') + tb('link', 'Link', '🔗') + tb('hiliteColor', 'Highlight', '<span style="background:#fde68a;padding:0 3px">A</span>', '#fde68a') + tb('removeFormat', 'Clear formatting', '⌫') + '<span class="lvt-sep"></span>' +
      tb('insertUnorderedList', 'Bulleted list', '• ≡') + tb('image', 'Image from Library', '🖼') + '<span class="lvt-sep"></span>' + tb('justifyLeft', 'Align left', '⇤') + tb('justifyCenter', 'Center', '↔') + '</div>' : '';
    var ov = '<section class="cd lvt-card"><header><h2>Overview</h2></header><div class="lvt-editor">' + toolbar +
      '<div id="lvtov" class="lvt-rte"' + (manage ? ' contenteditable="true" oninput="lvOvInput()" onblur="lvOvSave()"' : '') + ' data-ph="Write an overview: what makes this trip special…">' + cleanHtml(tplOverviewHtml(b)) + '</div></div>' +
      ((b.videos || []).length || manage ? '<div class="lvt-videos">' + (b.videos || []).map(function (v, i) { return '<div class="lvt-vid">' + vidHtml([v]) + (manage ? '<button class="btn o s" onclick="lvTplVideoDel(' + i + ')">Remove video</button>' : '') + '</div>'; }).join('') +
        (manage ? '<div class="lvt-vidadd"><input id="lvtvid" type="url" placeholder="Paste a Vimeo or YouTube link to add a video" aria-label="Video link"><button class="btn o s" onclick="lvTplVideoAdd()">Add video</button></div>' : '') + '</div>' : '') + '</section>';
    var set = '<section class="cd lvt-card lvt-set"><header><h2>Template Settings</h2></header><div class="bd fm">' +
      '<label>Cover Photo</label><div class="lvt-cover">' + (cov ? '<img src="' + e(cov) + '" alt="Cover photo">' + (manage ? '<div class="lvt-cover-b"><button class="btn o s" onclick="lvTplCover()">Change</button><button class="btn o s" onclick="lvTplCover(1)">Remove</button></div>' : '') : (manage ? '<button class="btn o" onclick="lvTplCover()">+ Add Photo</button>' : '<span class="mu">No cover photo</span>')) + '</div>' + (cov ? '' : '<p class="mu lv-small">Without a cover, the preview shows three photos from this itinerary side by side.</p>') +
      tplPhotos(manage) + // 1.11.35: the 3 itinerary photos on the Overview the editor really shows
      '<label for="lvtsup">Primary Supplier</label><input id="lvtsup" list="lvtsupl" placeholder="Search for a supplier" value="' + e(b.primarySupplier || '') + '" oninput="lvTplSet(\'primarySupplier\',this.value)"' + (manage ? '' : ' disabled') + '><datalist id="lvtsupl">' + supList.map(function (s) { return '<option value="' + e(s.name || s.title || '') + '">'; }).join('') + '</datalist>' +
      '<p class="mu lv-small">Individual packages and activities within this itinerary can have other suppliers.</p>' +
      '<label for="lvtbud">Budget Range (Per Person)</label><select id="lvtbud" onchange="lvTplSet(\'budgetRange\',this.value)"' + (manage ? '' : ' disabled') + '><option value=""></option>' + BUDGETS.map(function (x) { return '<option' + (b.budgetRange === x ? ' selected' : '') + '>' + e(x) + '</option>'; }).join('') + '</select>' +
      '<p class="mu lv-small">Individual packages and activities within this itinerary can have specific prices.</p>' +
      '<label for="lvos">Library summary</label><input id="lvos" maxlength="500" value="' + e(TPL.t.summary || '') + '" oninput="lvTplSummary(this.value)"' + (manage ? '' : ' disabled') + '></div></section>';
    return '<div class="lvt-ovgrid">' + ov + set + '</div>';
  }
  function tplBookings() {
    var rows = [], tot = 0;
    TPL.days.forEach(function (d, i) { d.items.forEach(function (it) { if (it.price || it.supplier) { var p = priceOf(it.price); tot += p; rows.push('<tr><td>Day ' + (i + 1) + '</td><td>' + e(it.title || it.place || '') + '</td><td>' + e(typeLabel(it.type)) + '</td><td>' + e(it.supplier || '') + '</td><td style="text-align:right">' + (it.price ? tpMoney(p) : '') + '</td></tr>'); } }); });
    return '<section class="cd lvt-card"><header><h2>Bookings</h2></header>' + (rows.length ? '<div class="tw"><table class="t2" data-nopaging><thead><tr><th>Day</th><th>Item</th><th>Type</th><th>Supplier</th><th style="text-align:right">Price</th></tr></thead><tbody>' + rows.join('') + '<tr><td colspan="4"><b>Total per person</b></td><td style="text-align:right"><b>' + tpMoney(tot) + '</b></td></tr></tbody></table></div>'
      : '<div class="bd">' + emp('dollar', 'No bookings in this template', 'Add a supplier or price to items in the Itinerary tab and they appear here. They become bookings when you create a trip from this template.') + '</div>') + '</section>';
  }
  var ovRange = null;
  W.lvOvInput = function () { var el = document.getElementById('lvtov'); if (!el) return; TPL.body.overviewHtml = el.innerHTML; markDirty(); try { var s = getSelection(); if (s.rangeCount) ovRange = s.getRangeAt(0).cloneRange(); } catch (x) { } };
  W.lvOvSave = function () { try { var s = getSelection(), el = document.getElementById('lvtov'); if (s.rangeCount && el && el.contains(s.anchorNode)) ovRange = s.getRangeAt(0).cloneRange(); } catch (x) { } };
  function ovRestore() { var el = document.getElementById('lvtov'); if (!el) return null; el.focus(); if (ovRange) { try { var s = getSelection(); s.removeAllRanges(); s.addRange(ovRange); } catch (x) { } } return el; }
  W.lvOvCmd = function (cmd, arg) {
    if (cmd === 'link') { W.lvOvSave(); dlg('Add link', '<label for="lvlnk">Web address</label><input id="lvlnk" placeholder="https://">', 'Add link', function () { var u = val('lvlnk'); if (!/^https?:\/\//i.test(u)) return err('Start the address with https://'); cl(); ovRestore(); document.execCommand('createLink', false, u); W.lvOvInput(); }); return; }
    if (cmd === 'image') { W.lvOvSave(); W.lvPickPhoto(function (p) { ovRestore(); document.execCommand('insertHTML', false, '<img src="' + thumbUrl(p.documentId, 1200) + '" alt="' + e(p.title || '') + '">'); W.lvOvInput(); }, { title: 'Insert a photo from the Library' }); return; }
    if (!arg && cmd === 'formatBlock') return;
    ovRestore(); try { if (cmd === 'hiliteColor') document.execCommand('styleWithCSS', false, true); document.execCommand(cmd, false, cmd === 'formatBlock' ? '<' + arg + '>' : (arg || null)); } catch (x) { }
    W.lvOvInput();
  };
  W.lvTplSet = function (k, v) { TPL.body[k] = v; markDirty(); };
  W.lvTplCover = function (remove) { if (remove) { delete TPL.body.coverDocumentId; delete TPL.body.coverUrl; touch(); return; }
    W.lvPickPhoto(function (p) { TPL.body.coverDocumentId = p.documentId; delete TPL.body.coverUrl; touch(); }, { title: 'Choose a cover photo for this itinerary' }); };
  // the old picker calls lvPickPhoto('cover'|'item', j); the newer picker takes a callback
  var pickNew = W.lvPickPhoto;
  W.lvPickPhoto = function (a, b) { if (typeof a === 'string') { var target = a, j = b; if (target === 'item' && j === -1) { toast('Add the item first, then choose its photo.'); return; } return pickNew(function (p) { W.lvSetPhoto(target, j, p.documentId); }, { title: target === 'cover' ? 'Choose the day cover photo' : 'Choose a photo for this item' }); } return pickNew(a, b); };
  W.lvSetPhoto = function (target, j, docId) { if (target === 'cover') TPL.days[L.tplDay].coverDocumentId = docId; else TPL.days[L.tplDay].items[j].photoDocumentId = docId; try { cl(); } catch (x) { } touch(); };
  W.lvTplCopy = function () { var id = TPL && TPL.id; if (!id) return; api('POST', '/library/templates/' + id + '/duplicate').then(function (r) { toast('Copy made'); drop('itt'); var nid = r && r.template && r.template.id; if (nid) W.lvItOpen(nid); }).catch(function (x) { toast(errText(x)); }); };
  W.lvTplCreateTrip = function (tid) { var id = tid || (TPL && TPL.id); var name = (TPL && TPL.t && TPL.id === id ? TPL.t.title : '') || 'New trip';
    if (TPL && TPL.dirty) { toast('Save the template first.'); return; }
    dlg('Create Trip from Template', '<label for="lvctn">Trip name</label><input id="lvctn" maxlength="190" value="' + e(name) + '"><p class="mu lv-small">The days, items and descriptions of this template are copied into the new trip. You can change them afterwards.</p>', 'Create Trip', function () {
      var n = val('lvctn'); if (!n) return err('Enter a trip name.');
      return api('POST', '/trips', { name: n, status: 'Inquiry' }).then(function (r) { var trip = r.trip || r; return api('POST', '/library/templates/' + id + '/use', { tripId: trip.id }).then(function () { return trip; }); })
        .then(function () { cl(); toast('Trip created'); setTimeout(function () { location.hash = '#trips'; location.reload(); }, 600); }).catch(function (x) { err(errText(x)); });
    }); };
  W.lvTplPreview = function () { if (!TPL || !TPL.t) return; TP.tab = 'Full Itinerary'; TP.det = null; S.pg = 'lvtprev'; S.menu = null; draw(); try { document.getElementById('m').scrollTop = 0; } catch (x) { } };
  W.lvTpBack = function () { S.pg = 'lvtpl'; draw(); };
  W.lvTpBg = function () { if (!TPL || !TPL.t) return; W.lvPickPhoto(function (p) {
      var body = Object.assign({}, TPL.body, { coverDocumentId: p.documentId, days: TPL.days.map(function (d, i) { return Object.assign({}, d, { day: i + 1 }); }) }); delete body.coverUrl;
      if (TPL.dirty) { TPL.body.coverDocumentId = p.documentId; delete TPL.body.coverUrl; touch(); toast('Background changed. Click Save in the template to keep it.'); return; }
      api('PUT', '/library/templates/' + TPL.id, { title: TPL.t.title, summary: TPL.t.summary, version: TPL.t.version, body: body }).then(function (r) { TPL.t = r.template; TPL.body = Object.assign({}, r.template.body || {}); drop('itt'); toast('Background photo changed'); draw(); })
        .catch(function (x) { toast(x.status === 409 ? 'Someone else changed this template. Reload it and try again.' : errText(x)); });
    }, { title: 'Choose the background photo' }); };
  // full-width preview (no app sidebar), like Tern

  W.lvTpTab = function (x) { TP.tab = x; draw(); };
  W.lvTpDet = function (d, j) { TP.det = d == null ? null : [d, j]; draw(); };
  /* Copy link: a public page that shows this itinerary only (no sign-in, no staff app). */
  W.lvTpLink = function () { if (!TPL || !TPL.id) return; api('POST', '/library/templates/' + TPL.id + '/share-link', {}).then(function (r) {
      var u = location.origin + location.pathname.replace(/[^/]*$/, '') + 'itinerary.html#' + r.token;
      var done = function () { toast('Link copied. It shows this itinerary only.'); };
      try { navigator.clipboard.writeText(u).then(done, function () { W.lvShowLink(u); }); } catch (x) { W.lvShowLink(u); } }, function (x) { toast(errText(x)); }); };
  W.lvShowLink = function (u) { dlg('Itinerary link', '<p>Anyone with this link sees this itinerary only.</p><input id="lvShareU" readonly value="' + e(u) + '" onfocus="this.select()">', 'Copy', function () { W.lvCopy('lvShareU'); cl(); }); };

  /* --- full-page preview, like Tern's "Preview Template" --- */
  function tplPreview() {
    if (!TPL || !TPL.t) return hd('Preview') + emp('map', 'No template open', 'Open one from Library › Itineraries.');
    ensureFolders();
    var t = TPL.t, b = TPL.body, D = TPL.days, cov = tplCover(b, D, 2400), ag = ((load('sett', '/settings').data || {}).agency) || {};
    var who = t.updatedBy || (me().name || ''), agency = ag.name || 'Luxury Travel Institute', ini = (who || agency).split(/\s+/).map(function (x) { return x.charAt(0); }).join('').slice(0, 2).toUpperCase();
    var total = 0; D.forEach(function (d) { d.items.forEach(function (it) { total += priceOf(it.price); }); });
    var top = '<div class="tp-top"><nav class="tp-crumbs"><a class="lk" onclick="lvTpBack()">' + e(t.title) + '</a> <span>›</span> <a class="lk" onclick="lvTplBack()">' + e(folderName(t)) + '</a> <span>›</span> <span>Preview Template</span></nav><div class="row" style="gap:8px">' + (can('library.manage') ? '<button class="btn o s" onclick="lvTpEdit()">' + ic('edit', 14) + ' Edit itinerary</button>' : '') + '<button class="btn o s" onclick="lvTpLink()" title="Copy link">' + ic('copy', 14) + ' Copy link</button></div></div>';
    var hero = heroHtml(tplMainCover(b), heroPicks(D), can('library.manage') ? '<button class="btn o tp-chbg" onclick="lvTpBg()">' + ic('image', 14) + ' Change background photo</button>' : '');
    var info = '<div class="tp-in"><div class="tp-kicker">' + ic('map', 15) + ' Itinerary Template</div><h1 class="tp-h1">' + e(t.title) + '</h1>' +
      '<div class="tp-by"><span class="tp-av">' + e(ini) + '</span><span>' + e(who) + (who ? ' • ' : '') + e(agency) + '</span><span style="flex:1"></span>' +
      (can('library.manage') ? '<button class="btn o" onclick="lvTplCopy()">Make a Copy</button>' : '') + (can('trips.edit') ? '<button class="btn" onclick="lvTplCreateTrip()">Create Trip</button>' : '') + '</div>' +
      '<div class="tp-price">' + tpMoney(total) + (b.budgetRange ? ' <span class="mu">· Budget ' + e(b.budgetRange) + ' per person</span>' : '') + '</div>' +
      '<div class="tp-tabs" role="tablist">' + ['Full Itinerary', 'Overview', 'Pricing'].map(function (x) { return '<button role="tab" aria-selected="' + (TP.tab === x) + '" class="' + (TP.tab === x ? 'on' : '') + '" onclick="lvTpTab(\'' + x + '\')">' + x + '</button>'; }).join('') + '</div>';
    var ovHtml = cleanHtml(tplOverviewHtml(b)), body = '';
    var secH = function (h) { return '<div class="tp-sec"><h2>' + h + '</h2><hr></div>'; };
    if (TP.tab === 'Full Itinerary') {
      var vids = vidHtml(b.videos);
      body = (ovHtml || vids ? secH('Overview') + '<div class="tp-ov">' + ovHtml + vids + '</div>' : '') + D.map(function (d, i) {
        var place = d.title || (d.items[0] && (d.items[0].place || d.items[0].title)) || '';
        return secH('Day ' + (i + 1) + (place ? '<span> · ' + e(place) + '</span>' : '')) + (d.coverDocumentId ? '<img class="tp-daycov" loading="lazy" src="' + photoUrl(d.coverDocumentId, 1400) + '" alt="">' : '') +
          (d.items.length ? d.items.map(function (it, j) { var img = itemImg(it), ds = String(it.description || ''); return '<article class="tp-item tp-item2' + (img ? '' : ' tp-item-txt') + '"><div class="tp-ib"><h3>' + e(it.title || it.place || '') + '</h3>' + (it.time ? '<div class="mu lv-small">' + e(it.time) + '</div>' : '') + (ds ? '<p class="tp-clamp">' + e(ds.replace(/\s+/g, ' ')) + '</p>' : '') + '<p><button type="button" class="tp-more" onclick="lvTpDet(' + i + ',' + j + ')">View details</button></p></div>' +
            (img ? '<img loading="lazy" src="' + e(img) + '" alt="' + e(it.title || '') + '">' : '') + '</article>'; }).join('') : '<p class="mu">Free time to explore.</p>');
      }).join('');
    } else if (TP.tab === 'Overview') {
      body = secH('Overview') + (ovHtml || (b.videos || []).length ? '<div class="tp-ov">' + ovHtml + vidHtml(b.videos) + '</div>' : '<p class="mu">No overview written yet.</p>') + secH('At a glance') + '<ol class="tp-glance">' + D.map(function (d, i) { return '<li><b>Day ' + (i + 1) + '</b> ' + e(d.title || (d.items[0] && (d.items[0].place || d.items[0].title)) || '') + '</li>'; }).join('') + '</ol>';
    } else {
      var rows = []; D.forEach(function (d, i) { d.items.forEach(function (it) { if (it.price) rows.push('<tr><td>Day ' + (i + 1) + '</td><td>' + e(it.title || '') + '</td><td>' + e(it.supplier || '') + '</td><td style="text-align:right">' + tpMoney(priceOf(it.price)) + '</td></tr>'); }); });
      body = secH('Pricing') + (rows.length ? '<div class="cd"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Day</th><th>Item</th><th>Supplier</th><th style="text-align:right">Price</th></tr></thead><tbody>' + rows.join('') + '<tr><td colspan="3"><b>Total</b></td><td style="text-align:right"><b>' + tpMoney(total) + '</b></td></tr></tbody></table></div></div>' : '<p class="mu">No prices have been added to this template.</p>');
    }
    var det = '';
    if (TP.det) { var dd = D[TP.det[0]], it2 = dd && dd.items[TP.det[1]]; if (it2) { var im = itemImg(it2, 1400);
      det = '<div class="tp-drawer-back" onclick="lvTpDet()"></div><aside class="tp-drawer" role="dialog" aria-label="' + e(it2.title || '') + '"><header><h2>' + e(it2.title || it2.place || '') + '</h2><button class="ib" aria-label="Close" onclick="lvTpDet()">' + ic('x', 16) + '</button></header>' +
        (im ? '<img src="' + e(im) + '" alt="">' : '') + '<div class="tp-dbody"><div class="mu lv-small">Day ' + (TP.det[0] + 1) + ' · ' + e(typeLabel(it2.type)) + (it2.time ? ' · ' + e(it2.time) : '') + (it2.place ? ' · ' + e(it2.place) : '') + '</div><h3>Details</h3>' +
        String(it2.description || 'No details yet.').split(/\n\s*\n|\n/).map(function (p) { return '<p>' + e(p) + '</p>'; }).join('') + (it2.supplier ? '<p class="mu">Supplier: ' + e(it2.supplier) + '</p>' : '') + '</div></aside>'; } }
    return '<div class="tp">' + top + hero + info + '<div class="tp-body">' + body + '</div></div>' + det + '</div>';
  }
  Pg.lvtpl = tplPage; Pg.lvtprev = tplPreview; try { ALIAS.lvtprev = 'libit'; } catch (x) { }
  // open the Overview first, like Tern
  var openTpl = W.lvItOpen; W.lvItOpen = function (id) { openTpl(id); var iv = setInterval(function () { if (!TPL || TPL.id !== id) return clearInterval(iv); if (TPL.t) { clearInterval(iv); if (!TPL.__tabSet) { TPL.__tabSet = 1; TPL.tab = 'Overview'; draw(); } } }, 60); setTimeout(function () { clearInterval(iv); }, 15000); };
  W.itView = function (id) { W.lvItOpen(id); var iv = setInterval(function () { if (TPL && TPL.id === id && TPL.t) { clearInterval(iv); W.lvTplPreview(); } }, 80); setTimeout(function () { clearInterval(iv); }, 15000); };


  /* ============================================================ 1.11.0: darker navy theme, per-advisor numbers, accounting like Tern, bookings with history */
  var LSK = { mode: 'lvTheme', bg: 'lvBg' };
  function lsGet(k) { try { return localStorage.getItem(k); } catch (x) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (x) { } }
  var THEME = { mode: lsGet(LSK.mode) || 'navy', bg: lsGet(LSK.bg) || 'porcelain' };
  function applyTheme() { var h = document.documentElement; ['lv-navy', 'lv-light', 'lv-bg-porcelain', 'lv-bg-white', 'lv-bg-ivory', 'lv-bg-mist'].forEach(function (c) { h.classList.remove(c); });
    h.classList.add('lv-' + (THEME.mode === 'light' ? 'light' : 'navy')); h.classList.add('lv-bg-' + (['porcelain', 'white', 'ivory', 'mist'].indexOf(THEME.bg) >= 0 ? THEME.bg : 'porcelain')); }
  applyTheme();
  function lvAppearance() {
    var modes = [['navy', 'Navy', 'Dark navy top bar (recommended)', ['#0B1F3A', '#0B1F3A', '#F3F5F8']], ['light', 'Light', 'White top bar, navy buttons', ['#FFFFFF', '#0B1F3A', '#F3F5F8']]];
    var bgs = [['porcelain', 'Porcelain', 'Soft grey', '#F3F5F8'], ['white', 'White', 'Plain white', '#FFFFFF'], ['ivory', 'Ivory', 'Warm off-white', '#F8F6F1'], ['mist', 'Mist', 'Cool grey-blue', '#E9EDF2']];
    var tile = function (k, cur, x, sw) { return '<button type="button" class="lv-theme' + (cur === x[0] ? ' on' : '') + '" aria-pressed="' + (cur === x[0]) + '" onclick="lvTheme(\'' + k + '\',\'' + x[0] + '\')"><span class="sw">' + sw.map(function (c) { return '<i style="background:' + c + '"></i>'; }).join('') + '</span><b>' + x[1] + '</b><span>' + x[2] + '</span></button>'; };
    return '<section class="cd lv-card lv-mail"><h2 class="lv-h2">Colours</h2><div class="lv-themes">' + modes.map(function (x) { return tile('mode', THEME.mode, x, x[3]); }).join('') + '</div>' +
      '<h2 class="lv-h2">Background</h2><div class="lv-themes">' + bgs.map(function (x) { return tile('bg', THEME.bg, x, [x[3], x[3], '#0B1F3A']); }).join('') + '</div><p class="lv-small mu">Saved in this browser. Each person can choose their own.</p></section>'; }
  W.lvTheme = function (k, v) { THEME[k] = v; lsSet(LSK[k], v); applyTheme(); draw(); };

  /* ---- Itineraries: clicking one opens the full itinerary (overview first), like Tern; Edit opens the template page ---- */
  W.lvTpEdit = function () { if (TPL && TPL.t) { S.pg = 'lvtpl'; TPL.tab = 'Itinerary'; draw(); } };

  /* ---- Owner dashboard: numbers per advisor ---- */
  function advisorsCard() { if (S.pg !== 'dashboard' || me().role !== 'owner') return; var m = document.getElementById('m'); if (!m) return;
    var st = load('advs', '/dashboard/advisors', 60000); var box = document.getElementById('lvAdv');
    var html = view(st, function (d) { var t = d.totals || {};
      return '<header style="display:flex;justify-content:space-between;align-items:center;padding:14px 18px;border-bottom:1px solid var(--d-line)"><h2 style="margin:0;font-size:15px">Advisors</h2><span class="mu lv-small">Visible to owners only</span></header><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Advisor</th><th class="lv-num">Active trips</th><th class="lv-num">Bookings</th><th class="lv-num">Total sold</th><th class="lv-num">Client balance</th><th class="lv-num" title="Commission expected on their bookings: the agency\'s revenue">Revenue</th><th class="lv-num">Commission received</th><th class="lv-num" title="What the agency still owes the advisor">Advisor payout</th></tr></thead><tbody>' +
        (d.items || []).map(function (x) { return '<tr><td><b>' + e(x.name) + '</b></td><td class="lv-num">' + x.activeTrips + '</td><td class="lv-num">' + x.bookings + '</td><td class="lv-num">' + tpMoney(x.totalSold) + '</td><td class="lv-num">' + tpMoney(x.balance) + '</td><td class="lv-num">' + tpMoney(x.revenue) + '</td><td class="lv-num">' + tpMoney(x.received) + '</td><td class="lv-num">' + tpMoney(x.payout || 0) + '</td></tr>'; }).join('') +
        '<tr><td><b>All advisors</b></td><td class="lv-num"><b>' + (t.activeTrips || 0) + '</b></td><td class="lv-num"><b>' + (t.bookings || 0) + '</b></td><td class="lv-num"><b>' + tpMoney(t.totalSold) + '</b></td><td class="lv-num"><b>' + tpMoney(t.balance) + '</b></td><td class="lv-num"><b>' + tpMoney(t.revenue) + '</b></td><td class="lv-num"><b>' + tpMoney(t.received) + '</b></td><td class="lv-num"><b>' + tpMoney(t.payout || 0) + '</b></td></tr></tbody></table></div><p class="mu lv-small" style="padding:10px 18px;margin:0">Advisor payout = ' + (d.advisorSharePct != null ? Number(d.advisorSharePct) : 50) + '% of the commission received, less what was already paid. Change it in Settings › Business Settings.</p>'; });
    if (!box) { box = document.createElement('section'); box.id = 'lvAdv'; box.className = 'cd lv-card'; box.style.marginTop = '16px'; box.style.padding = '0'; var host = m.querySelector('.lv-page') || m; host.appendChild(box); }
    if (box.__h !== html) { box.innerHTML = html; box.__h = html; } }

  /* ---- Back office › Bookings: everybody's bookings, edit, and the history of every change ---- */
  var BK = { q: '', status: '', agent: '', page: 1, filters: false };
  function bkPath() { return '/bookings?perPage=50&page=' + BK.page + (BK.status ? '&status=' + BK.status : '') + (BK.q ? '&q=' + encodeURIComponent(BK.q) : ''); }
  function bookingsPage() {
    var st = load('lvbk', bkPath(), 30000), staff = load('lvstaff', '/contacts/staff-options', 300000), manage = can('bookings.manage');
    var right = '<button class="btn o" onclick="lvBkFilters()">Filter</button><button class="btn o" onclick="lvBkExport()">Export</button>' + (manage && typeof W.bkEdit === 'function' ? '<button class="btn" onclick="bkEdit(\'\')">+ Booking</button>' : '');
    var filters = BK.filters ? '<div class="lv-filters"><div><label for="bkq">Search</label><input id="bkq" type="search" value="' + e(BK.q) + '" placeholder="Supplier, trip, conf #" onchange="lvBkSet(\'q\',this.value)"></div>' +
      '<div><label for="bks">Status</label><select id="bks" onchange="lvBkSet(\'status\',this.value)">' + [['', 'All'], ['pending', 'Pending'], ['confirmed', 'Confirmed'], ['cancelled', 'Cancelled']].map(function (o) { return '<option value="' + o[0] + '"' + (BK.status === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></div>' +
      '<div><label for="bka">Advisor</label><select id="bka" onchange="lvBkSet(\'agent\',this.value)"><option value="">All advisors</option>' + ((staff.data && staff.data.items) || []).map(function (u) { return '<option value="' + u.id + '"' + (String(BK.agent) === String(u.id) ? ' selected' : '') + '>' + e(u.fullName) + '</option>'; }).join('') + '</select></div>' +
      '<button class="btn o s" onclick="lvBkReset()">Reset</button></div>' : '';
    return hd('Bookings', right, 'Every advisor’s bookings. Each change is recorded with who made it and when.') + filters + view(st, function (d) {
      var items = (d.items || []).filter(function (b) { return !BK.agent || String(b.agentId) === String(BK.agent); });
      if (!items.length) return emp('doc', 'No bookings found', BK.q || BK.status || BK.agent ? 'Try a different filter.' : 'Bookings appear here when you import a Viking statement or add one.');
      var pages = Math.max(1, Math.ceil((d.total || items.length) / 50));
      return '<div class="cd lv-card" style="padding:0"><div class="tw" style="overflow-x:auto"><table class="t2 lv-wrap" data-nopaging><thead><tr><th>Supplier</th><th style="min-width:160px">Trip / client</th><th>Start date</th><th>Conf #</th><th class="lv-num">Amount</th><th class="lv-num">Est. commission</th><th>Advisor</th><th>Status</th><th>Last change</th><th><span class="lv-vh">Actions</span></th></tr></thead><tbody>' +
        items.map(function (b) { return '<tr><td>' + e(b.supplierName || '—') + '</td><td>' + e(b.tripName || '') + '</td><td class="lv-nw">' + fdate(b.startDate) + '</td><td class="lv-nw">' + e(b.confirmationNumber || '—') + '</td><td class="lv-num">' + tpMoney(b.amount) + '</td><td class="lv-num">' + tpMoney(b.commissionExpected) + '</td><td class="lv-nw">' + e(b.agentName || '—') + '</td><td class="lv-nw">' + pill(b.status === 'confirmed' ? 'Confirmed' : b.status === 'cancelled' ? 'Cancelled' : 'Pending', b.status === 'confirmed' ? 'ok' : b.status === 'cancelled' ? 'bad' : 'warn') + '</td>' +
          '<td class="lv-small lv-nw">' + (b.lastChange ? e(b.lastChange.by) + '<br><span class="mu">' + e(stamp(b.lastChange.at)) + '</span>' : '<span class="mu">' + e(stamp(b.updatedAt)) + '</span>') + '</td>' +
          '<td class="lv-nw"><div class="lv-rowact">' + (manage && b.status !== 'cancelled' ? '<button class="btn o s" onclick="lvBkEditDb(' + b.id + ')">Edit</button>' : '') + '<button class="btn o s" onclick="lvBkHist(' + b.id + ')">History</button></div></td></tr>'; }).join('') + '</tbody></table></div></div>' +
        (pages > 1 ? '<div class="lv-pgn"><span class="mu">Page ' + BK.page + ' of ' + pages + '</span><div class="row"><button class="btn o s" ' + (BK.page <= 1 ? 'disabled' : '') + ' onclick="lvBkPage(-1)">←</button><button class="btn o s" ' + (BK.page >= pages ? 'disabled' : '') + ' onclick="lvBkPage(1)">→</button></div></div>' : ''); }); }
  function stamp(at) { if (!at) return ''; var d = new Date(String(at).replace(' ', 'T') + (String(at).length <= 19 ? 'Z' : '')); return isNaN(d) ? String(at) : d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }); }
  W.lvBkFilters = function () { BK.filters = !BK.filters; draw(); };
  W.lvBkSet = function (k, v) { BK[k] = v; BK.page = 1; drop('lvbk'); draw(); };
  W.lvBkReset = function () { BK.q = ''; BK.status = ''; BK.agent = ''; BK.page = 1; drop('lvbk'); draw(); };
  W.lvBkPage = function (d) { BK.page = Math.max(1, BK.page + d); drop('lvbk'); draw(); };
  W.lvBkExport = function () { var d = (store.lvbk || {}).data; if (!d) return; var rows = [['Supplier', 'Trip', 'Start date', 'Conf #', 'Amount', 'Est. commission', 'Advisor', 'Status', 'Last change']].concat((d.items || []).map(function (b) { return [b.supplierName, b.tripName, b.startDate, b.confirmationNumber, b.amount, b.commissionExpected, b.agentName, b.status, b.lastChange ? b.lastChange.by + ' ' + b.lastChange.at : b.updatedAt]; }));
    var csv = rows.map(function (r) { return r.map(function (c) { c = c == null ? '' : String(c); return /[",\n]/.test(c) ? '"' + c.replace(/"/g, '""') + '"' : c; }).join(','); }).join('\n'); var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = 'lti-bookings.csv'; document.body.appendChild(a); a.click(); a.remove(); };
  W.lvBkEditDb = function (id) { var staff = ((store.lvstaff || {}).data || {}).items || [];
    // 1.11.33: opened from a trip's Bookings list the staff list may not be loaded yet; load it first so the advisor is never cleared on save
    if (!staff.length && !W.__lvBkStaffTry) { W.__lvBkStaffTry = 1; return api('GET', '/contacts/staff-options').then(function (r) { store.lvstaff = { path: '/contacts/staff-options', data: r, at: Date.now() }; W.__lvBkStaffTry = 0; W.lvBkEditDb(id); }, function () { W.__lvBkStaffTry = 0; W.lvBkEditDb(id); }); }
    api('GET', '/bookings/' + id).then(function (r) { var b = r.booking;
      dlg('Edit booking ' + (b.confirmationNumber || b.reference), '<div class="lv-2col"><div><label for="be1">Status</label><select id="be1"><option value="pending"' + (b.status === 'pending' ? ' selected' : '') + '>Pending</option><option value="confirmed"' + (b.status === 'confirmed' ? ' selected' : '') + '>Confirmed</option><option value="cancelled"' + (b.status === 'cancelled' ? ' selected' : '') + '>Cancelled</option></select>' + (me().role === 'owner' && b.status !== 'cancelled' ? '<button class="lnk lv-small" type="button" onclick="lvVoidBooking(' + id + ')">Void booking (test or duplicate)…</button>' : '') + '</div>' + fld('be2', 'Confirmation #', b.confirmationNumber || '', 'maxlength="60"') + '</div>' +
        '<div class="lv-2col">' + fld('be3', 'Start date', b.startDate || '', 'type="date"') + fld('be4', 'End date', b.endDate || '', 'type="date"') + '</div><div class="lv-2col">' + fld('be5', 'Amount', b.amount, 'type="number" min="0" step="0.01"') + fld('be6', 'Est. commission', b.commissionExpected, 'type="number" min="0" step="0.01"') + '</div>' +
        (b.advisorSharePct != null ? '<p class="lv-small mu" style="margin:6px 0 10px">Commission split: <b>' + e(b.agentName || 'Advisor') + ' ' + e(b.advisorSharePct) + '% · ' + e(money2(b.advisorShareAmount, 'USD')) + '</b> / agency ' + e(100 - b.advisorSharePct) + '% · ' + e(money2(b.agencyShareAmount, 'USD')) + '.</p>' + fld('be11', 'Advisor share for this booking (%)', b.advisorSharePct, 'type="number" min="0" max="100" step="1"') + '<p class="lv-small mu" style="margin:-4px 0 10px">Changes the split for this booking only. The agency default is in your profile menu (your initials, top right) › Business Settings › Advisor payout. <a href="#" onclick="lvAdvShares();return false">Set default share per advisor</a></p>' : '') +
        (b.paid != null ? '<p class="lv-small mu" style="margin:-4px 0 10px">Paid: <b>' + e(money2(b.paid, b.currency || 'USD')) + '</b> · Balance due: <b>' + e(money2(b.balanceDue, b.currency || 'USD')) + '</b>' + (Number(b.paid) > 0 && Number(b.balanceDue) <= 0.005 ? ' · <b class="lv-up">Fully paid</b>' : '') + (b.paidSource === 'payments' ? ' (client payments recorded on this booking, including the $50 initial payment)' : b.paidSource === 'statement' ? ' (from the Viking statement)' : b.paidSource === 'statement + payments' ? ' (Viking statement + client payments recorded since)' : '') + '</p>' : '') +
        '<div class="lv-2col">' + fld('be9', 'Expected commission date', b.expectedCommissionDate || '', 'type="date"') + fld('be10', 'Booking date', b.bookedOn || '', 'type="date"') + '</div>' +
        '<div class="lv-2col">' + fld('be12', 'Final payment due', b.finalPaymentDate || '', 'type="date"') + '<p class="lv-small mu" style="align-self:end">Used for the 30-, 14- and 7-day final payment emails when there is no statement. After changing it, press Schedule again on the trip.</p></div>' + /* 1.11.55 */
        (function () { var x = b.extras || {}, cs = x.creditSrc || {}, cd = x.credits || {}, NF = 'Not found in the uploaded PDFs';
          // 1.11.45: where each value came from, next to the field; fields the PDFs did not have are highlighted
          var sx = function (k, more) { var t = cs[k] ? (cs[k] === NF ? NF : 'From: ' + cs[k]) : ''; t = [t, more].filter(Boolean).join('. '); return t ? '<em class="lv-small mu" style="display:block;margin-top:2px">' + e(t) + '</em>' : ''; };
          var fx = function (id, label, v, attrs, k, more) { return '<div' + (cs[k] === NF ? ' class="lv-nf"' : '') + '>' + fld(id, label, v, attrs) + sx(k, more) + '</div>'; };
          var ccy0 = b.currency || 'USD', sbMore = cd.sbcRemaining != null ? 'Applied ' + money2(cd.sbcApplied || 0, ccy0) + ', remaining ' + money2(cd.sbcRemaining, ccy0) + (cd.statusAsOf ? ' (as of ' + fmtIso(cd.statusAsOf) + ')' : '') : '';
          var prMore = cd.promo && cd.promo.description ? cd.promo.code + ': ' + cd.promo.description : '';
          var tmMore = (cd.tripMateGuests || []).filter(function (g) { return g.status; }).map(function (g) { return g.name.replace(/^(MR|MRS|MS|MISS|DR)\.?\s+/i, '') + ': ' + g.status; }).join(' · ');
          return '<fieldset class="lv-bkx" style="border:1px solid #dde3ec;border-radius:8px;padding:8px 12px;margin:6px 0 10px"><legend class="lv-small"><b>Protection, discounts and credits</b></legend>' +
          '<div class="lv-2col"><div' + (cs.tripMate === NF ? ' class="lv-nf"' : '') + '><label for="be12">Viking travel protection (TripMate)</label><select id="be12">' + [['', 'Not on the statement / not decided'], ['bought', 'Bought: Viking TripMate'], ['declined', 'Declined']].map(function (o) { return '<option value="' + o[0] + '"' + ((x.tripMate || '') === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>' + sx('tripMate', tmMore) + '</div>' + fx('be13', 'eCheck/ACH discount (%)', x.achPct == null ? '' : x.achPct, 'type="number" min="0" max="10" step="0.1"', 'achPct') + '</div>' +
          '<div class="lv-2col">' + fx('be14', 'Viking shipboard credit', x.sbcViking == null ? '' : x.sbcViking, 'type="number" min="0" step="0.01"', 'sbcViking', sbMore) + fx('be15', 'Viking promotion code', x.sbcCode || '', 'maxlength="40"', 'sbcCode', prMore) + '</div>' +
          '<div class="lv-2col">' + fx('be16', 'LTI shipboard credit', x.sbcLti == null ? '' : x.sbcLti, 'type="number" min="0" step="0.01"', 'sbcLti') + fx('be17', 'New onboard booking credit', x.sbcOnboard == null ? '' : x.sbcOnboard, 'type="number" min="0" step="0.01"', 'sbcOnboard') + '</div>' +
          '<div class="lv-2col">' + fx('be19', 'LTI FCV (Luxury Travel Institute Feature Cruise Venture)', x.sbcFcv == null ? '' : x.sbcFcv, 'type="number" min="0" step="0.01"', 'sbcFcv') + fx('be20', 'Silver beverage package and gratuities', x.sbcSilver == null ? '' : x.sbcSilver, 'type="number" min="0" step="0.01"', 'sbcSilver') + '</div>' +
          '<label class="lv-small"><input type="checkbox" id="be18"' + (x.emailAll !== false ? ' checked' : '') + '> Automation emails go to every traveller with an email (not just the primary)</label>' +
          (x.total != null ? '<p class="lv-small mu" style="margin:6px 0 0">Grand total (statement): <b>' + e(money2(x.total, b.currency || 'USD')) + '</b></p>' : '') + '</fieldset>'; })() +
        '<label for="be7">Advisor</label><select id="be7"><option value="">—</option>' + staff.map(function (u) { return '<option value="' + u.id + '"' + (b.agentId === u.id ? ' selected' : '') + '>' + e(u.fullName) + '</option>'; }).join('') + '</select><label for="be8">Notes</label><textarea id="be8" rows="3">' + e(b.notes || '') + '</textarea><div class="err" id="beErr" role="alert"></div>', 'Save changes', function () {
          // 1.11.45: Cancelled from the status list cancels the booking first (commission and history follow), then the other fields are saved
          var wantCancel = val2('be1') === 'cancelled' && b.status !== 'cancelled';
          return (wantCancel ? api('POST', '/bookings/' + id + '/cancel', { reason: 'Cancelled in Edit booking' }) : Promise.resolve()).then(function () { return api('PUT', '/bookings/' + id, { status: val2('be1') === 'cancelled' ? undefined : val2('be1'), confirmationNumber: val2('be2'), startDate: val2('be3') || null, endDate: val2('be4') || null, amount: val2('be5'), commissionExpected: val2('be6'), agentId: val2('be7') ? Number(val2('be7')) : null, expectedCommissionDate: val2('be9') || null, bookedOn: (val2('be10') || null) !== (b.bookedOn || null) ? (val2('be10') || null) : undefined, finalPaymentDate: document.getElementById('be12') && (val2('be12') || null) !== (b.finalPaymentDate || null) ? (val2('be12') || null) : undefined, advisorSharePct: document.getElementById('be11') && Number(val2('be11')) !== Number(b.advisorSharePct) ? (val2('be11') === '' ? null : Number(val2('be11'))) : undefined, notes: (document.getElementById('be8') || {}).value || '', extras: { tripMate: val2('be12') || null, achPct: val2('be13') || null, sbcViking: val2('be14') || null, sbcSilver: val2('be20') || null, sbcCode: val2('be15') || '', sbcLti: val2('be16') || null, sbcOnboard: val2('be17') || null, sbcFcv: val2('be19') || null, emailAll: !!(document.getElementById('be18') || {}).checked }, version: wantCancel ? undefined : b.version }); })
            .then(function () { cl(); toast('Booking saved. The change is in its history.'); drop('lvbk', 'advs'); draw(); }, function (x) { showErr('beErr', x); }); }); }, function (x) { toast(errText(x)); }); };
  W.lvBkHist = function (id) { api('GET', '/bookings/' + id + '/changes').then(function (r) {
      var ch = (r.changes || []).map(function (c) { return '<li><b>' + e(c.field) + '</b>: ' + e(c.from) + ' → <b>' + e(c.to) + '</b><small>' + e(c.by) + ' · ' + e(stamp(c.at)) + '</small></li>'; }).join('');
      dlgW('History · ' + (r.reference || ''), (ch ? '<ul class="lv-hist" style="list-style:none;padding:0;margin:0">' + ch + '</ul>' : '<p class="mu">No field changes recorded yet. Changes are recorded from version 1.11.0 on.</p>') + '<p class="lv-small mu" style="margin-top:12px">Created ' + e(stamp(r.createdAt)) + ' · last updated ' + e(stamp(r.updatedAt)) + '</p>', null, null, 620); }, function (x) { toast(errText(x)); }); };

  /* ---- Back office › Commission, laid out like Tern: tabs, a Filters side panel per tab, and side-panel forms ---- */
  var AC = { tab: 'Statements', filters: false, F: {} };
  var AC_TABS = ['Statements', 'Unclaimed', 'Payouts', 'Ready to pay', 'Payout statements'];
  var KIND_LABELS = { bonus: 'Bonus', commission: 'Commission', credit: 'Credit', fee: 'Fee', group: 'Group', override: 'Override', recall: 'Recall', tax: 'Tax', tc_credit: 'TC Credit', coop: 'Co-Op', other: 'Other' };
  var PAY_TYPES = [['ach', 'ACH'], ['wire', 'Wire Transfer'], ['check', 'Check'], ['mobile', 'Mobile Payment'], ['credit_card', 'Credit Card'], ['cash', 'Cash'], ['other', 'Other']];
  var AC_CCY = [['USD', 'United States Dollar (USD)'], ['CAD', 'Canadian Dollar (CAD)'], ['EUR', 'Euro (EUR)'], ['GBP', 'British Pound (GBP)'], ['AUD', 'Australian Dollar (AUD)']];
  var PILL_K = { 'Claimed': 'ok', 'Paid': 'ok', 'Approved': 'ok', 'Match available': 'info', 'Ready': 'info', 'Open': 'info', 'Unmatched': 'warn', 'On hold': 'warn', 'Closed': '' };
  function acPill(t) { return pill(t, PILL_K[t] || ''); }
  function acF() { var f = AC.F[AC.tab]; if (!f) { f = AC.F[AC.tab] = {}; if (AC.tab === 'Unclaimed') f.claim = { match: 1, unmatched: 1, claimed: 1 }; } return f; }
  function acPath() {
    if (AC.tab === 'Statements') return '/accounting/statements';
    if (AC.tab === 'Unclaimed') return '/accounting/unclaimed?claim=all';
    if (AC.tab === 'Payouts') return '/accounting/payouts';
    if (AC.tab === 'Ready to pay') return '/accounting/ready';
    return '/accounting/payout-statements'; }
  var has = function (hay, needle) { return !needle || String(hay || '').toLowerCase().indexOf(String(needle).toLowerCase().trim()) !== -1; };
  var inRange = function (d, a, b) { d = String(d || '').slice(0, 10); if (!a && !b) return true; if (!d) return false; return (!a || d >= a) && (!b || d <= b); };
  var anyOn = function (o) { return o && Object.keys(o).some(function (k) { return o[k]; }); };
  /* Filters run in the browser on the loaded list, so every field in Tern's panel works the same way here. */
  function acFilter(items) { var f = acF();
    return items.filter(function (x) {
      if (AC.tab === 'Statements') return has(x.name, f.name) && has((x.supplierName || '') + ' ' + (x.sender || ''), f.from) && (f.min === undefined || f.min === '' || Number(x.amount) >= Number(f.min)) && (f.max === undefined || f.max === '' || Number(x.amount) <= Number(f.max)) &&
        (!anyOn(f.status) || f.status[x.status]) && (!anyOn(f.rec) || f.rec[x.reconciled ? 'yes' : 'no']) && inRange(x.receivedOn, f.d1, f.d2);
      if (AC.tab === 'Unclaimed') { var b = x.booking || {}, cs = x.status === 'claimed' ? 'claimed' : x.booking ? 'match' : 'unmatched';
        return (!anyOn(f.claim) ? false : !!f.claim[cs]) && (!f.st || String(x.statementId) === String(f.st)) && inRange(x.receivedOn, f.d1, f.d2) && has(b.supplierName, f.sup) && has(b.agentName, f.agent) &&
          has(x.clientName, f.client) && has(x.bookingName || b.tripName, f.bname) && has(x.confirmationNumber, f.conf) && inRange(x.startDate || b.startDate, f.s1, f.s2) && inRange(b.bookedOn, f.b1, f.b2); }
      if (AC.tab === 'Payouts') return (!anyOn(f.status) || f.status[x.status]) && (!anyOn(f.type) || f.type[x.type]) && has(x.payableTo, f.pto) && has(x.supplier, f.sup) && has(x.client, f.client) &&
        inRange(x.datePaid, f.p1, f.p2) && inRange(x.dateReady, f.r1, f.r2) && has(x.confirmationNumber, f.conf);
      if (AC.tab === 'Ready to pay') return has(x.payableTo, f.pto);
      return has(x.payableTo, f.pto) && has(x.name, f.name) && inRange(x.paidOn, f.p1, f.p2); }); }
  function acCount() { var f = AC.F[AC.tab] || {}, n = 0; Object.keys(f).forEach(function (k) { var v = f[k]; if (v && typeof v === 'object') { if (AC.tab === 'Unclaimed' && k === 'claim') { if (!(v.match && v.unmatched && v.claimed)) n++; } else if (anyOn(v)) n++; } else if (v !== undefined && v !== '') n++; }); return n; }

  /* The Filters panel (Tern: right-hand panel with Reset and ×). */
  function acFilterPanel() { var f = acF(), id = 0;
    var txt = function (k, label) { var i = 'acf' + (++id); return '<div class="lv-fgrp"><label for="' + i + '">' + label + '</label><input id="' + i + '" type="search" value="' + e(f[k] || '') + '" oninput="lvAcF(\'' + k + '\',this.value)"></div>'; };
    var rng = function (k1, k2, label, type) { var i = 'acf' + (++id); return '<div class="lv-fgrp"><span class="lv-flab" id="' + i + '">' + label + '</span><div class="lv-frng" role="group" aria-labelledby="' + i + '"><input type="' + (type || 'date') + '" aria-label="' + label + ' from" value="' + e(f[k1] || '') + '"' + (type === 'number' ? ' placeholder="Min" step="0.01"' : '') + ' onchange="lvAcF(\'' + k1 + '\',this.value)"><span aria-hidden="true">–</span><input type="' + (type || 'date') + '" aria-label="' + label + ' to" value="' + e(f[k2] || '') + '"' + (type === 'number' ? ' placeholder="Max" step="0.01"' : '') + ' onchange="lvAcF(\'' + k2 + '\',this.value)"></div></div>'; };
    var chk = function (k, label, opts) { var o = f[k] || {}; return '<fieldset class="lv-fgrp"><legend>' + label + '</legend>' + opts.map(function (p) { return '<label class="lv-chk"><input type="checkbox"' + (o[p[0]] ? ' checked' : '') + ' onchange="lvAcFC(\'' + k + '\',\'' + p[0] + '\',this.checked)"> ' + p[1] + '</label>'; }).join('') + '</fieldset>'; };
    var body = '';
    if (AC.tab === 'Statements') body = txt('name', 'Statement name') + txt('from', 'From') + rng('min', 'max', 'Amount', 'number') + chk('status', 'Status', [['open', 'Open'], ['closed', 'Closed'], ['approved', 'Approved']]) + chk('rec', 'Fully reconciled', [['yes', 'True'], ['no', 'False']]) + rng('d1', 'd2', 'Date received');
    else if (AC.tab === 'Unclaimed') { var sts = ((store.accSt || {}).data || {}).items || [];
      body = chk('claim', 'Claim status', [['match', 'Match available'], ['unmatched', 'Unmatched'], ['claimed', 'Claimed']]) + '<div class="lv-fgrp"><label for="acfst">Statement</label><select id="acfst" onchange="lvAcF(\'st\',this.value)"><option value="">Any statement</option>' + sts.map(function (s) { return '<option value="' + s.id + '"' + (String(f.st) === String(s.id) ? ' selected' : '') + '>' + e(s.name) + '</option>'; }).join('') + '</select></div>' +
        rng('d1', 'd2', 'Date received') + txt('sup', 'Supplier') + txt('agent', 'Agent') + txt('client', 'Client') + txt('bname', 'Booking name') + txt('conf', 'Confirmation #') + rng('s1', 's2', 'Start date') + rng('b1', 'b2', 'Booking date'); }
    else if (AC.tab === 'Payouts') body = chk('status', 'Status', [['ready', 'Ready'], ['on_hold', 'On hold'], ['paid', 'Paid']]) + chk('type', 'Type', Object.keys(KIND_LABELS).map(function (k) { return [k, KIND_LABELS[k]]; })) + txt('pto', 'Payable to') + txt('sup', 'Supplier') + txt('client', 'Client') + rng('p1', 'p2', 'Date paid') + rng('r1', 'r2', 'Date ready') + txt('conf', 'Confirmation #');
    else if (AC.tab === 'Ready to pay') body = txt('pto', 'Payable to');
    else body = txt('pto', 'Payable to') + txt('name', 'Statement name') + rng('p1', 'p2', 'Date paid');
    return '<aside class="lv-fpanel" aria-label="Filters"><div class="lv-fhead"><h2>Filters</h2><button class="lnk" onclick="lvAcReset()">Reset</button><button class="ic-btn" aria-label="Close filters" onclick="lvAcFilters()">×</button></div><div class="lv-fbody">' + body + '</div></aside>'; }

  function acList(st, recon) { return view(st, function (d) { var all = d.items || [], items = acFilter(all), filtered = items.length !== all.length;
      var none = function (txt2) { return '<div class="cd lv-card lv-empty-row"><p>' + txt2 + '</p>' + (filtered ? '<button class="btn o s" onclick="lvAcReset()">Clear filters</button>' : '') + '</div>'; };
      var sum = function (k) { return items.reduce(function (a, x) { return a + Number(x[k] || 0); }, 0); };
      if (AC.tab === 'Statements') return items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Statement name</th><th>From</th><th>Type</th><th>Date received</th><th class="lv-num">Amount</th><th class="lv-num">Claimed</th><th>Status</th><th>Reconciled</th></tr></thead><tbody>' +
          items.map(function (x) { var pt = (PAY_TYPES.find(function (p) { return p[0] === x.method; }) || [0, '—'])[1]; return '<tr class="c" tabindex="0" onclick="lvAcSt(' + x.id + ')" onkeydown="if(event.key===\'Enter\')lvAcSt(' + x.id + ')"><td><b>' + e(x.name) + '</b>' + (x.documentId ? ' <span class="lv-small mu" title="File attached">📎</span>' : '') + '</td><td>' + e(x.supplierName || x.sender || '—') + '</td><td>' + pt + '</td><td>' + fdate(x.receivedOn) + '</td><td class="lv-num">' + tpMoney(x.amount) + '</td><td class="lv-num">' + tpMoney(x.claimed) + '</td><td>' + acPill(x.status.charAt(0).toUpperCase() + x.status.slice(1)) + '</td><td>' + (x.reconciled ? '<span class="lv-ok">✓ Fully reconciled</span>' : '<span class="mu">' + x.lines + ' line' + (x.lines === 1 ? '' : 's') + '</span>') + '</td></tr>'; }).join('') + '</tbody></table></div></div>'
        : filtered ? none('No statements match these filters') : '<div class="cd lv-card lv-empty-row"><span class="lv-eicon" aria-hidden="true">' + ic('doc') + '</span><p><b>No statements yet</b></p><p class="mu">Add a supplier or host agency statement to start reconciling.</p></div>';
      if (AC.tab === 'Unclaimed') { var t = d.totals || {};
        return '<div class="lv-acc-totals"><div><b>Totals</b><div class="lv-small mu">' + (d.suggestedAt ? 'Suggested matches calculated ' + fdate(d.suggestedAt) : 'Suggested matches not yet calculated') + (recon ? ' · <button class="lnk" onclick="lvAcRefresh()">Refresh</button>' : '') + '</div></div><div>Unclaimed: <b>' + tpMoney(t.unclaimed) + '</b> · Claimed: <b>' + tpMoney(t.claimed) + '</b></div></div>' + (items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Statement</th><th>Date received</th><th>Supplier</th><th>Agent</th><th>Client</th><th>Booking name</th><th>Conf #</th><th>Start date</th><th class="lv-num">Amount</th><th>Claim status</th><th><span class="lv-vh">Actions</span></th></tr></thead><tbody>' +
          items.map(function (x) { var b = x.booking; return '<tr><td>' + e(x.statementName) + '</td><td>' + fdate(x.receivedOn) + '</td><td>' + e(b ? b.supplierName || '' : '') + '</td><td>' + e(b ? b.agentName || '' : '') + '</td><td>' + e(x.clientName || '') + '</td><td>' + e(x.bookingName || (b ? b.tripName : '') || '') + '</td><td>' + e(x.confirmationNumber || '') + '</td><td>' + fdate(x.startDate || (b && b.startDate)) + '</td><td class="lv-num">' + tpMoney(x.amount) + '</td><td>' + acPill(x.status === 'claimed' ? 'Claimed' : b ? 'Match available' : 'Unmatched') + '</td><td>' + (recon ? (x.status === 'claimed' ? '<button class="btn o s" onclick="lvAcUnclaim(' + x.id + ')">Unclaim</button>' : '<button class="btn o s" onclick="lvAcClaim(' + x.id + ',' + (b ? b.id : 0) + ')">' + (b ? 'Claim match' : 'Claim') + '</button>') : '') + '</td></tr>'; }).join('') + '</tbody></table></div></div>' : none('No unclaimed bookings found')); }
      if (AC.tab === 'Payouts') return '<div class="lv-acc-totals"><b>Total payouts</b><div>Payouts: <b>' + tpMoney(sum('amount')) + '</b> · Retained: <b>' + tpMoney(sum('agencyRetained')) + '</b></div></div>' + (items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Type</th><th>Name</th><th>Payable to</th><th>Supplier</th><th>Client</th><th>Conf #</th><th class="lv-num">Amount</th><th class="lv-num">Retained</th><th>Status</th><th>Date ready</th><th>Date paid</th></tr></thead><tbody>' +
          items.map(function (x) { return '<tr><td>' + e(KIND_LABELS[x.type] || x.type) + '</td><td>' + e(x.name) + (x.note ? '<div class="lv-small mu">' + e(x.note) + '</div>' : '') + '</td><td>' + e(x.payableTo) + '</td><td>' + e(x.supplier || '') + '</td><td>' + e(x.client || '') + '</td><td>' + e(x.confirmationNumber || '') + '</td><td class="lv-num">' + tpMoney(x.amount) + '</td><td class="lv-num">' + tpMoney(x.agencyRetained) + '</td><td>' + acPill({ ready: 'Ready', on_hold: 'On hold', paid: 'Paid' }[x.status] || x.status) + (x.source === 'adjustment' && x.status !== 'paid' && recon ? ' <button class="btn o s" onclick="lvAcHold(' + x.adjustmentId + ',\'' + (x.status === 'on_hold' ? 'ready' : 'on_hold') + '\')">' + (x.status === 'on_hold' ? 'Release' : 'Hold') + '</button>' : '') + '</td><td>' + fdate(x.dateReady) + '</td><td>' + fdate(x.datePaid) + '</td></tr>'; }).join('') + '</tbody></table></div></div>' : none('No payouts found'));
      if (AC.tab === 'Ready to pay') return '<div class="lv-acc-totals"><b>Total due</b><div>Payouts: <b>' + tpMoney(sum('payout')) + '</b> · Retained: <b>' + tpMoney(sum('retained')) + '</b></div></div>' + (items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Payable to</th><th>Lines</th><th class="lv-num">Payout</th><th class="lv-num">Retained</th><th><span class="lv-vh">Actions</span></th></tr></thead><tbody>' +
          items.map(function (x) { return '<tr><td><b>' + e(x.payableTo) + '</b></td><td>' + x.lines + '</td><td class="lv-num">' + tpMoney(x.payout) + '</td><td class="lv-num">' + tpMoney(x.retained) + '</td><td>' + (can('finance.payout') ? '<button class="btn o s" onclick="lvAcPay(' + x.payableToId + ')">Pay</button>' : '') + '</td></tr>'; }).join('') + '</tbody></table></div></div>' : none('Nothing ready to pay'));
      return items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Statement name</th><th>Payable to</th><th>Date paid</th><th class="lv-num">Total</th><th>Lines</th></tr></thead><tbody>' +
          items.map(function (x) { return '<tr><td><b>' + e(x.name) + '</b></td><td>' + e(x.payableTo) + '</td><td>' + fdate(x.paidOn) + '</td><td class="lv-num">' + tpMoney(x.total) + '</td><td class="lv-small">' + x.lines.map(function (l) { return e((KIND_LABELS[l.type] || l.type) + ': ' + l.name + ' ' + tpMoney(l.amount)); }).join('<br>') + '</td></tr>'; }).join('') + '</tbody></table></div></div>'
        : none('No payout statements found'); }); }

  function accountingPage() { if (!can('finance.view')) return hd('Commission') + emp('lock', 'Restricted for your role', 'Your role does not include finance access.');
    load('lvstaff', '/contacts/staff-options', 300000); var st = load('acc', acPath(), 30000), recon = can('finance.reconcile'); if (AC.tab === 'Unclaimed') load('accSt', '/accounting/statements', 60000);
    var n = acCount(), fb = '<button class="btn o' + (n ? ' lv-fon' : '') + '" onclick="lvAcFilters()" aria-expanded="' + (AC.filters ? 'true' : 'false') + '">Filter' + (n ? ' <span class="lv-badge">' + n + '</span>' : '') + '</button>';
    var btns = { 'Statements': '<button class="btn o" onclick="lvAcExport()">Export</button>' + fb + (recon ? '<button class="btn" onclick="lvAcAddSt()">Add statement</button>' : ''),
      'Unclaimed': '<button class="btn o" onclick="lvAcExport()">Export</button>' + fb,
      'Payouts': '<button class="btn o" aria-label="More actions" title="Export payouts" onclick="lvAcExport()">⋯</button>' + fb + (recon ? '<button class="btn" onclick="lvAcAddAdj()">Add adjustment</button>' : ''),
      'Ready to pay': fb + (can('finance.payout') ? '<button class="btn" onclick="lvAcPay()">Pay all</button>' : ''),
      'Payout statements': fb + '<button class="btn" onclick="lvAcExport()">Export</button>' }[AC.tab];
    var tabs = '<nav class="lv-tabs" aria-label="Commission sections">' + AC_TABS.map(function (t) { return '<button class="' + (AC.tab === t ? 'on' : '') + '"' + (AC.tab === t ? ' aria-current="page"' : '') + ' onclick="lvAcTab(\'' + t + '\')">' + t + '</button>'; }).join('') + '</nav>';
    return '<div class="lv-acc' + (AC.filters ? ' lv-acc-f' : '') + '"><div class="lv-acc-main">' + hd('Commission', btns) + tabs + '<div id="lvAcList">' + acList(st, recon) + '</div></div>' + (AC.filters ? acFilterPanel() : '') + '</div>'; }
  function acRedrawList() { var box = document.getElementById('lvAcList'); if (!box) { draw(); return; } box.innerHTML = acList(store.acc || load('acc', acPath(), 30000), can('finance.reconcile'));
    var b = document.querySelector('.lv-acc-main .hd .btn[aria-expanded]'); if (b) { var n = acCount(); b.classList.toggle('lv-fon', !!n); b.innerHTML = 'Filter' + (n ? ' <span class="lv-badge">' + n + '</span>' : ''); } }
  W.lvAcTab = function (t) { AC.tab = t; drop('acc'); draw(); };
  W.lvAcFilters = function () { AC.filters = !AC.filters; draw(); };
  W.lvAcF = function (k, v) { acF()[k] = v; acRedrawList(); };
  W.lvAcFC = function (k, opt, on) { var f = acF(); f[k] = f[k] || {}; f[k][opt] = on ? 1 : 0; acRedrawList(); };
  W.lvAcReset = function () { delete AC.F[AC.tab]; acF(); draw(); };
  W.lvAcRefresh = function () { api('POST', '/accounting/unclaimed/refresh', {}).then(function (r) { toast(r.matches + ' suggested match' + (r.matches === 1 ? '' : 'es')); drop('acc'); draw(); }, function (x) { toast(errText(x)); }); };
  W.lvAcExport = function () { var d = (store.acc || {}).data; if (!d) return; var items = acFilter(d.items || []); if (!items.length) { toast('Nothing to export'); return; }
    var keys = Object.keys(items[0]).filter(function (k) { return typeof items[0][k] !== 'object'; }); var csv = [keys.join(',')].concat(items.map(function (x) { return keys.map(function (k) { var c = x[k] == null ? '' : String(x[k]); return /[",\n]/.test(c) ? '"' + c.replace(/"/g, '""') + '"' : c; }).join(','); })).join('\n');
    var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = 'lti-commission-' + AC.tab.toLowerCase().replace(/\s+/g, '-') + '.csv'; document.body.appendChild(a); a.click(); a.remove(); };

  /* Side panel form (Tern opens Add statement / Add payout adjustment from the right). */
  function sheet(title, html, saveLabel, onSave, footLeft) { var old = document.getElementById('lvSheet'); if (old) old.remove();
    var back = document.activeElement, w = document.createElement('div'); w.id = 'lvSheet'; w.className = 'lv-sheet-wrap';
    w.innerHTML = '<div class="lv-sheet-back" data-close="1"></div><section class="lv-sheet" role="dialog" aria-modal="true" aria-labelledby="lvSheetT"><header><h2 id="lvSheetT">' + e(title) + '</h2><button class="ic-btn" aria-label="Close" data-close="1">×</button></header><div class="lv-sheet-body">' + html + '<div class="err" id="lvSheetErr" role="alert"></div></div><footer><div>' + (footLeft || '') + '</div><div class="row"><button class="btn o" data-close="1">Cancel</button><button class="btn" id="lvSheetSave">' + e(saveLabel) + '</button></div></footer></section>';
    var close = function () { w.remove(); document.removeEventListener('keydown', esc); try { back && back.focus(); } catch (x) { } };
    var esc = function (ev) { if (ev.key === 'Escape') close(); };
    w.addEventListener('click', function (ev) { if (ev.target.getAttribute && ev.target.getAttribute('data-close')) close(); });
    document.addEventListener('keydown', esc); document.body.appendChild(w);
    var sv = w.querySelector('#lvSheetSave'); sv.onclick = function () { var er = w.querySelector('#lvSheetErr'); er.textContent = ''; sv.disabled = true; sv.textContent = 'Saving…';
      Promise.resolve(onSave(close)).then(function () { }, function (x) { er.textContent = typeof x === 'string' ? x : errText(x); }).then(function () { if (document.body.contains(sv)) { sv.disabled = false; sv.textContent = saveLabel; } }); };
    setTimeout(function () { var f = w.querySelector('.lv-sheet-body input:not([type=file]), .lv-sheet-body select'); if (f) f.focus(); }, 30); return w; }
  var segH = function (id, opts, onPick) { return '<div class="seg lv-seg" role="group" aria-label="Statement for" id="' + id + '">' + opts.map(function (o, i) { return '<button type="button" class="' + (i === 0 ? 'on' : '') + '" aria-pressed="' + (i === 0) + '" data-k="' + o[0] + '" onclick="this.parentNode.querySelectorAll(\'button\').forEach(function(b){b.classList.remove(\'on\');b.setAttribute(\'aria-pressed\',\'false\')});this.classList.add(\'on\');this.setAttribute(\'aria-pressed\',\'true\');' + (onPick || '') + '">' + o[1] + '</button>'; }).join('') + '</div>'; };
  var optH = function (opts, sel) { return opts.map(function (o) { return '<option value="' + o[0] + '"' + (o[0] === sel ? ' selected' : '') + '>' + o[1] + '</option>'; }).join(''); };
  W.lvAcKind = function (k) { var s = document.getElementById('asSupW'), n = document.getElementById('asSndW'); if (s) s.hidden = k !== 'single'; if (n) n.hidden = k === 'single'; };
  W.lvAcDrop = function (input) { var f = input.files && input.files[0], z = document.getElementById('asZone'); if (z) z.querySelector('.lv-dz-t').textContent = f ? f.name + ' (' + Math.max(1, Math.round(f.size / 1024)) + ' KB)' : 'Drag and drop a file or'; };
  W.lvAcAddSt = function () { var sup = load('lvsups', '/suppliers?perPage=200', 300000); if (!sup.data && !sup.error) { setTimeout(W.lvAcAddSt, 400); return; } var list = sup.data ? (sup.data.items || sup.data.suppliers || []) : [];
    var w = sheet('Add statement', '<label class="lv-dz" id="asZone" ondragover="event.preventDefault();this.classList.add(\'on\')" ondragleave="this.classList.remove(\'on\')" ondrop="event.preventDefault();this.classList.remove(\'on\');var i=document.getElementById(\'asFile\');i.files=event.dataTransfer.files;lvAcDrop(i)"><span class="lv-dz-t">Drag and drop a file or</span> <span class="btn o s">Choose file</span><input id="asFile" type="file" accept=".pdf,.csv,.xlsx,.xls,.png,.jpg,.jpeg" hidden onchange="lvAcDrop(this)"></label>' +
      segH('asK', [['single', 'Single supplier'], ['multiple', 'Multiple suppliers'], ['host', 'Host agency']], 'lvAcKind(this.getAttribute(\'data-k\'))') +
      fld('as1', 'Statement name', '', 'maxlength="190" placeholder="e.g. Viking October 2026"') + '<div><label for="as3">Type</label><select id="as3">' + optH(PAY_TYPES, 'ach') + '</select></div>' +
      '<div id="asSupW"><label for="as2">Supplier</label><input id="as2" list="asSupL" placeholder="Search suppliers" autocomplete="off"><datalist id="asSupL">' + list.map(function (s) { return '<option value="' + e(s.name) + '">'; }).join('') + '</datalist></div>' +
      '<div id="asSndW" hidden>' + fld('as7', 'Sender', '', 'maxlength="190"') + '</div>' + fld('as4', 'Date received', new Date().toISOString().slice(0, 10), 'type="date"') +
      '<div class="lv-2col"><div><label for="as5">Total amount</label><div class="lv-money"><span aria-hidden="true">$</span><input id="as5" type="number" min="0" step="0.01" inputmode="decimal"></div></div><div><label for="as6">Currency</label><select id="as6">' + optH(AC_CCY, 'USD') + '</select></div></div>' +
      '<p class="lv-small mu">After saving, open the statement to add its lines and claim them against bookings.</p>', 'Save', function (close) {
        var k = (w.querySelector('#asK button.on') || { getAttribute: function () { return 'single'; } }).getAttribute('data-k'), sn = val2('as2').trim(), s = list.find(function (x) { return x.name.toLowerCase() === sn.toLowerCase(); });
        if (!val2('as1').trim()) return Promise.reject('Enter the statement name.');
        if (k === 'single' && sn && !s) return Promise.reject('Choose a supplier from the list.');
        var file = (document.getElementById('asFile') || {}).files, up = Promise.resolve(null);
        if (file && file[0]) { var fd = new FormData(); fd.append('file', file[0], file[0].name); fd.append('category', 'invoices_receipts'); fd.append('visibility', 'internal'); fd.append('title', 'Commission statement · ' + val2('as1').trim()); up = api('POST', '/documents', fd, true).then(function (r) { return (r.document || r).id || null; }); }
        return up.then(function (docId) { return api('POST', '/accounting/statements', { kind: k, name: val2('as1').trim(), supplierId: k === 'single' && s ? s.id : null, method: val2('as3'), receivedOn: val2('as4') || null, amount: val2('as5') || 0, currency: val2('as6') || 'USD', sender: k === 'single' ? '' : val2('as7'), documentId: docId }); })
          .then(function (r) { close(); toast('Statement added'); drop('acc', 'accSt'); draw(); if (r.statement) W.lvAcSt(r.statement.id); }); }); };
  W.lvAcSt = function (id) { api('GET', '/accounting/statements/' + id).then(function (r) { var s = r.statement, recon = can('finance.reconcile');
      var rows = (s.items || []).map(function (l) { var b = l.booking; return '<tr><td>' + e(l.confirmationNumber || '') + '</td><td>' + e(l.clientName || '') + '</td><td class="lv-num">' + tpMoney(l.amount) + '</td><td>' + (b ? e((b.tripName || '') + ' · ' + (b.confirmationNumber || '')) + '<div class="lv-small mu">' + e(b.agentName || '') + ' · expected ' + tpMoney(b.commissionExpected) + '</div>' : '<span class="mu">No match</span>') + '</td><td>' + acPill(l.status === 'claimed' ? 'Claimed' : b ? 'Match available' : 'Unmatched') + '</td><td style="white-space:nowrap">' +
        (recon ? (l.status === 'claimed' ? '<button class="btn o s" onclick="lvAcUnclaim(' + l.id + ')">Unclaim</button>' : '<button class="btn o s" onclick="lvAcClaim(' + l.id + ',' + (b ? b.id : 0) + ')">Claim</button> <button class="btn o s" onclick="lvAcDelLine(' + l.id + ')">Remove</button>') : '') + '</td></tr>'; }).join('');
      var pt = (PAY_TYPES.find(function (p) { return p[0] === s.method; }) || [0, ''])[1];
      dlgW(s.name, '<p class="mu" style="margin-top:0">' + e([s.supplierName || s.sender || '', pt, 'received ' + fdate(s.receivedOn), tpMoney(s.amount) + ' ' + (s.currency || ''), 'claimed ' + tpMoney(s.claimed)].filter(Boolean).join(' · ')) + (s.reconciled ? ' · <span class="lv-ok">✓ Fully reconciled</span>' : '') + (s.documentId ? ' · <a href="/api/documents/' + s.documentId + '/download" target="_blank" rel="noopener">View file</a>' : '') + '</p>' +
        (rows ? '<div class="tw"><table class="t2" data-nopaging><thead><tr><th>Conf #</th><th>Client</th><th class="lv-num">Amount</th><th>Booking</th><th>Status</th><th><span class="lv-vh">Actions</span></th></tr></thead><tbody>' + rows + '</tbody></table></div>' : '<p class="mu">No lines yet. Add each booking on the statement below.</p>') +
        (recon ? '<h3 class="lv-h2" style="margin-top:14px">Add a line</h3><div class="lv-2col">' + fld('al1', 'Confirmation #', '', 'maxlength="60"') + fld('al2', 'Client', '', 'maxlength="190"') + '</div><div class="lv-2col">' + fld('al3', 'Amount', '', 'type="number" step="0.01"') + '<div style="align-self:end"><button class="btn o" onclick="lvAcAddLine(' + s.id + ')">Add line</button></div></div>' +
          '<div class="lv-2col"><div><label for="asSt">Statement status</label><select id="asSt" onchange="lvAcStStatus(' + s.id + ',this.value)">' + ['open', 'closed', 'approved'].map(function (x) { return '<option value="' + x + '"' + (s.status === x ? ' selected' : '') + '>' + x.charAt(0).toUpperCase() + x.slice(1) + '</option>'; }).join('') + '</select></div></div>' : '') + '<div class="err" id="alErr" role="alert"></div>', null, null, 900); }, function (x) { toast(errText(x)); }); };
  W.lvAcAddLine = function (sid) { api('POST', '/accounting/statements/' + sid + '/lines', { confirmationNumber: val2('al1'), clientName: val2('al2'), amount: val2('al3') }).then(function () { cl(); drop('acc'); W.lvAcSt(sid); }, function (x) { showErr('alErr', x); }); };
  W.lvAcStStatus = function (sid, v) { api('PUT', '/accounting/statements/' + sid, { status: v }).then(function () { toast('Status saved'); drop('acc'); draw(); }, function (x) { toast(errText(x)); }); };
  W.lvAcClaim = function (lid, bid) {
    var go2 = function (b) { api('POST', '/accounting/lines/' + lid + '/claim', b ? { bookingId: b } : {}).then(function (r) { toast('Claimed: recorded as commission received'); drop('acc', 'advs'); try { cl(); } catch (x) { } draw(); if (r.statement && document.querySelector('#ov .dlg')) W.lvAcSt(r.statement.id); }, function (x) { toast(errText(x)); }); };
    if (bid) { go2(bid); return; }
    dlg('Claim this line', '<label for="clq">Find the booking (confirmation # or trip)</label><input id="clq" type="search" oninput="lvAcFind(this.value)" placeholder="e.g. 9618518"><select id="clb" size="6" style="margin-top:6px" aria-label="Matching bookings"></select>', 'Claim', function () { var b = val2('clb'); if (!b) return err('Choose the booking.'); cl(); go2(Number(b)); }); };
  var acT; W.lvAcFind = function (q) { clearTimeout(acT); acT = setTimeout(function () { if (q.trim().length < 2) return; api('GET', '/bookings?perPage=20&q=' + encodeURIComponent(q.trim())).then(function (d) { var s = document.getElementById('clb'); if (s) s.innerHTML = (d.items || []).map(function (b) { return '<option value="' + b.id + '">' + e((b.confirmationNumber || b.reference) + ' · ' + (b.tripName || '') + ' · ' + (b.agentName || '')) + '</option>'; }).join(''); }); }, 250); };
  W.lvAcUnclaim = function (lid) { dlg('Unclaim this line?', '<p>The commission received from this line is taken off the booking again.</p>', 'Unclaim', function () { return api('POST', '/accounting/lines/' + lid + '/unclaim', {}).then(function (r) { cl(); drop('acc', 'advs'); toast('Unclaimed'); if (r.statement && document.querySelector('#ov .dlg')) W.lvAcSt(r.statement.id); else draw(); }, function (x) { err(errText(x)); }); }); };
  W.lvAcDelLine = function (lid) { api('POST', '/accounting/lines/' + lid + '/delete', {}).then(function (r) { cl(); drop('acc'); if (r.statement) W.lvAcSt(r.statement.id); }, function (x) { toast(errText(x)); }); };
  W.lvAcNote = function (b) { var n = document.getElementById('ajNoteW'); if (n) { n.hidden = false; var t = document.getElementById('aj8'); if (t) t.focus(); } if (b) b.remove(); };
  W.lvAcAddAdj = function () { var staff = ((store.lvstaff || {}).data || {}).items || [];
    sheet('Add payout adjustment', '<div class="lv-2col">' + fld('aj1', 'Adjustment name', '', 'maxlength="190"') + '<div><label for="aj2">Type</label><select id="aj2">' + Object.keys(KIND_LABELS).map(function (k) { return '<option value="' + k + '"' + (k === 'bonus' ? ' selected' : '') + '>' + KIND_LABELS[k] + '</option>'; }).join('') + '</select></div></div>' +
      '<div class="lv-2col"><div><label for="aj3">Amount</label><div class="lv-money"><span aria-hidden="true">$</span><input id="aj3" type="number" step="0.01" inputmode="decimal" aria-describedby="aj3h"></div><p class="lv-small mu" id="aj3h">Use a minus sign for a deduction (fee, recall).</p></div><div><label for="aj4">Currency</label><select id="aj4">' + optH(AC_CCY, 'USD') + '</select></div></div>' +
      '<div><label for="aj5">Payable to <span class="mu">(required)</span></label><input id="aj5" list="aj5L" placeholder="Search team members" autocomplete="off"><datalist id="aj5L">' + staff.map(function (u) { return '<option value="' + e(u.fullName) + '">'; }).join('') + '</datalist></div>' +
      fld('aj6', 'Ready to pay on', new Date().toISOString().slice(0, 10), 'type="date"') + '<div id="ajNoteW" hidden><label for="aj8">Note</label><textarea id="aj8" rows="3" maxlength="500"></textarea></div>', 'Save', function (close) {
        var who = val2('aj5').trim(), u = staff.find(function (x) { return x.fullName.toLowerCase() === who.toLowerCase(); });
        if (!val2('aj1').trim()) return Promise.reject('Enter the adjustment name.'); if (!u) return Promise.reject('Choose who this is payable to from the list.'); if (val2('aj3') === '') return Promise.reject('Enter the amount.');
        return api('POST', '/accounting/adjustments', { name: val2('aj1').trim(), type: val2('aj2'), amount: val2('aj3'), currency: val2('aj4') || 'USD', payableTo: u.id, readyOn: val2('aj6') || null, note: (document.getElementById('aj8') || {}).value || '' })
          .then(function () { close(); toast('Adjustment added'); drop('acc'); draw(); }); }, '<button class="btn o" type="button" onclick="lvAcNote(this)">Add note</button>'); };
  W.lvAcHold = function (id, st) { api('PUT', '/accounting/adjustments/' + id, { status: st }).then(function () { drop('acc'); draw(); }, function (x) { toast(errText(x)); }); };
  W.lvAcPay = function (uid) { var d = (store.acc || {}).data || {}; var who = uid ? ((d.items || []).find(function (x) { return x.payableToId === uid; }) || {}).payableTo : 'everyone with payouts ready';
    dlg('Record payout', '<p>This records the payout to <b>' + e(who || '') + '</b> in LTI and makes a payout statement. It does not send any money: pay the advisor as you normally do.</p>' + fld('py1', 'Date paid', new Date().toISOString().slice(0, 10), 'type="date"') + fld('py2', 'Reference (optional)', '', 'maxlength="100" placeholder="e.g. check #1042"') + '<div class="err" id="pyErr" role="alert"></div>', 'Record payout', function () {
      return api('POST', '/accounting/pay', { payableTo: uid || null, paidOn: val2('py1'), reference: val2('py2') }).then(function (r) { cl(); toast((r.statements || []).length + ' payout statement(s) made'); drop('acc', 'advs'); AC.tab = 'Payout statements'; draw(); }, function (x) { showErr('pyErr', x); }); }); };

  /* ---- New contact: "Referred by" (client or staff) sets the referral automatically ---- */
  var REF = { contacts: [], staff: [] };
  document.addEventListener('focusin', function (ev) { var t = ev.target; if (!t || t.id !== 'lcf_refBy' || t.__lv) return; t.__lv = 1;
    Promise.all([api('GET', '/contacts?perPage=200').catch(function () { return { items: [] }; }), api('GET', '/contacts/staff-options').catch(function () { return { items: [] }; })]).then(function (r) { REF.contacts = r[0].items || []; REF.staff = r[1].items || [];
      var dl = document.getElementById('lcf_refList'); if (dl) dl.innerHTML = REF.contacts.map(function (c) { return '<option value="' + e(((c.firstName || '') + ' ' + (c.lastName || '')).trim() + (c.email ? ' · ' + c.email : '')) + '">'; }).join('') + REF.staff.map(function (u) { return '<option value="' + e(u.fullName + ' (staff)') + '">'; }).join(''); }); });
  W.lvRefPick = function (text) { text = String(text || '').trim(); if (!text) return {};
    var s = REF.staff.find(function (u) { return text === u.fullName + ' (staff)' || text.toLowerCase() === u.fullName.toLowerCase(); }); if (s) return { referredByUserId: s.id };
    var c = REF.contacts.find(function (k) { var n = ((k.firstName || '') + ' ' + (k.lastName || '')).trim(); return text === n + (k.email ? ' · ' + k.email : '') || text.toLowerCase() === n.toLowerCase(); }); return c ? { referredByContactId: c.id } : {}; };


  /* ============================================================ 1.11.4 Commission (top bar): the advisor's own view, like Tern's
     Bookings · Unclaimed · Payout statements · All payouts. The agency view (statements, reconciling, paying advisors) stays in Back office › Commission. */
  var MC = { tab: 'Bookings', filters: false, F: {}, page: 1, sort: ['startDate', 1] };
  var MC_TABS = ['Bookings', 'Unclaimed', 'Payout statements', 'All payouts'];
  var MC_ST = { upcoming: ['Upcoming', 'info'], overdue: ['Overdue', 'bad'], partial: ['Partial', 'warn'], received: ['Received', 'ok'], canceled: ['Canceled', ''] };
  var MC_PER = 50;
  function mcKey() { return 'mc' + MC_TABS.indexOf(MC.tab); }
  function mcPath() { var uid = Number(me().id) || 0;
    if (MC.tab === 'Bookings') return '/accounting/my-bookings';
    if (MC.tab === 'Unclaimed') return '/accounting/my-unclaimed';
    if (MC.tab === 'Payout statements') return '/accounting/payout-statements?payableTo=' + uid;
    return '/accounting/payouts?payableTo=' + uid; }
  function mcF() { return MC.F[MC.tab] || (MC.F[MC.tab] = {}); }
  function mcFilter(items) { var f = mcF();
    return items.filter(function (x) {
      if (MC.tab === 'Bookings') return (!anyOn(f.status) || f.status[x.status]) && has(x.supplierName, f.sup) && has(x.client, f.client) && has(x.bookingName, f.bname) && has(x.confirmationNumber, f.conf) &&
        (!f.trip || String(x.tripId) === String(f.trip).trim()) && inRange(x.startDate, f.s1, f.s2) && inRange(x.endDate, f.e1, f.e2) && inRange(x.expectedOn, f.x1, f.x2) && inRange(x.bookedOn, f.b1, f.b2);
      if (MC.tab === 'Unclaimed') { var b = x.booking || {}; return has(b.supplierName, f.sup) && has(x.clientName, f.client) && has(x.bookingName || b.tripName, f.bname) && has(x.confirmationNumber, f.conf) && inRange(x.startDate || b.startDate, f.s1, f.s2); }
      if (MC.tab === 'Payout statements') return has(x.name, f.name) && inRange(x.paidOn, f.p1, f.p2);
      return (!anyOn(f.status) || f.status[x.status]) && (!anyOn(f.type) || f.type[x.type]) && has(x.supplier, f.sup) && has(x.client, f.client) && has(x.confirmationNumber, f.conf) && inRange(x.datePaid, f.p1, f.p2) && inRange(x.dateReady, f.r1, f.r2); }); }
  function mcCount() { var f = MC.F[MC.tab] || {}, n = 0; Object.keys(f).forEach(function (k) { var v = f[k]; if (v && typeof v === 'object') { if (anyOn(v)) n++; } else if (v !== undefined && v !== '') n++; }); return n; }
  function mcPanel() { var f = mcF(), id = 0;
    var txt = function (k, label) { var i = 'mcf' + (++id); return '<div class="lv-fgrp"><label for="' + i + '">' + label + '</label><input id="' + i + '" type="search" value="' + e(f[k] || '') + '" oninput="lvMcF(\'' + k + '\',this.value)"></div>'; };
    var rng = function (k1, k2, label) { var i = 'mcf' + (++id); return '<div class="lv-fgrp"><span class="lv-flab" id="' + i + '">' + label + '</span><div class="lv-frng" role="group" aria-labelledby="' + i + '"><input type="date" aria-label="' + label + ' from" value="' + e(f[k1] || '') + '" onchange="lvMcF(\'' + k1 + '\',this.value)"><span aria-hidden="true">–</span><input type="date" aria-label="' + label + ' to" value="' + e(f[k2] || '') + '" onchange="lvMcF(\'' + k2 + '\',this.value)"></div></div>'; };
    var chk = function (k, label, opts) { var o = f[k] || {}; return '<fieldset class="lv-fgrp"><legend>' + label + '</legend>' + opts.map(function (p) { return '<label class="lv-chk"><input type="checkbox"' + (o[p[0]] ? ' checked' : '') + ' onchange="lvMcFC(\'' + k + '\',\'' + p[0] + '\',this.checked)"> ' + p[1] + '</label>'; }).join('') + '</fieldset>'; };
    var body;
    if (MC.tab === 'Bookings') body = chk('status', 'Status', Object.keys(MC_ST).map(function (k) { return [k, MC_ST[k][0]]; })) + txt('sup', 'Supplier') + txt('client', 'Client') + txt('bname', 'Booking Name') + txt('conf', 'Confirmation #') + txt('trip', 'Trip ID') +
      rng('s1', 's2', 'Start Date Between') + rng('e1', 'e2', 'End Date Between') + rng('x1', 'x2', 'Expected Commission Date Between') + rng('b1', 'b2', 'Booking Date Between');
    else if (MC.tab === 'Unclaimed') body = txt('sup', 'Supplier') + txt('client', 'Client') + txt('bname', 'Booking name') + txt('conf', 'Conf #') + rng('s1', 's2', 'Start date');
    else if (MC.tab === 'Payout statements') body = txt('name', 'Statement name') + rng('p1', 'p2', 'Date paid');
    else body = chk('status', 'Status', [['ready', 'Ready'], ['on_hold', 'On Hold'], ['paid', 'Paid']]) + chk('type', 'Type', Object.keys(KIND_LABELS).map(function (k) { return [k, KIND_LABELS[k]]; })) + txt('sup', 'Supplier') + txt('client', 'Client') + txt('conf', 'Confirmation #') + rng('r1', 'r2', 'Date ready') + rng('p1', 'p2', 'Date paid');
    return '<aside class="lv-fpanel" aria-label="Filters"><div class="lv-fhead"><h2>Filters</h2><button class="lnk" onclick="lvMcReset()">Reset</button><button class="ic-btn" aria-label="Close filters" onclick="lvMcFilters()">×</button></div><div class="lv-fbody">' + body + '</div></aside>'; }
  function mcSortTh(k, label, num) { var on = MC.sort[0] === k; return '<th class="lv-sort' + (num ? ' lv-num' : '') + '" aria-sort="' + (on ? (MC.sort[1] > 0 ? 'ascending' : 'descending') : 'none') + '"><button type="button" onclick="lvMcSort(\'' + k + '\')">' + label + ' <span aria-hidden="true">' + (on ? (MC.sort[1] > 0 ? '↑' : '↓') : '↕') + '</span></button></th>'; }
  function mcList(st) { return view(st, function (d) { var all = d.items || [], items = mcFilter(all), filtered = items.length !== all.length;
      var none = function (t) { return '<div class="cd lv-card lv-empty-row"><p>' + t + '</p>' + (filtered ? '<button class="btn o s" onclick="lvMcReset()">Clear filters</button>' : '') + '</div>'; };
      if (MC.tab === 'Bookings') {
        var k = MC.sort[0], dir = MC.sort[1]; items = items.slice().sort(function (a, b) { var x = a[k], y = b[k]; if (k === 'estCommission') { x = Number(x); y = Number(y); } else { x = String(x || '').toLowerCase(); y = String(y || '').toLowerCase(); } return (x < y ? -1 : x > y ? 1 : 0) * dir || a.id - b.id; });
        var pages = Math.max(1, Math.ceil(items.length / MC_PER)); if (MC.page > pages) MC.page = pages; var shown = items.slice((MC.page - 1) * MC_PER, MC.page * MC_PER);
        if (!items.length) return none(filtered ? 'No bookings match these filters' : 'No bookings found');
        return '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2 lv-mc" data-nopaging><thead><tr>' + mcSortTh('supplierName', 'Supplier') + mcSortTh('client', 'Client') + mcSortTh('startDate', 'Start date') + mcSortTh('confirmationNumber', 'Conf #') + mcSortTh('estCommission', 'Est. commission', 1) + mcSortTh('status', 'Status') + '</tr></thead><tbody>' +
          shown.map(function (x) { var s2 = MC_ST[x.status] || [x.status, '']; return '<tr class="c" tabindex="0" title="' + e(x.bookingName || '') + (x.expectedOn ? ' · commission expected ' + fdate(x.expectedOn) : '') + '" onclick="lvMcOpen(' + x.tripId + ')" onkeydown="if(event.key===\'Enter\')lvMcOpen(' + x.tripId + ')"><td>' + e(x.supplierName || '—') + '</td><td>' + e(x.client || '—') + '</td><td>' + fdate(x.startDate) + '</td><td>' + e(x.confirmationNumber || '—') + '</td><td class="lv-num">' + tpMoney(x.estCommission) + (Number(x.received) > 0 && x.status !== 'received' ? '<div class="lv-small mu">' + tpMoney(x.received) + ' received</div>' : '') + '</td><td>' + pill(s2[0], s2[1]) + '</td></tr>'; }).join('') + '</tbody></table></div></div>' +
          '<div class="lv-mc-foot"><span class="mu">Showing ' + items.length + ' bookings</span><span class="lv-pager"><button class="ib" aria-label="Previous page" onclick="lvMcPage(-1)"' + (MC.page <= 1 ? ' disabled' : '') + '>←</button><b>' + MC.page + '</b>' + (pages > 1 ? '<span class="mu">of ' + pages + '</span>' : '') + '<button class="ib" aria-label="Next page" onclick="lvMcPage(1)"' + (MC.page >= pages ? ' disabled' : '') + '>→</button></span></div>' +
          '<p class="lv-small mu">As in Tern: a booking is Overdue only when its expected commission date has passed and nothing was received. Set the date in Back office › Bookings › Edit.</p>'; }
      if (MC.tab === 'Unclaimed') return '<p class="lv-mc-note mu">Can’t find a match? Some bookings may not be marked as booked yet. <a class="lk" onclick="lvMcPending()">View bookings not marked as booked</a></p>' + (items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Statement</th><th>Date received</th><th>Supplier</th><th>Client</th><th>Booking name</th><th>Conf #</th><th>Start date</th><th class="lv-num">Amount</th></tr></thead><tbody>' +
          items.map(function (x) { var b = x.booking || {}; return '<tr><td>' + e(x.statementName || '') + '</td><td>' + fdate(x.receivedOn) + '</td><td>' + e(b.supplierName || '') + '</td><td>' + e(x.clientName || '') + '</td><td>' + e(x.bookingName || b.tripName || '') + '</td><td>' + e(x.confirmationNumber || '') + '</td><td>' + fdate(x.startDate || b.startDate) + '</td><td class="lv-num">' + tpMoney(x.amount) + '</td></tr>'; }).join('') + '</tbody></table></div></div><p class="lv-small mu">The agency claims these in Back office › Commission.</p>' : none('No unclaimed bookings found'));
      if (MC.tab === 'Payout statements') return items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Statement name</th><th>Date paid</th><th class="lv-num">Total</th><th>Lines</th></tr></thead><tbody>' +
          items.map(function (x) { return '<tr><td><b>' + e(x.name) + '</b></td><td>' + fdate(x.paidOn) + '</td><td class="lv-num">' + tpMoney(x.total) + '</td><td class="lv-small">' + (x.lines || []).map(function (l) { return e((KIND_LABELS[l.type] || l.type) + ': ' + l.name + ' ' + tpMoney(l.amount)); }).join('<br>') + '</td></tr>'; }).join('') + '</tbody></table></div></div>' : none('No payout statements found');
      var tot = items.reduce(function (a, x) { return a + Number(x.amount || 0); }, 0);
      return '<div class="lv-acc-totals"><b>Total payouts</b><div>Payouts: <b>' + tpMoney(tot) + '</b></div></div>' + (items.length ? '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2" data-nopaging><thead><tr><th>Type</th><th>Name</th><th>Supplier</th><th>Client</th><th>Conf #</th><th class="lv-num">Amount</th><th>Status</th><th>Date ready</th><th>Date paid</th></tr></thead><tbody>' +
        items.map(function (x) { return '<tr><td>' + e(KIND_LABELS[x.type] || x.type) + '</td><td>' + e(x.name) + '</td><td>' + e(x.supplier || '') + '</td><td>' + e(x.client || '') + '</td><td>' + e(x.confirmationNumber || '') + '</td><td class="lv-num">' + tpMoney(x.amount) + '</td><td>' + acPill({ ready: 'Ready', on_hold: 'On hold', paid: 'Paid' }[x.status] || x.status) + '</td><td>' + fdate(x.dateReady) + '</td><td>' + fdate(x.datePaid) + '</td></tr>'; }).join('') + '</tbody></table></div></div>' : none('No payouts found')); }); }
  function myCommissionPage() {
    var payTab = MC.tab === 'Payout statements' || MC.tab === 'All payouts';
    var st = payTab && !can('finance.view') ? { error: 'Your role does not include payouts. The owner can add finance access to your role in Back office › Roles & permissions.' } : load(mcKey(), mcPath(), 30000);
    var n = mcCount(), fb = '<button class="btn o' + (n ? ' lv-fon' : '') + '" onclick="lvMcFilters()" aria-expanded="' + (MC.filters ? 'true' : 'false') + '">Filter' + (n ? ' <span class="lv-badge">' + n + '</span>' : '') + '</button>';
    var more = can('finance.view') ? menu('mcmore', [['Agency commission (Back office)', "go('bocomm')"], ['Export to CSV', 'lvMcExport()']]) : '';
    var btns = { 'Bookings': more + '<button class="btn o" onclick="lvMcExport()">Export</button>' + fb, 'Unclaimed': fb, 'Payout statements': fb + '<button class="btn" onclick="lvMcExport()">Export</button>', 'All payouts': '<button class="btn o" aria-label="More actions" title="Export payouts" onclick="lvMcExport()">⋯</button>' + fb }[MC.tab];
    var tabs = '<nav class="lv-tabs" aria-label="Commission sections">' + MC_TABS.map(function (t) { return '<button class="' + (MC.tab === t ? 'on' : '') + '"' + (MC.tab === t ? ' aria-current="page"' : '') + ' onclick="lvMcTab(\'' + t + '\')">' + t + '</button>'; }).join('') + '</nav>';
    return '<div class="lv-acc' + (MC.filters ? ' lv-acc-f' : '') + '"><div class="lv-acc-main">' + hd('Commission', btns) + tabs + '<div id="lvMcList">' + mcList(st) + '</div></div>' + (MC.filters ? mcPanel() : '') + '</div>'; }
  function mcRedraw() { var box = document.getElementById('lvMcList'); if (!box) { draw(); return; } box.innerHTML = mcList(store[mcKey()] || load(mcKey(), mcPath(), 30000));
    var b = document.querySelector('.lv-acc-main .hd .btn[aria-expanded]'); if (b) { var n = mcCount(); b.classList.toggle('lv-fon', !!n); b.innerHTML = 'Filter' + (n ? ' <span class="lv-badge">' + n + '</span>' : ''); } }
  W.lvMcTab = function (t) { MC.tab = t; MC.page = 1; drop(mcKey()); draw(); };
  W.lvMcFilters = function () { MC.filters = !MC.filters; draw(); };
  W.lvMcF = function (k, v) { mcF()[k] = v; MC.page = 1; mcRedraw(); };
  W.lvMcFC = function (k, o, on) { var f = mcF(); f[k] = f[k] || {}; f[k][o] = on ? 1 : 0; MC.page = 1; mcRedraw(); };
  W.lvMcReset = function () { delete MC.F[MC.tab]; MC.page = 1; draw(); };
  W.lvMcSort = function (k) { MC.sort = [k, MC.sort[0] === k ? -MC.sort[1] : 1]; mcRedraw(); };
  W.lvMcPage = function (d) { MC.page = Math.max(1, MC.page + d); mcRedraw(); };
  W.lvMcOpen = function (tid) { if (!tid) return; S.cur = 'd' + tid; go('trip'); };
  W.lvMcPending = function () { try { BK.status = 'pending'; BK.page = 1; } catch (x) { } go('bookings'); };
  W.lvMcExport = function () { var d = (store[mcKey()] || {}).data; if (!d) return; var items = mcFilter(d.items || []); if (!items.length) { toast('Nothing to export'); return; }
    var cols = MC.tab === 'Bookings' ? [['Supplier', 'supplierName'], ['Client', 'client'], ['Booking name', 'bookingName'], ['Start date', 'startDate'], ['End date', 'endDate'], ['Conf #', 'confirmationNumber'], ['Est. commission', 'estCommission'], ['Received', 'received'], ['Expected commission date', 'expectedOn'], ['Booking date', 'bookedOn'], ['Status', function (x) { return (MC_ST[x.status] || [x.status])[0]; }]]
      : Object.keys(items[0]).filter(function (k) { return typeof items[0][k] !== 'object'; }).map(function (k) { return [k, k]; });
    var q = function (c) { c = c == null ? '' : String(c); return /[",\n]/.test(c) ? '"' + c.replace(/"/g, '""') + '"' : c; };
    var csv = [cols.map(function (c) { return q(c[0]); }).join(',')].concat(items.map(function (x) { return cols.map(function (c) { return q(typeof c[1] === 'function' ? c[1](x) : x[c[1]]); }).join(','); })).join('\n');
    var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = 'my-commission-' + MC.tab.toLowerCase().replace(/\s+/g, '-') + '.csv'; document.body.appendChild(a); a.click(); a.remove(); };
  /* 1.11.6: Emails › Inbox lists the replies LTI reads from your mailbox (IMAP) instead of an old "not connected" placeholder */
  var EMQ = { q: '' };
  function emailsInbox() {
    var adm = isAdmin(), im = adm ? load('imap', '/settings/imap') : { data: { enabled: true } };
    var st = load('inbox', '/emails?direction=inbound&inbox=1&perPage=100' + (EMQ.q ? '&q=' + encodeURIComponent(EMQ.q) : ''), 60000);
    var right = (can('email.send') ? '<button class="btn o" onclick="go(\'outbox\')">Sent &amp; scheduled</button> <button class="btn" onclick="cmCompose()">Compose</button>' : '');
    var off = im.data && !im.data.enabled;
    return hd('Emails', right, 'Mail from or to traveladvisor.pro addresses, planningourcruise.com inquiries and Viking.') +
      (off ? '<div class="cd lv-card" style="display:flex;gap:16px;align-items:center;justify-content:space-between;padding:14px 18px;margin-bottom:14px"><div><b>Inbound email is off.</b><br><span class="mu lv-small">Turn it on in Settings › Email &amp; Scheduling so planningourcruise inquiries show here.</span></div><button class="btn o s" style="width:auto;flex:none" onclick="lvPsGo(\'email\')">Open settings</button></div>' : '') +
      '<div class="row" style="gap:8px;margin:0 0 12px"><input id="emq" type="search" aria-label="Search emails" style="width:280px" value="' + e(EMQ.q) + '" placeholder="Search subject or address" onchange="lvEmQ(this.value)"></div>' +
      view(st, function (d) {
        var items = d.items || [];
        if (!items.length) return emp('mail', EMQ.q ? 'No emails match' : 'No emails yet', EMQ.q ? 'Try another search.' : 'planningourcruise.com inquiries, Viking mail and mail from or to traveladvisor.pro addresses appear here.');
        return (can('email.send') ? '<div class="row" style="justify-content:flex-end;margin:0 0 8px"><button class="btn o s" onclick="cmDelSel()">Delete selected</button></div>' : '') + '<div class="cd lv-card" style="padding:0"><div class="tw"><table class="t2"><thead><tr>' + (can('email.send') ? '<th style="width:32px"><input type="checkbox" aria-label="Select all emails" onclick="cmSelAll(this)"></th>' : '') + '<th>From</th><th>Subject</th><th>Contact</th><th>Received</th></tr></thead><tbody>' +
          items.map(function (m) { return '<tr>' + (can('email.send') ? '<td><input type="checkbox" class="cmsel" data-id="' + m.id + '" aria-label="Select email"></td>' : '') + '<td class="lv-nw">' + e(m.from || '—') + '</td><td><a class="lk" onclick="cmEmail(' + m.id + ')">' + e(m.subject || '(no subject)') + '</a></td><td>' + (m.contactId ? '<a class="lk" onclick="lcOpen(' + m.contactId + ')">' + e(m.contactName || 'Contact') + '</a>' : '<span class="mu">Unknown sender</span>') + '</td><td class="lv-nw">' + fdt(m.acceptedAt || m.createdAt) + '</td></tr>'; }).join('') +
          '</tbody></table></div></div>';
      });
  }
  W.__lvEmailsChanged = function () { drop('inbox'); Object.keys(store).forEach(function (k) { if (/^(lcem|temails|cemails)/.test(k)) delete store[k]; }); };
  W.lvEmQ = function (v) { EMQ.q = String(v || '').trim(); drop('inbox'); draw(); };
  Pg.emails = emailsInbox;
  Pg.bookings = bookingsPage; Pg.commission = myCommissionPage; try { ICN.commission = ICN.commission || 'dollar'; } catch (x) { }
  /* Tern keeps the agency's Commission in Back office › General, under Bookings. */
  /* ============================================================ 1.11.20: Back office › Invoices and Commission invoices, like Tern
   * Invoices: Actions (Manage payment instructions, Invoice numbering) and Create invoice. Nothing can be billed until payment instructions
   * are added. The first Create invoice asks for the numbering (prefix + starting number, year added: INV-2026-0001).
   * An invoice bills a Client, a Supplier or an Agent. Commission invoices: a switch; once on, invoice a supplier for a booking's commission. */
  var IV = { tab: 'All', q: '', ctab: 'Invoices' };
  var IV_ST = { draft: ['Draft', ''], issued: ['Issued', 'info'], partially_paid: ['Partially paid', 'warn'], paid: ['Paid', 'ok'], overdue: ['Overdue', 'bad'], void: ['Void', ''] };
  var IV_TABS = [['All', ''], ['Draft', 'draft'], ['Issued', 'issued'], ['Partially paid', 'partially_paid'], ['Paid', 'paid'], ['Overdue', 'overdue'], ['Void', 'void']];
  var IV_WHO = { client: 'Client', supplier: 'Supplier', agent: 'Agent' };
  var IV_PM = [['bank_transfer', 'Bank transfer (ACH)'], ['check', 'Check'], ['card_external', 'Card (outside LTI)'], ['cash', 'Cash'], ['other', 'Other']];
  function ivSet() { return load('ivset', '/invoicing/settings', 60000); }
  function ivDrop() { drop('ivset', 'ivlist', 'cilist', 'cibk'); Object.keys(store).forEach(function (k) { if (/^ivlist|^cilist/.test(k)) delete store[k]; }); }
  function ivDay(n) { var d = new Date(Date.now() + n * 86400000); return d.toISOString().slice(0, 10); }
  function ivActions(st) { var open = S.menu === 'ivact';
    return '<div class="rel" onclick="event.stopPropagation()"><button class="btn o" aria-haspopup="true" aria-expanded="' + open + '" onclick="mn(\'ivact\')">Actions ' + ic('chev', 12) + '</button>' +
      (open ? '<div class="dd lv-dd" style="right:0;left:auto;min-width:240px"><a onclick="S.menu=null;lvIvPay()">Manage payment instructions</a><a onclick="S.menu=null;lvIvNum()">Invoice numbering</a><a onclick="S.menu=null;S.tab.pay=\'Client payments\';go(\'payments\')">Client payments and refunds</a></div>' : '') + '</div>'; }
  function ivRows(items, comm) {
    if (!items.length) return emp('file', comm ? 'No commission invoices yet' : 'No invoices yet', comm ? 'Invoice a supplier for commission still owed on a booking.' : 'Bill a client, a supplier or an agent. Issued invoices get the next number automatically.');
    return '<div class="cd" style="margin-top:12px"><div class="tw"><table class="t2"><thead><tr><th>Invoice</th><th>' + (comm ? 'Supplier' : 'Bill to') + '</th><th>' + (comm ? 'Booking' : 'Trip') + '</th><th>Issued</th><th>Due</th><th class="lv-num">Total</th><th class="lv-num">Balance</th><th>Status</th></tr></thead><tbody>' +
      items.map(function (x) { var s = IV_ST[x.status] || [x.status, ''];
        return '<tr class="c" tabindex="0" onclick="lvIvOpen(' + x.id + ')" onkeydown="if(event.key===\'Enter\')lvIvOpen(' + x.id + ')"><td><b>' + e(/^DRAFT-/.test(x.number) ? 'Draft' : x.number) + '</b></td><td>' + e(x.billToName || '—') + (comm ? '' : '<div class="lv-small mu">' + e(IV_WHO[x.recipientType] || 'Client') + '</div>') + '</td><td>' + e(comm ? (x.bookingConfirmation || '—') : (x.tripName || '—')) + (comm && x.tripName ? '<div class="lv-small mu">' + e(x.tripName) + '</div>' : '') + '</td>' +
          '<td>' + (x.issueDate ? fdate(x.issueDate) : '—') + '</td><td>' + (x.dueDate ? fdate(x.dueDate) : '—') + '</td><td class="lv-num">' + e(money2(x.total, x.currency)) + '</td><td class="lv-num">' + e(money2(x.balance, x.currency)) + '</td><td>' + pill(s[0], s[1]) + '</td></tr>'; }).join('') + '</tbody></table></div></div>'; }
  function invoicesPage() {
    if (!can('finance.view')) return hd('Invoices') + emp('lock', 'Restricted for your role', 'Your role does not include finance access.');
    var s = ivSet(), st = s.data || {};
    var head = hd('Invoices', ivActions(st) + (can('finance.invoice') ? '<button class="btn" onclick="lvIvNew()">Create invoice</button>' : ''));
    return head + view(s, function (st) {
      if (!st.ready) return emp('file', 'One database update is needed', 'The owner can apply it in Back office › Settings › System check › Apply database updates.');
      if (!st.hasPaymentInstructions) return emp('file', 'Add payment instructions to invoice', 'You\'ll need this before you can bill clients, suppliers, or agents.', st.canEdit ? '<button class="btn" onclick="lvIvPay()">Manage payment instructions</button>' : '<p class="mu">Ask the owner to add them.</p>');
      var key = (IV_TABS.find(function (t) { return t[0] === IV.tab; }) || IV_TABS[0])[1], path = '/invoices?kind=standard&perPage=200' + (key ? '&status=' + key : '') + (IV.q ? '&q=' + encodeURIComponent(IV.q) : '');
      var l = load('ivlist' + key + IV.q, path, 30000);
      return '<div class="row" style="gap:10px;flex-wrap:wrap;align-items:center;margin-top:4px"><nav class="lv-tabs" aria-label="Invoice status" style="margin:0">' + IV_TABS.map(function (t) { return '<button class="' + (IV.tab === t[0] ? 'on' : '') + '"' + (IV.tab === t[0] ? ' aria-current="page"' : '') + ' onclick="lvIvTab(\'' + t[0] + '\')">' + t[0] + '</button>'; }).join('') + '</nav>' +
        '<input type="search" placeholder="Search invoices" aria-label="Search invoices" value="' + e(IV.q) + '" style="max-width:240px;margin-left:auto" onkeydown="if(event.key===\'Enter\')lvIvSearch(this.value)" onsearch="lvIvSearch(this.value)"></div>' +
        view(l, function (d) { return ivRows(d.items || [], false); }); }); }
  W.lvIvTab = function (t) { IV.tab = t; draw(); };
  W.lvIvSearch = function (q) { IV.q = (q || '').trim(); draw(); };

  /* Manage payment instructions (Tern: Bank transfer · ACH to your account, and Other · for methods not listed above) */
  W.lvIvPay = function () { var st = (store.ivset || {}).data; if (!st) { ivSet(); setTimeout(W.lvIvPay, 400); return; } var p = st.paymentInstructions, b = p.bank, o = p.other, ro = st.canEdit ? '' : ' disabled';
    var tg = function (id, on, title, sub, ico) { return '<div class="lv-pmrow"><span class="lv-pmic">' + ic(ico, 16) + '</span><span class="lv-pmt"><b>' + title + '</b><span class="lv-small mu">' + sub + '</span></span><label class="lv-switch"><input type="checkbox" id="' + id + '"' + (on ? ' checked' : '') + ro + ' onchange="document.getElementById(\'' + id + 'F\').hidden=!this.checked"><span aria-hidden="true"></span><span class="sr">Use ' + title + '</span></label></div>'; };
    var w = sheet('Manage payment instructions',
      tg('pmB', b.on, 'Bank transfer', 'ACH to your account', 'dollar') + '<div id="pmBF" class="lv-pmf"' + (b.on ? '' : ' hidden') + '>' +
        fld('pmB1', 'Account holder name', b.accountName, 'maxlength="120" autocomplete="off"' + ro) + fld('pmB2', 'Bank name', b.bankName, 'maxlength="120" autocomplete="off"' + ro) +
        '<div><label for="pmB5">Account type</label><select id="pmB5"' + ro + '>' + optH([['checking', 'Checking'], ['savings', 'Savings']], b.accountType || 'checking') + '</select></div>' +
        '<div class="lv-2col">' + fld('pmB3', 'Routing number', '', 'inputmode="numeric" maxlength="9" autocomplete="off" placeholder="' + (b.routingLast4 ? 'Saved: ending ' + e(b.routingLast4) : '9 digits') + '"' + ro) +
        fld('pmB4', 'Account number', '', 'inputmode="numeric" maxlength="17" autocomplete="off" placeholder="' + (b.accountLast4 ? 'Saved: ending ' + e(b.accountLast4) : 'Account number') + '"' + ro) + '</div>' +
        '<p class="lv-small mu">The numbers are stored encrypted. LTI shows only the last 4 digits; the full details print only on the invoices you send. Leave them empty to keep the saved ones.</p></div>' +
      tg('pmO', o.on, 'Other', 'For methods not listed above', 'edit') + '<div id="pmOF" class="lv-pmf"' + (o.on ? '' : ' hidden') + '><label for="pmO1">Instructions</label><textarea id="pmO1" rows="4" maxlength="2000" placeholder="e.g. Checks payable to Luxury Travel Institute, 5200 Newberry Rd, Gainesville FL"' + ro + '>' + e(o.text || '') + '</textarea></div>' +
      (st.canEdit ? '' : '<p class="mu">Only the owner can change payment instructions.</p>'), 'Save', function (close) {
        if (!st.canEdit) { close(); return; }
        return api('PUT', '/invoicing/payment-instructions', { bank: { on: document.getElementById('pmB').checked, accountName: val2('pmB1'), bankName: val2('pmB2'), accountType: val2('pmB5'), routing: val2('pmB3'), account: val2('pmB4') }, other: { on: document.getElementById('pmO').checked, text: (document.getElementById('pmO1') || {}).value || '' } })
          .then(function (d) { store.ivset = { path: '/invoicing/settings', data: d, at: Date.now() }; close(); toast('Payment instructions saved'); draw(); }); }); };

  /* Invoice numbering (Tern asks for it the first time Create invoice is clicked) */
  W.lvIvNum = function (then) { var st = (store.ivset || {}).data; if (!st) { ivSet(); setTimeout(function () { W.lvIvNum(then); }, 400); return; } var n = st.numbering;
    var prev = function () { var p = (val2('nuP') || 'INV').toUpperCase(), s = val2('nuS') || '0001'; var w = Math.max(4, s.length); var num = String(Math.max(1, parseInt(s, 10) || 1)); while (num.length < w) num = '0' + num; var el = document.getElementById('nuV'); if (el) el.textContent = p + '-' + new Date().getFullYear() + '-' + num; };
    W.lvIvNumPrev = prev;
    var w = sheet('Invoice numbering', '<p class="mu" style="margin:0">Set the prefix and starting number for your invoices. Each new invoice increments automatically from here. This can\'t be changed once your first invoice is issued.</p>' +
      '<div class="lv-2col">' + fld('nuP', 'Prefix', n.prefix || 'INV', 'maxlength="10" oninput="lvIvNumPrev()"' + (n.locked || !st.canEdit ? ' disabled' : '')) + fld('nuS', 'Starting number', n.start || '0001', 'inputmode="numeric" maxlength="8" oninput="lvIvNumPrev()"' + (n.locked || !st.canEdit ? ' disabled' : '')) + '</div>' +
      '<div class="lv-nuprev"><span class="lv-small mu">Preview</span><b id="nuV">' + e(n.preview) + '</b><span class="lv-small mu">Year is added automatically.</span></div>' + (n.locked ? '<p class="mu">Your first invoice is issued, so the numbering is fixed.</p>' : ''), 'Save', function (close) {
        if (n.locked || !st.canEdit) { close(); if (then) then(); return; }
        return api('PUT', '/invoicing/numbering', { prefix: val2('nuP'), start: val2('nuS') }).then(function (d) { store.ivset = { path: '/invoicing/settings', data: d, at: Date.now() }; close(); toast('Invoice numbering saved'); if (then) then(); else draw(); }); }); };

  /* Create invoice: bill a Client, Supplier or Agent */
  var IVN = null;
  W.lvIvNew = function () { var s = ivSet(); if (!s.data) { setTimeout(W.lvIvNew, 400); return; } var st = s.data;
    if (!st.hasPaymentInstructions) { toast('Add payment instructions first'); W.lvIvPay(); return; }
    if (!st.numbering.set) { W.lvIvNum(W.lvIvNew); return; }
    var sup = load('lvsups', '/suppliers?perPage=200', 300000), staff = load('lvstaff', '/contacts/staff-options', 300000), con = load('ivcon', '/contacts?perPage=100', 120000);
    if ((!sup.data && !sup.error) || (!staff.data && !staff.error) || (!con.data && !con.error)) { setTimeout(W.lvIvNew, 300); return; }
    IVN = { who: 'client', lines: [{ d: '', q: '1', u: '' }] }; var sups = sup.data ? (sup.data.items || sup.data.suppliers || []) : [], users = staff.data ? (staff.data.items || []) : [], cons = con.data ? (con.data.items || []) : [];
    var trips = (S.trips || []).filter(function (t) { return t.db && t.st !== 'Archived'; });
    var w = sheet('Create invoice', segH('ivW', [['client', 'Client'], ['supplier', 'Supplier'], ['agent', 'Agent']], 'lvIvWho(this.getAttribute(\'data-k\'))').replace('aria-label="Statement for"', 'aria-label="Bill to"') +
      '<div id="ivWc"><div class="lv-2col"><div><label for="ivT">Trip</label><select id="ivT"><option value="">No trip</option>' + trips.map(function (t) { return '<option value="' + t.db + '">' + e(t.n) + '</option>'; }).join('') + '</select></div>' +
        '<div><label for="ivC">Client</label><select id="ivC"><option value="">The trip\'s client</option>' + cons.map(function (c) { return '<option value="' + c.id + '">' + e(((c.firstName || '') + ' ' + (c.lastName || '')).trim()) + '</option>'; }).join('') + '</select></div></div></div>' +
      '<div id="ivWs" hidden><label for="ivS">Supplier</label><input id="ivS" list="ivSL" placeholder="Search suppliers" autocomplete="off"><datalist id="ivSL">' + sups.map(function (s) { return '<option value="' + e(s.name) + '">'; }).join('') + '</datalist></div>' +
      '<div id="ivWa" hidden><label for="ivA">Agent</label><select id="ivA"><option value="">Choose an agent</option>' + users.map(function (u) { return '<option value="' + u.id + '">' + e(u.fullName) + '</option>'; }).join('') + '</select></div>' +
      fld('ivE', 'Send to (email, optional)', '', 'type="email" maxlength="190" autocomplete="off"') +
      '<div><label>Line items</label><div id="ivL"></div><button type="button" class="btn o s" onclick="lvIvLine()" style="margin-top:6px">+ Add line</button></div>' +
      '<div class="lv-2col">' + fld('ivD', 'Due date', ivDay(14), 'type="date"') + '<div><label>Total</label><div class="lv-ivtot" id="ivTot">$0.00</div></div></div>' +
      '<div><label for="ivM">Memo (optional)</label><textarea id="ivM" rows="3" maxlength="5000" placeholder="Shown on the invoice"></textarea></div>' +
      '<p class="lv-small mu">Payment instructions from Actions › Manage payment instructions print on the invoice. Issuing gives it the next number.</p>',
      'Issue invoice', function (close) { return ivSave(true, close); }, '<button class="btn o" type="button" onclick="lvIvDraft()">Save as draft</button>');
    W.__ivSups = sups; ivLinesDraw(); };
  function ivLinesDraw() { var box = document.getElementById('ivL'); if (!box) return; var t = 0;
    box.innerHTML = IVN.lines.map(function (l, i) { var amt = (Number(l.q) || 0) * (Number(l.u) || 0); t += amt;
      return '<div class="lv-ivline"><input aria-label="Description" placeholder="Description" maxlength="255" value="' + e(l.d) + '" oninput="lvIvL(' + i + ',\'d\',this.value)"><input aria-label="Quantity" type="number" min="0.01" step="0.01" value="' + e(l.q) + '" oninput="lvIvL(' + i + ',\'q\',this.value)"><div class="lv-money"><span aria-hidden="true">$</span><input aria-label="Unit price" type="number" min="0" step="0.01" inputmode="decimal" value="' + e(l.u) + '" oninput="lvIvL(' + i + ',\'u\',this.value)"></div>' +
        (IVN.lines.length > 1 ? '<button type="button" class="ib" aria-label="Remove line" onclick="lvIvLDel(' + i + ')">' + ic('x', 12) + '</button>' : '<span></span>') + '</div>'; }).join('');
    var tot = document.getElementById('ivTot'); if (tot) tot.textContent = money2(t, 'USD'); }
  W.lvIvL = function (i, k, v) { IVN.lines[i][k] = v; var t = 0; IVN.lines.forEach(function (l) { t += (Number(l.q) || 0) * (Number(l.u) || 0); }); var tot = document.getElementById('ivTot'); if (tot) tot.textContent = money2(t, 'USD'); };
  W.lvIvLine = function () { IVN.lines.push({ d: '', q: '1', u: '' }); ivLinesDraw(); };
  W.lvIvLDel = function (i) { IVN.lines.splice(i, 1); ivLinesDraw(); };
  W.lvIvWho = function (k) { IVN.who = k; ['c', 's', 'a'].forEach(function (x) { var el = document.getElementById('ivW' + x); if (el) el.hidden = k.charAt(0) !== x; }); };
  W.lvIvDraft = function () { var er = document.getElementById('lvSheetErr'); if (er) er.textContent = ''; ivSave(false, function () { var s = document.getElementById('lvSheet'); if (s) s.remove(); }).catch(function (x) { if (er) er.textContent = typeof x === 'string' ? x : errText(x); }); };
  /* 1.11.55: edit a draft invoice: lines, due date, memo, bill-to (issued invoices stay locked: adjustments or void) */
  var IVE = { lines: [] };
  W.lvIvEdit = function (id) { api('GET', '/invoices/' + id).then(function (r) { var x = r.invoice; cl(); var sh0 = document.getElementById('lvSheet'); if (sh0) sh0.remove(); /* 1.11.56: the side panel closes so the Edit window is in front */
      IVE = { id: id, version: x.version, lines: (x.lines || []).map(function (l) { return { d: l.description, q: l.quantity, u: String(l.unitPrice || '0').replace(/[^0-9.\-]/g, ''), t: l.taxable, b: l.bookingId, s: l.supplierId }; }) };
      if (!IVE.lines.length) IVE.lines.push({ d: '', q: '1', u: '' });
      dlg('Edit draft invoice', '<div id="iveL"></div><button type="button" class="btn o s" onclick="lvIveLine()" style="margin-top:6px">+ Add line</button>' +
        '<div class="lv-2col">' + fld('iveD', 'Due date', x.dueDate || '', 'type="date"') + fld('iveN', 'Bill to (name)', x.billToName || '', 'maxlength="190"') + '</div>' + fld('iveE', 'Send to (email)', x.billToEmail || '', 'type="email" maxlength="190"') +
        '<div><label for="iveM">Memo</label><textarea id="iveM" rows="3" maxlength="5000">' + e(x.notes || '') + '</textarea></div>', 'Save draft', function () {
          var lines = IVE.lines.filter(function (l) { return (l.d || '').trim() || Number(l.u); }).map(function (l) { return { description: (l.d || '').trim(), quantity: String(l.q || '1'), unitPrice: String(l.u || '0'), taxable: !!l.t, bookingId: l.b || null, supplierId: l.s || null }; });
          if (!lines.length) { toast('Add at least one line item.'); return; } if (lines.some(function (l) { return !l.description; })) { toast('Every line needs a description.'); return; }
          api('PUT', '/invoices/' + id, { version: IVE.version, lines: lines, dueDate: val2('iveD') || null, billToName: val2('iveN') || null, billToEmail: val2('iveE') || null, notes: (document.getElementById('iveM') || {}).value || '' })
            .then(function () { cl(); if (typeof ivDrop === 'function') ivDrop(); toast('Draft invoice saved'); draw(); if (W.lvIvOpen) W.lvIvOpen(id); }).catch(function (y) { toast(errText(y)); }); });
      iveDraw(); }).catch(function (y) { toast(errText(y)); }); };
  function iveDraw() { var box = document.getElementById('iveL'); if (!box) return;
    box.innerHTML = '<label>Line items</label>' + IVE.lines.map(function (l, i) { return '<div class="row" style="gap:6px;margin-bottom:6px"><input aria-label="Description" style="flex:3" value="' + e(l.d || '') + '" oninput="lvIveSet(' + i + ',\'d\',this.value)"><input aria-label="Quantity" style="flex:0 0 70px" type="number" min="0.01" step="0.01" value="' + e(l.q || '1') + '" oninput="lvIveSet(' + i + ',\'q\',this.value)"><input aria-label="Price" style="flex:0 0 110px" type="number" step="0.01" value="' + e(l.u || '') + '" oninput="lvIveSet(' + i + ',\'u\',this.value)"><button class="btn o s" type="button" aria-label="Remove line" onclick="lvIveDel(' + i + ')">✕</button></div>'; }).join(''); }
  W.lvIveSet = function (i, k, v) { if (IVE.lines[i]) IVE.lines[i][k] = v; };
  W.lvIveLine = function () { IVE.lines.push({ d: '', q: '1', u: '' }); iveDraw(); };
  W.lvIveDel = function (i) { IVE.lines.splice(i, 1); if (!IVE.lines.length) IVE.lines.push({ d: '', q: '1', u: '' }); iveDraw(); };
  function ivSave(issue, close) {
    var body = { recipientType: IVN.who, currency: 'USD', dueDate: val2('ivD'), notes: (document.getElementById('ivM') || {}).value || '', billToEmail: val2('ivE'),
      lines: IVN.lines.filter(function (l) { return (l.d || '').trim() || Number(l.u); }).map(function (l) { return { description: (l.d || '').trim(), quantity: String(l.q || '1'), unitPrice: String(l.u || '0'), taxable: false }; }) };
    if (!body.lines.length) return Promise.reject('Add at least one line item.');
    if (body.lines.some(function (l) { return !l.description; })) return Promise.reject('Every line needs a description.');
    if (IVN.who === 'client') { if (val2('ivT')) body.tripId = Number(val2('ivT')); if (val2('ivC')) body.contactId = Number(val2('ivC')); if (!body.tripId && !body.contactId) return Promise.reject('Choose the trip or the client to bill.'); }
    if (IVN.who === 'supplier') { var sn = val2('ivS').toLowerCase(), s = (W.__ivSups || []).find(function (x) { return x.name.toLowerCase() === sn; }); if (!s) return Promise.reject('Choose a supplier from the list.'); body.supplierId = s.id; }
    if (IVN.who === 'agent') { if (!val2('ivA')) return Promise.reject('Choose the agent to bill.'); body.agentUserId = Number(val2('ivA')); }
    return api('POST', '/invoices', body).then(function (r) { var inv = r.invoice; return issue ? api('POST', '/invoices/' + inv.id + '/issue', { dueDate: body.dueDate }).then(function (x) { return x.invoice; }) : inv; })
      .then(function (inv) { close(); ivDrop(); toast(issue ? 'Invoice ' + inv.number + ' issued' : 'Draft saved'); draw(); W.lvIvOpen(inv.id); }); }

  /* One invoice: details, issue, record payment, print or save as PDF, email draft, void */
  W.lvIvOpen = function (id) { api('GET', '/invoices/' + id).then(function (r) { var x = r.invoice, s = IV_ST[x.status] || [x.status, ''], draft = x.storedStatus === 'draft', open = ['issued', 'partially_paid'].indexOf(x.storedStatus) >= 0;
    var kv = function (k, v) { return v ? '<div class="lv-ivkv"><span class="mu">' + k + '</span><span>' + v + '</span></div>' : ''; };
    var html = '<div class="row" style="justify-content:space-between;align-items:center"><span>' + pill(s[0], s[1]) + (x.kind === 'commission' ? ' ' + pill('Commission', 'info') : '') + '</span><a class="btn o s" href="./api/invoices/' + x.id + '/print" target="_blank" rel="noopener">Print or save as PDF</a></div>' +
      kv('Bill to', e(x.billToName || '—') + ' <span class="lv-small mu">(' + e(IV_WHO[x.recipientType] || 'Client') + ')</span>') + kv('Email', e(x.billToEmail || '')) + kv('Trip', e(x.tripName || '')) + kv('Booking', e(x.bookingConfirmation || '')) +
      kv('Issued', x.issueDate ? fdate(x.issueDate) : 'Not yet') + kv('Due', x.dueDate ? fdate(x.dueDate) : '—') +
      '<div class="tw"><table class="t2"><thead><tr><th>Description</th><th class="lv-num">Qty</th><th class="lv-num">Amount</th></tr></thead><tbody>' + (x.lines || []).map(function (l) { return '<tr><td>' + e(l.description) + '</td><td class="lv-num">' + e(l.quantity) + '</td><td class="lv-num">' + e(money2(l.lineTotal, x.currency)) + '</td></tr>'; }).join('') +
      '<tr><td colspan="2"><b>Total</b></td><td class="lv-num"><b>' + e(money2(x.total, x.currency)) + '</b></td></tr><tr><td colspan="2">Paid</td><td class="lv-num">' + e(money2(x.amountPaid, x.currency)) + '</td></tr><tr><td colspan="2"><b>Balance due</b></td><td class="lv-num"><b>' + e(money2(x.balance, x.currency)) + '</b></td></tr></tbody></table></div>' +
      ((x.payments || []).length ? '<div><label>Payments</label>' + x.payments.map(function (p) { return '<div class="lv-ivkv"><span>' + fdate(p.receivedOn) + ' · ' + e((IV_PM.find(function (m) { return m[0] === p.method; }) || [0, p.method])[1]) + (p.reference ? ' · ' + e(p.reference) : '') + '</span><span>' + e(money2(p.amount, x.currency)) + (p.status === 'reversed' ? ' ' + pill('Reversed', '') : (can('finance.void') ? ' <button class="btn o s" onclick="lvIvRev(' + p.id + ',' + x.id + ')">Reverse</button>' : '')) + '</span></div>'; }).join('') + '</div>' : '') +
      (x.notes ? '<p class="mu" style="white-space:pre-wrap">' + e(x.notes) + '</p>' : '') + (x.kind === 'commission' ? '<p class="lv-small mu">A payment recorded here is added to the booking\'s commission received (Back office › Commission › Statements).</p>' : '');
    var foot = (draft && can('finance.invoice') ? '<button class="btn o" type="button" onclick="lvIvEdit(' + x.id + ')">Edit</button>' : '') + /* 1.11.55 */ (open && x.billToEmail ? '<button class="btn o" type="button" onclick="lvIvMail(' + x.id + ')">Email (draft)</button>' : '') + (x.storedStatus !== 'void' && !(x.payments || []).some(function (p) { return p.status === 'recorded'; }) && can('finance.void') && !draft ? '<button class="btn o" type="button" onclick="lvIvVoid(' + x.id + ')">Void</button>' : '');
    sheet((/^DRAFT-/.test(x.number) ? 'Draft invoice' : 'Invoice ' + x.number), html, draft ? 'Issue invoice' : (open && can('finance.record') ? 'Record payment' : 'Close'), function (close) {
      if (draft) return api('POST', '/invoices/' + x.id + '/issue', { dueDate: x.dueDate || ivDay(14) }).then(function (r2) { close(); ivDrop(); toast('Invoice ' + r2.invoice.number + ' issued'); draw(); W.lvIvOpen(x.id); });
      if (open && can('finance.record')) { close(); W.lvIvPayRec(x); return; } close(); }, foot); }).catch(function (er) { toast(errText(er)); }); };
  W.lvIvPayRec = function (x) { sheet('Record payment · ' + x.number, '<div class="lv-2col"><div><label for="rpA">Amount</label><div class="lv-money"><span aria-hidden="true">$</span><input id="rpA" type="number" min="0.01" step="0.01" inputmode="decimal" value="' + e(Number(x.balance).toFixed(2)) + '"></div></div>' + fld('rpD', 'Date received', ivDay(0), 'type="date"') + '</div>' +
      '<div><label for="rpM">Method</label><select id="rpM">' + optH(IV_PM, 'bank_transfer') + '</select></div>' + fld('rpR', 'Reference (optional)', '', 'maxlength="100" placeholder="Check number or transfer reference"', 'Never type card or full account numbers.') +
      (x.kind === 'commission' ? '<p class="lv-small mu">This also records the amount as commission received on booking ' + e(x.bookingConfirmation || '') + '.</p>' : '') + '<p class="lv-small mu">Record only: LTI does not move money.</p>', 'Record payment', function (close) {
        return api('POST', '/payments', { invoiceId: x.id, amount: val2('rpA'), receivedOn: val2('rpD'), method: val2('rpM'), reference: val2('rpR') }).then(function () { close(); ivDrop(); drop('acc', 'accSt'); toast('Payment recorded'); draw(); W.lvIvOpen(x.id); }); }); };
  W.lvIvRev = function (pid, iid) { var reason = prompt('Why is this payment being reversed?'); if (!reason) return; api('POST', '/payments/' + pid + '/reverse', { reason: reason }).then(function () { ivDrop(); drop('acc', 'accSt'); toast('Payment reversed'); draw(); W.lvIvOpen(iid); }).catch(function (x) { toast(errText(x)); }); };
  W.lvIvVoid = function (id) { var reason = prompt('Why is this invoice being voided?'); if (!reason) return; api('POST', '/invoices/' + id + '/void', { reason: reason }).then(function () { var s = document.getElementById('lvSheet'); if (s) s.remove(); ivDrop(); toast('Invoice voided'); draw(); }).catch(function (x) { toast(errText(x)); }); };
  W.lvIvMail = function (id) { api('GET', '/invoices/' + id).then(function (r) { var x = r.invoice, set = (store.sett && store.sett.data && store.sett.data.agency) || {};
      return api('POST', '/emails', { to: x.billToEmail, tripId: x.tripId || undefined, subject: 'Invoice ' + x.number + ' from ' + (set.name || 'Luxury Travel Institute'), body: 'Hello,\n\nPlease find invoice ' + x.number + ' for ' + money2(x.balance, x.currency) + ', due ' + (x.dueDate || '') + '.\n' + (x.kind === 'commission' ? 'It is for the commission on booking ' + (x.bookingConfirmation || '') + '.\n' : '') + '\nPayment instructions are on the invoice (attach it as a PDF from "Print or save as PDF").\n\nThank you,\n' + (me().fullName || me().full_name || '') }); })
    .then(function (r) { toast('Email draft created in Emails. Attach the PDF and send it from there.'); if (r && r.email && W.cmEmail) W.cmEmail(r.email.id); }).catch(function (x) { toast(errText(x)); }); };

  /* Back office › Commission invoices */
  function cominvPage() {
    if (!can('finance.view')) return hd('Commission invoices') + emp('lock', 'Restricted for your role', 'Your role does not include finance access.');
    var s = ivSet();
    return view(s, function (st) {
      if (!st.ready) return hd('Commission invoices') + emp('file', 'One database update is needed', 'The owner can apply it in Back office › Settings › System check › Apply database updates.');
      if (!st.commissionInvoicing) return hd('Commission invoices') + emp('file', 'Allow members to invoice suppliers for commission', 'Once enabled, members can send invoices to suppliers for bookings they\'ve made.', st.canEdit ? '<button class="btn o" onclick="lvCiOn(true)">Enable commission invoicing</button>' : '<p class="mu">Ask the owner to turn it on.</p>');
      var btns = (st.canEdit ? menu('cimore', [['Turn off commission invoicing', 'lvCiOn(false)'], ['Manage payment instructions', 'lvIvPay()']]) : '') + (can('finance.invoice') ? '<button class="btn" onclick="lvCiNew()">Create commission invoice</button>' : '');
      var tabs = '<nav class="lv-tabs" aria-label="Commission invoice sections">' + ['Invoices', 'Bookings to invoice'].map(function (t) { return '<button class="' + (IV.ctab === t ? 'on' : '') + '"' + (IV.ctab === t ? ' aria-current="page"' : '') + ' onclick="lvCiTab(\'' + t + '\')">' + t + '</button>'; }).join('') + '</nav>';
      var warn = st.hasPaymentInstructions ? '' : '<div class="lv-note" role="status">Add payment instructions before invoicing suppliers. <button class="btn o s" onclick="lvIvPay()">Manage payment instructions</button></div>';
      if (IV.ctab === 'Invoices') return hd('Commission invoices', btns) + tabs + warn + view(load('cilist', '/invoices?kind=commission&perPage=200', 30000), function (d) { return ivRows(d.items || [], true); });
      return hd('Commission invoices', btns) + tabs + warn + view(load('cibk', '/commission-invoices/bookings', 30000), function (d) { var it = (d.items || []).filter(function (x) { return x.canInvoice; });
        if (!it.length) return emp('dollar', 'Nothing to invoice', 'Every booking\'s expected commission is received or already invoiced. Bookings need a supplier and an expected commission.');
        return '<div class="cd" style="margin-top:12px"><div class="tw"><table class="t2"><thead><tr><th>Supplier</th><th>Client</th><th>Start date</th><th>Conf #</th><th class="lv-num">Expected</th><th class="lv-num">Received</th><th class="lv-num">Still owed</th><th></th></tr></thead><tbody>' +
          it.map(function (x) { return '<tr><td>' + e(x.supplierName || '—') + '</td><td>' + e(x.clientName || '—') + '</td><td>' + (x.startDate ? fdate(x.startDate) : '—') + '</td><td>' + e(x.confirmationNumber || x.reference || '—') + '</td><td class="lv-num">' + e(money2(x.expected, x.currency)) + '</td><td class="lv-num">' + e(money2(x.received, x.currency)) + '</td><td class="lv-num"><b>' + e(money2(x.due, x.currency)) + '</b></td><td>' + (can('finance.invoice') ? '<button class="btn o s" onclick="lvCiNew(' + x.id + ')">Invoice</button>' : '') + '</td></tr>'; }).join('') + '</tbody></table></div></div>'; }); }); }
  W.lvCiTab = function (t) { IV.ctab = t; draw(); };
  W.lvCiOn = function (on) { if (!on && !confirmText('Turn off commission invoicing? Existing commission invoices stay.')) return; api('PUT', '/invoicing/commission-invoicing', { enabled: !!on }).then(function (d) { store.ivset = { path: '/invoicing/settings', data: d, at: Date.now() }; toast(on ? 'Commission invoicing is on' : 'Commission invoicing is off'); draw(); }).catch(function (x) { toast(errText(x)); }); };
  function confirmText(t) { try { return window.confirm(t); } catch (x) { return false; } }
  W.lvCiNew = function (bid) { var st = (store.ivset || {}).data || {}; if (!st.hasPaymentInstructions) { toast('Add payment instructions first'); W.lvIvPay(); return; }
    if (!st.numbering || !st.numbering.set) { W.lvIvNum(function () { W.lvCiNew(bid); }); return; }
    var b = load('cibk', '/commission-invoices/bookings', 30000); if (!b.data && !b.error) { setTimeout(function () { W.lvCiNew(bid); }, 300); return; }
    var it = ((b.data || {}).items || []).filter(function (x) { return x.canInvoice; }); if (!it.length) { toast('Nothing to invoice: every expected commission is received or already invoiced'); return; }
    var pick = it.find(function (x) { return x.id === bid; }) || it[0];
    W.__ciB = it; sheet('Create commission invoice', '<div><label for="ciB">Booking</label><select id="ciB" onchange="lvCiPick(this.value)">' + it.map(function (x) { return '<option value="' + x.id + '"' + (x.id === pick.id ? ' selected' : '') + '>' + e((x.supplierName || '') + ' · ' + (x.confirmationNumber || x.reference || '') + ' · ' + (x.clientName || x.tripName || '')) + '</option>'; }).join('') + '</select></div>' +
      '<div id="ciInfo"></div><div class="lv-2col"><div><label for="ciA">Amount</label><div class="lv-money"><span aria-hidden="true">$</span><input id="ciA" type="number" min="0.01" step="0.01" inputmode="decimal"></div></div>' + fld('ciD', 'Due date', ivDay(30), 'type="date"') + '</div>' +
      '<div><label for="ciM">Memo (optional)</label><textarea id="ciM" rows="3" maxlength="5000" placeholder="e.g. Please remit commission for this sailing"></textarea></div><p class="lv-small mu">Billed to the booking\'s supplier with your payment instructions. Issuing gives it the next invoice number.</p>', 'Issue invoice', function (close) {
        return api('POST', '/commission-invoices', { bookingId: Number(val2('ciB')), amount: val2('ciA'), dueDate: val2('ciD'), notes: (document.getElementById('ciM') || {}).value || '' }).then(function (r) { close(); ivDrop(); IV.ctab = 'Invoices'; toast('Commission invoice ' + r.invoice.number + ' issued to ' + (r.invoice.billToName || 'the supplier')); draw(); W.lvIvOpen(r.invoice.id); }); });
    W.lvCiPick(pick.id); };
  W.lvCiPick = function (id) { var x = (W.__ciB || []).find(function (b) { return String(b.id) === String(id); }); if (!x) return; var a = document.getElementById('ciA'); if (a) a.value = Number(x.due).toFixed(2);
    var i = document.getElementById('ciInfo'); if (i) i.innerHTML = '<div class="lv-ivkv"><span class="mu">Supplier</span><span>' + e(x.supplierName || '—') + '</span></div><div class="lv-ivkv"><span class="mu">Travel</span><span>' + (x.startDate ? fdate(x.startDate) : '—') + (x.endDate ? ' – ' + fdate(x.endDate) : '') + '</span></div><div class="lv-ivkv"><span class="mu">Expected · received · invoiced</span><span>' + e(money2(x.expected, x.currency)) + ' · ' + e(money2(x.received, x.currency)) + ' · ' + e(money2(x.invoiced, x.currency)) + '</span></div>'; };
  Pg.invoices = invoicesPage; Pg.cominv = cominvPage; try { ICN.invoices = ICN.invoices || 'file'; ICN.cominv = 'file'; } catch (x) { }
  /* The Back office menu, in Tern's order. A step after sign-in rebuilds it, so it is set again before each draw. */
  W.lvNavFix = function () { try { var bo = N.find(function (n) { return n[0] === 'bo'; }); if (!bo) return; var set = bo[3].find(function (g) { return g[0] === 'Settings'; });
      var want = [['General', [['dashboard', 'Dashboard'], ['suppliers', 'Suppliers'], ['bookings', 'Bookings'], ['cominv', 'Commission invoices'], ['bocomm', 'Commission']]], ['Accounting', [['invoices', 'Invoices'], ['payments', 'Payments']]]];
      if (JSON.stringify(bo[3].slice(0, 2)) !== JSON.stringify(want)) bo[3] = want.concat(set ? [set] : []); } catch (x) { } };
  Pg.bocomm = accountingPage; try { ICN.bocomm = 'dollar'; } catch (x) { }
  setTimeout(function () { try { W.__lvHubBind(); } catch (x) { } }, 0);
  (function () { var bo = N.find(function (n) { return n[0] === 'bo'; }); if (!bo) return; var g = bo[3].find(function (x) { return x[0] === 'General'; }); if (!g || g[1].some(function (i) { return i[0] === 'bocomm'; })) return;
    var at = g[1].findIndex(function (i) { return i[0] === 'bookings'; }); g[1].splice(at < 0 ? g[1].length : at + 1, 0, ['bocomm', 'Commission']); })();

  /* ============================================================ wiring */
  /* Page through long tables so pages do not scroll; page size follows the window height. */
  W.applyPaging = function () {
    var size = fit(availH() - 230, 41, 6, 40);
    document.querySelectorAll('#m table').forEach(function (t, ti) {
      if (t.closest('[data-nopaging]') || t.hasAttribute('data-nopaging')) return;
      var b = t.tBodies[0]; if (!b) return;
      var rows = [].slice.call(b.rows).filter(function (r) { return r.style.display !== 'none' || r.dataset.pgHidden; });
      if (rows.length <= size) return;
      var key = S.pg + ':' + ti; X.ui = X.ui || {}; X.ui.pgs = X.ui.pgs || {};
      var n = Math.ceil(rows.length / size), p = Math.min(X.ui.pgs[key] || 1, n);
      rows.forEach(function (r, i) { var show = i >= (p - 1) * size && i < p * size; r.dataset.pgHidden = show ? '' : '1'; r.style.display = show ? '' : 'none'; });
      var box = t.closest('.cd') || t.closest('.tw') || t, ctl = box.nextElementSibling;
      if (!ctl || !ctl.classList.contains('pgx')) { ctl = document.createElement('div'); ctl.className = 'pgx'; box.after(ctl); }
      ctl.innerHTML = '<span class="mu">Showing ' + ((p - 1) * size + 1) + '–' + Math.min(p * size, rows.length) + ' of ' + rows.length + '</span><div class="row"><button class="btn o s" aria-label="Previous page" ' + (p <= 1 ? 'disabled' : '') + ' onclick="X.ui.pgs[\'' + key + '\']=' + (p - 1) + ';draw()">←</button><b class="pnum">' + p + ' / ' + n + '</b><button class="btn o s" aria-label="Next page" ' + (p >= n ? 'disabled' : '') + ' onclick="X.ui.pgs[\'' + key + '\']=' + (p + 1) + ';draw()">→</button></div>';
    });
  };

  /* Library sidebar entries named as in Tern. */
  (function () { var li = N.find(function (n) { return n[0] === 'li'; }); if (!li) return;
    li[3].forEach(function (g) { g[1].forEach(function (i) { if (i[0] === 'libau') i[1] = 'Automations'; if (i[0] === 'libwf') i[1] = 'Workflows'; }); }); })();

  /* Deep links (1.5.0): every open trip or contact has its own address that can be bookmarked, shared with a colleague or
   * reopened after a reload: #trip/12, #itinerary/12, #portal/12, #contact/5. Trip pages light up Trips, not Back office. */
  ALIAS.itinerary = 'trips'; ALIAS.portal = 'trips'; ALIAS.preview = 'trips';
  var REC = { trip: ['cur', 'trip', 'd'], itinerary: ['cur', 'itinerary', 'd'], portal: ['cur', 'portal', 'd'], client: ['cc', 'contact', 'dc'] };
  function recHash(p) { var r = REC[p]; if (!r || !S[r[0]]) return null; var id = String(S[r[0]]); return '#' + r[1] + '/' + encodeURIComponent(id.indexOf(r[2]) === 0 && /^\d+$/.test(id.slice(r[2].length)) ? id.slice(r[2].length) : id); }
  var baseGo = W.go;
  W.go = function (p) { var out = baseGo.apply(this, arguments); var h = recHash(p); if (h && location.hash !== h) try { history.replaceState(null, '', h); } catch (x) { } return out; };
  function openFromHash() {
    var m = /^#(trip|itinerary|portal|contact)\/([^/?]+)$/.exec(location.hash); if (!m) return true;
    var pg = m[1] === 'contact' ? 'client' : m[1], r = REC[pg], raw = decodeURIComponent(m[2]), id = /^\d+$/.test(raw) ? r[2] + raw : raw;
    var found = pg === 'client' ? (typeof cbyid === 'function' && cbyid(id)) : (typeof tripById === 'function' && tripById(id));
    if (!found) { if (pg !== 'client' && /^\d+$/.test(raw)) tripLookup(raw, pg); return pg === 'client' ? false : true; } // 1.11.48: look the trip up instead of leaving the last one on screen
    if (S[r[0]] === id && S.pg === pg) return true;
    S[r[0]] = id; baseGo(pg); try { history.replaceState(null, '', recHash(pg)); } catch (x) { }
    return true;
  }
  /* 1.11.48: a trip that is not in the list yet (just created, archived, or someone else's) is asked from the server; one that does not exist
   * shows "Trip not found" instead of the trip that was open before. */
  var TLOOK = {};
  function tripLookup(raw, pg) { if (TLOOK[raw]) return; TLOOK[raw] = 1;
    api('GET', '/trips/' + raw).then(function () { return W.__ltiReloadTrips ? W.__ltiReloadTrips() : null; }).then(function () { delete TLOOK[raw];
        if (typeof tripById === 'function' && tripById('d' + raw)) { S[REC[pg][0]] = 'd' + raw; baseGo(pg); } else tripNotFound(raw, 'This trip is not in your trip list (it may be archived or belong to someone else).'); },
      function () { delete TLOOK[raw]; tripNotFound(raw, 'There is no trip #' + raw + ', or you do not have access to it.'); }); }
  function tripNotFound(raw, why) { S.cur = null; baseGo('trips'); setTimeout(function () { var m = document.getElementById('m'); if (!m) return; var x = document.createElement('div'); x.className = 'cd'; x.setAttribute('role', 'alert'); x.style.cssText = 'padding:14px 16px;margin:10px 0;border-left:4px solid #e0a800';
      x.innerHTML = '<b>Trip not found</b><p class="mu" style="margin:4px 0 0">' + e(why) + '</p>'; m.insertBefore(x, m.firstChild); }, 60); try { history.replaceState(null, '', '#trips'); } catch (x) { } }
  /* The trips and contacts arrive a moment after sign-in, so a pasted link waits for them (up to 30 s). */
  function waitAndOpen() { var n = 0; (function tryOpen() { if (openFromHash() || ++n > 60) { if (n > 60) toast('That trip or contact could not be found. It may have been archived, or you may not have access.'); return; } setTimeout(tryOpen, 500); })(); }
  W.addEventListener('hashchange', function () { if (/^#(trip|itinerary|portal|contact)\//.test(location.hash)) waitAndOpen(); });
  /* The shell may replace the address while signing in; the bundle saves the address it was opened with in __LTI_HASH0. */
  var DL = /^#(trip|itinerary|portal|contact)\//, h0 = W.__LTI_HASH0; W.__LTI_HASH0 = null;
  if (h0 && DL.test(h0) && !DL.test(location.hash)) try { history.replaceState(null, '', h0); } catch (x) { }
  if (DL.test(location.hash)) waitAndOpen();

  Pg.dashboard = dashboard;
  Pg.libit = itineraries;
  Pg.libt = itineraries;
  Pg.libph = photosPage;

  /* After every draw: render the chart at its real size and close menus on outside click. */
  var baseDraw = W.draw;

  /* ---- 1.11.2: figures and wording that must match the server ---- */
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function fmtIso(v) { var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(v); if (!m) return v; var d = MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1];
    if (m[4]) { var hh = +m[4], ap = hh < 12 ? 'AM' : 'PM'; d += ', ' + ((hh % 12) || 12) + ':' + m[5] + ' ' + ap; } return d; }
  function money2(v, ccy) { var n = Number(v || 0); try { return n.toLocaleString('en-US', { style: 'currency', currency: ccy || 'USD' }); } catch (x) { return '$' + n.toFixed(2); } }
  function v112Draw() { var m = document.getElementById('m'); if (!m) return;
    // the "?" marker next to Invoices in the side menu
    document.querySelectorAll('.sb a, #sb a').forEach(function (a) { if (/Invoices/.test(a.textContent)) a.querySelectorAll('span, b, i, em, small').forEach(function (x) { if (x.textContent.trim() === '?') x.remove(); }); });
    // one date format (Nov 13, 2026) and capitalised call direction on the older table pages
    if (['tasks', 'callhist', 'calls', 'contacts', 'docs', 'lcontact'].indexOf(S.pg) >= 0) m.querySelectorAll('td, .lv-li-s small, time').forEach(function (td) { if (td.childElementCount) return; var t = td.textContent.trim();
      if (/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/.test(t)) { td.textContent = fmtIso(t); td.title = t; } else if (t === 'outbound' || t === 'inbound') td.textContent = t.charAt(0).toUpperCase() + t.slice(1); });
    // suppliers without a commission rate
    if (S.pg === 'suppliers') m.querySelectorAll('td').forEach(function (td) { if (td.childElementCount === 0 && td.textContent.trim() === '%') td.textContent = '—'; });
    // dashboard Tasks card: the list holds the tasks due soonest, the header counts all open tasks
    if (S.pg === 'dashboard') m.querySelectorAll('.lv-card, .cd').forEach(function (c) { var h = c.querySelector('header, .lv-ch'); if (!h || !/^Tasks/.test(h.textContent.trim())) return;
      c.querySelectorAll('small, span, p, div').forEach(function (x) { if (x.childElementCount === 0 && /^Showing \d+–\d+ of \d+ tasks$/.test(x.textContent.trim())) x.textContent = x.textContent.trim().replace(/ of (\d+) tasks$/, ' of the $1 due soonest'); }); });
    if (S.pg === 'trip') tripFigures(m);
    if (S.pg === 'libit' || S.pg === 'libph') m.querySelectorAll('td').forEach(function (td) { if (td.childElementCount) return; var x = td.textContent.trim(); if (/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/.test(x)) { td.title = x; td.textContent = fmtIso(x); } });
    // calendar chips: full title on hover
    if (S.pg === 'calendar') m.querySelectorAll('a.cev').forEach(function (c) { if (!c.title) c.title = c.textContent.trim(); });
    // Photos page tab name
    if (S.pg === 'libph') m.querySelectorAll('button, a').forEach(function (b) { if (b.childElementCount === 0 && b.textContent.trim() === 'My templates') b.textContent = 'My photos'; });
    // Forms tab with no forms: say so and offer to create one
    if (S.pg === 'forms' && (!S.tab || S.tab.fm !== 'Responses') && !m.querySelector('table, .lv-empty, .emp, .fcard, [onclick*="frOpen"], [onclick*="X.ui.form"]') && !document.getElementById('lvFormsEmpty')) {
      var em = document.createElement('div'); em.id = 'lvFormsEmpty'; em.className = 'cd lv-empty-card';
      em.innerHTML = '<div class="lv-empty">' + ic('file', 18) + '<b>No forms yet</b><p>Build an intake form, share its link, and responses arrive here.</p>' + (can('forms.manage') ? '<button class="btn" onclick="frNew()">+ New form</button>' : '') + '</div>'; m.appendChild(em); }
    // Library itinerary page: hide a price that was never set; the Day picture uses the cover photo or a calm placeholder
    if (S.pg === 'lvtprev' || S.pg === 'lvtpl') { m.querySelectorAll('b, span, div, td').forEach(function (x) { if (x.childElementCount === 0 && /^\$0\.00( per person)?$/.test(x.textContent.trim())) { var row = x.closest('.tp-price, .lv-price, tr, li') || x; row.style.display = 'none'; } });
      m.querySelectorAll('.tp-map, .tp-daymap, [class*=mapph], img[src*="map"]').forEach(function (x) { if (!x.dataset.v112) { x.dataset.v112 = 1; x.classList.add('lv-calm-ph'); } }); }
  }
  /* Trip overview: value, paid, balance, commission, open tasks and client come from the server (bookings, Viking statement, tasks). */
  function tripFigures(m) { var t = (S.trips || []).find(function (x) { return x.id === S.cur; }); if (!t || !t.db) return;
    var st = load('tsum' + t.db, '/trips/' + t.db + '/summary', 30000); if (!st.data) return; var d = st.data;
    m.querySelectorAll('.k').forEach(function (k) { var lab = k.querySelector('span'), val = k.querySelector('b'), sub = k.querySelector('small'); if (!lab || !val) return; var L0 = lab.textContent.trim();
      if (L0 === 'Trip value') val.textContent = money2(d.value, d.currency);
      else if (L0 === 'Paid') { val.textContent = money2(d.paid, d.currency); if (sub) sub.textContent = 'of ' + money2(d.value, d.currency) + ' · ' + money2(d.balance, d.currency) + ' due' + (d.finalPaymentDate ? ' ' + fmtIso(d.finalPaymentDate) : ''); }
      else if (L0 === 'Expected commission') { val.textContent = money2(d.commissionExpected, d.currency); if ((W.__LTI_USER || {}).role === 'owner' && !k.querySelector('.lv-cmed')) lab.insertAdjacentHTML('beforeend', ' <button class="btn o s lv-cmed" style="margin-left:6px" onclick="lvCommEdit(' + t.db + ')">Change %</button>'); if (sub) sub.textContent = money2(d.commissionReceived, d.currency) + ' received' + (d.advisorShare != null ? ' · ' + ((d.advisors || []).join(', ') || 'advisor') + ' ' + d.advisorSharePct + '%: ' + money2(d.advisorShare, d.currency) : ''); }
      else if (L0 === 'Open tasks' && d.openTasks != null) { val.textContent = String(d.openTasks); if (sub) sub.textContent = d.overdueTasks ? d.overdueTasks + ' overdue' : 'none overdue'; }
      else if (L0 === 'Balance due') val.textContent = money2(d.balance, d.currency); });
    /* 1.11.30: the Financial overview panel shows the same figures (it read the prototype's empty payment list) */
    m.querySelectorAll('.cd').forEach(function (c) { var h = c.querySelector('header h2, h2'); if (!h) return; var ht = h.textContent.trim();
      if (ht === 'Financial overview') c.querySelectorAll('.row, div, tr').forEach(function (r) { if (r.children.length !== 2) return; var lab = r.children[0].textContent.trim();
        var v = { 'Booked total': d.value, 'Collected': d.paid, 'Balance due': d.balance, 'Commission expected': d.commissionExpected, 'Expected commission': d.commissionExpected }[lab]; if (v != null) r.children[1].textContent = money2(v, d.currency);
        // 1.11.37: owners change the commission % here
        if (/^(Commission expected|Expected commission)$/.test(lab) && (W.__LTI_USER || {}).role === 'owner') r.children[1].insertAdjacentHTML('beforeend', ' <button class="btn o s lv-cmed" onclick="lvCommEdit(' + t.db + ')">Change %</button>'); });
      /* Next tasks: the trip's soonest open tasks (it read the prototype's empty task list) */
      if (/^Next tasks/.test(ht) && (d.openTasks || 0) > 0 && /No open tasks/.test(c.textContent) && !c.querySelector('.lv-nexttasks')) {
        var nt = load('tnext' + t.db, '/tasks?tripId=' + t.db + '&perPage=50', 30000); if (!nt.data) return;
        var open = (nt.data.items || []).filter(function (k) { return ['completed', 'archived'].indexOf(k.status) < 0 && !k.completedAt; }).sort(function (a, b) { return String(a.dueDate || '9').localeCompare(String(b.dueDate || '9')); }).slice(0, 5);
        if (!open.length) return; var body = c.querySelector('.bd') || c; var empty = [].slice.call(body.querySelectorAll('p, div, span')).find(function (x) { return x.childElementCount === 0 && /No open tasks/.test(x.textContent); });
        var ul = document.createElement('ul'); ul.className = 'lv-nexttasks'; ul.innerHTML = open.map(function (k) { return '<li><span class="lv-nt-t">' + e(k.title || '') + '</span><span class="mu lv-small">' + (k.dueDate ? fmtIso(k.dueDate) : 'No due date') + (k.assignedName ? ' · ' + e(k.assignedName) : '') + '</span></li>'; }).join('');
        if (empty) empty.replaceWith(ul); else body.appendChild(ul); } });
    if (d.client) m.querySelectorAll('dt, th, label, span, b').forEach(function (x) { if (x.childElementCount || x.textContent.trim() !== 'Client') return; var v = x.nextElementSibling; if (v && /^[–—-]?$/.test(v.textContent.trim())) { v.innerHTML = '<a class="lk" onclick="lcOpen(' + d.client.id + ')">' + e(d.client.name) + '</a>'; } }); }
  /* 1.11.37: owners set each booking's commission % (or amount) from the trip; the commission record and the advisor's share follow. */
  W.lvCommEdit = function (tid) { if ((W.__LTI_USER || {}).role !== 'owner') { toast('Only an owner can change the commission'); return; }
    api('GET', '/bookings?tripId=' + tid + '&perPage=50').then(function (r) { var bs = (r.items || []).filter(function (b) { return b.status !== 'cancelled'; });
      if (!bs.length) { toast('This trip has no bookings yet'); return; }
      dlg('Commission for this trip', '<p class="mu lv-small">Type the commission % for each booking (or the amount if Viking gives a dollar figure). Only owners can change this.</p>' +
        bs.map(function (b) { return '<fieldset style="border:1px solid #dde3ec;border-radius:8px;padding:8px 12px;margin:0 0 10px"><legend class="lv-small"><b>' + e(b.confirmationNumber || ('Booking ' + b.id)) + '</b> · ' + e(b.supplierName || '') + ' · ' + money2(b.amount, b.currency) + '</legend>' +
          '<div class="lv-2col"><div><label for="cmr' + b.id + '">Commission %</label><input id="cmr' + b.id + '" type="number" min="0" max="100" step="0.01" value="' + (b.commissionRate == null ? '' : b.commissionRate) + '" oninput="lvCommCalc(' + b.id + ',' + Number(b.amount || 0) + ',\'' + e(b.currency || 'USD') + '\',\'r\')"></div>' +
          '<div><label for="cma' + b.id + '">Commission amount</label><input id="cma' + b.id + '" type="number" min="0" step="0.01" value="' + (b.commissionExpected || '') + '" oninput="lvCommCalc(' + b.id + ',' + Number(b.amount || 0) + ',\'' + e(b.currency || 'USD') + '\',\'a\')"></div></div>' +
          '<p class="mu lv-small" id="cmx' + b.id + '" style="margin:4px 0 0">Now: ' + (b.commissionRate == null ? '' : b.commissionRate + '% · ') + money2(b.commissionExpected || 0, b.currency) + '</p></fieldset>'; }).join(''),
        'Save', function () { var jobs = bs.map(function (b) { var rr = (document.getElementById('cmr' + b.id) || {}).value, aa = (document.getElementById('cma' + b.id) || {}).value;
            var body = W.__lvCmMode && W.__lvCmMode[b.id] === 'a' ? { amount: aa === '' ? null : Number(aa) } : { rate: rr === '' ? null : Number(rr) };
            if (body.rate === undefined && body.amount === undefined) return null; if (('rate' in body) && body.rate == (b.commissionRate == null ? null : Number(b.commissionRate)) && !(W.__lvCmMode && W.__lvCmMode[b.id])) return null;
            return api('PUT', '/bookings/' + b.id + '/commission', body); }).filter(Boolean);
          if (!jobs.length) { cl(); return; } Promise.all(jobs).then(function () { cl(); W.__lvCmMode = {}; toast('Commission saved'); drop('tsum' + tid); drop('tfin' + tid); draw(); }).catch(function (x) { toast(errText(x)); }); }); }).catch(function (x) { toast(errText(x)); }); };
  W.lvCommCalc = function (id, amt, ccy, from) { W.__lvCmMode = W.__lvCmMode || {}; W.__lvCmMode[id] = from; var r = document.getElementById('cmr' + id), a = document.getElementById('cma' + id), x = document.getElementById('cmx' + id);
    if (from === 'r' && r.value !== '' && amt > 0) a.value = (Math.round(amt * Number(r.value)) / 100).toFixed(2); else if (from === 'a' && a.value !== '' && amt > 0) r.value = (Math.round(Number(a.value) / amt * 10000) / 100).toFixed(2);
    if (x) x.textContent = 'New: ' + (r.value === '' ? '—' : r.value + '%') + ' · ' + money2(Number(a.value || 0), ccy); };
  W.draw = function () {
    if (W.lvNavFix) W.lvNavFix();
    baseDraw.apply(this, arguments);
    document.querySelectorAll('[title^="Demo clock"], .demo-tag').forEach(function (n) { n.remove(); }); // leftover demo control
    if (W.lvHideTip && W.__lvLastPg !== S.pg) W.lvHideTip(); W.__lvLastPg = S.pg; // 1.11.49: a chart tooltip goes away when the page changes
    wrapTsec(); prodData(); uiPolish(); v110Draw(); stNeedNotice(); stBusyLock(); v112Draw(); noPortal(); tplCheckCard();
    // 1.11.45: Settings › LTI credit rules, and the frontend version in the corner (compare with /api/health)
    if ((S.pg === 'settings' || S.pg === 'controls') && can('staff.manage')) { var m45 = document.getElementById('m'); if (m45 && !document.getElementById('lvCrCard')) { var cd45 = document.createElement('section'); cd45.id = 'lvCrCard'; cd45.className = 'cd'; cd45.style.cssText = 'padding:12px 16px;margin:12px 0';
      cd45.innerHTML = '<b>LTI credit rules</b><p class="mu lv-small" style="margin:4px 0 8px">LTI shipboard credit, new onboard booking credit and LTI FCV, used on imports when the Viking PDFs show no amount. Off by default.</p><button class="btn o s" type="button" onclick="lvCreditRules()">Edit LTI credit rules</button>';
      var h45 = m45.querySelector('h1, .hd, header'); if (h45 && h45.parentNode) h45.parentNode.insertBefore(cd45, h45.nextSibling); else m45.insertBefore(cd45, m45.firstChild);
      if (me().role === 'owner' && !document.getElementById('lvTdCard')) { var td = document.createElement('section'); td.id = 'lvTdCard'; td.className = 'cd'; td.style.cssText = 'padding:12px 16px;margin:12px 0';
        td.innerHTML = '<b>Maintenance › Remove test data</b><p class="mu lv-small" style="margin:4px 0 8px">Lists bookings whose number starts with 9999 and trips or contacts named TEST… or …Testrosa, and removes them for good after you check the list. Owner only.</p><button class="btn o s" type="button" onclick="lvTestData()">Remove test data…</button>';
        cd45.parentNode.insertBefore(td, cd45.nextSibling); } } }
    if (S.pg === 'trip' && W.__lvLastImport && W.__lvLastImport.res && S.cur === 'd' + W.__lvLastImport.res.tripId && (Date.now() - W.__lvLastImport.at < 120000 || (W.__lvLastImport.up && (W.__lvLastImport.up.done < W.__lvLastImport.up.total || W.__lvLastImport.up.failed.length))) && !document.getElementById('lvImpOk')) { var m47 = document.getElementById('m'); if (m47) { var ok47 = document.createElement('div'); ok47.id = 'lvImpOk'; ok47.setAttribute('role', 'status');
      ok47.style.cssText = 'background:#e8f6ee;border:1px solid #2e9e5b;color:#14532d;border-radius:8px;padding:10px 14px;margin:10px 0;display:flex;gap:10px;align-items:center'; ok47.innerHTML = '<b>✓</b><span style="flex:1"></span><button class="btn o s" onclick="window.__lvLastImport=null;this.parentElement.remove()">OK</button>'; m47.insertBefore(ok47, m47.firstChild); lvImpBanner(); } }
    if (!document.getElementById('lvAppVer')) { var mv = document.querySelector('meta[name="lti-build"]'); if (mv) { var vv = document.createElement('div'); vv.id = 'lvAppVer'; vv.className = 'lv-appver'; vv.textContent = 'LTI ' + mv.getAttribute('content'); document.body.appendChild(vv); } }
    if (S.pg === 'libwf') document.querySelectorAll('#m td, #m p').forEach(function (n) { if (n.childElementCount === 0 && /prototype library/.test(n.textContent)) n.textContent = 'Name only (imported from Tern)'; });
    if (['trips', 'trip', 'portal', 'preview', 'groups', 'clientview'].indexOf(S.pg) >= 0) { if (covers) applyCovers(); loadCovers(); }
    try { portalPhotos(); } catch (x) { if (W.console) console.warn('[LTI 1.11.4]', x); }
    try { document.documentElement.classList.toggle('lv-noside', S.pg === 'profile' || !!HUB_KEYS[S.pg]); } catch (x) { }
    if (document.getElementById('lvpick')) { var pa = document.activeElement, pv = pa && pa.type === 'search'; pickDraw(); if (pv) { var si = document.querySelector('#lvpick input[type=search]'); if (si) { si.focus(); si.setSelectionRange(si.value.length, si.value.length); } } }
    if (S.pg === 'dashboard') requestAnimationFrame(function () { renderChart(); autoFit(); });
  };
  /* Measure how many table rows really fit in the bottom cards and redraw once if the estimate was off. */
  var fitting = false;
  function autoFit() {
    if (fitting) return; var box = document.querySelector('.lv-list'); if (!box) return;
    var row = box.querySelector('.lv-li'); if (!row) return;
    var n = Math.max(2, Math.min(12, Math.floor(box.clientHeight / (row.offsetHeight + 1))));
    if (n !== L.fitRows) { L.fitRows = n; fitting = true; try { draw(); } finally { fitting = false; } }
  }

  /* Drop stale dashboard figures when someone changes data elsewhere in the app. */
  var lastPg = S.pg;
  setInterval(function () { if (S.pg !== lastPg) { if (S.pg === 'dashboard' && store.dash && Date.now() - store.dash.at > 15000) { drop('dash'); draw(); } lastPg = S.pg; } }, 500);
  var rz; W.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(function () { if (!dialogOpen() && ['dashboard', 'libit', 'libt', 'libph', 'automations', 'lvtpl', 'stmt', 'mailsetup', 'calsync', 'agency'].indexOf(S.pg) >= 0) draw(); }, 150); });
  document.addEventListener('click', function (ev) { if (S.menu && String(S.menu).match(/^(itf|itt|phf|ph|tday|titm|aur|auf|aued|tadd|auadd|auvar)\d*$/) && !ev.target.closest('.rel')) { S.menu = null; draw(); } });

  /* Trip › Preview opens the full-page client view (the phone-style portal stays one click away). */
  (function () { var g = W.go; W.go = function (p) { if (p === 'preview' && X.role !== 'Traveler') { arguments[0] = 'clientview'; } return g.apply(this, arguments); }; })();
  ready().then(function () { draw(); }).catch(function () { /* the shell handles sign-in */ });
  /* ===================== 1.11.27: Back office holds Tasks, Emails, Calls and Automate; reporting overview; calendar, tasks, calls and phone-size tables ===================== */
  (function () {
    var MOVED = null; // the items taken out of the top menu, kept so they can be put back if the Back office menu is rebuilt
    var LABEL = { outbox: 'Emails', emt: 'Email templates', calls: 'Calls', automations: 'Automations', workflows: 'Workflows', tasks: 'Tasks', calendar: 'Calendar' };
    var HIDE = { voicemail: 1, recordings: 1 }; // LTI has no phone provider: these pages only said "unavailable"
    function navMove() {
      try {
        var bo = N.find(function (n) { return n[0] === 'bo'; }); if (!bo) return;
        if (!MOVED) { MOVED = [['Work', []], ['Communication', []], ['Automation', []]]; var grp = { ta: 0, em: 1, ca: 1, au: 2 };
          ['ta', 'em', 'ca', 'au'].forEach(function (id) { var n = N.find(function (x) { return x[0] === id; }); if (!n) return;
            n[3].forEach(function (g) { g[1].forEach(function (i) { if (!HIDE[i[0]]) MOVED[grp[id]][1].push([i[0], LABEL[i[0]] || i[1]]); }); }); });
          MOVED = MOVED.filter(function (g) { return g[1].length; }); }
        for (var k = N.length - 1; k >= 0; k--) if (['ta', 'em', 'ca', 'au'].indexOf(N[k][0]) >= 0) N.splice(k, 1);
        var have = {}; bo[3].forEach(function (g) { have[g[0]] = 1; });
        var at = bo[3].findIndex(function (g) { return g[0] === 'Settings'; }); if (at < 0) at = bo[3].length;
        MOVED.forEach(function (g) { if (!have[g[0]]) { bo[3].splice(at, 0, [g[0], g[1].slice()]); at++; } });
        var rp = N.find(function (n) { return n[0] === 'rp'; });
        if (rp && rp[3][0]) { var it = rp[3][0][1]; if (!(it[0] && it[0][0] === 'reporting' && it[0][1] === 'Overview')) rp[3][0][1] = [['reporting', 'Overview'], ['reporting2', 'Reports']]; }
        Pg.reporting = rpOverview; Pg.reporting2 = rpReports;
        try { ICN.reporting = ICN.reporting || 'grid'; ICN.reporting2 = ICN.reporting2 || 'list'; } catch (x) { }
      } catch (x) { }
    }
    var baseFix = W.lvNavFix; W.lvNavFix = function () { if (baseFix) baseFix.apply(this, arguments); navMove(); };

    /* ---------- tooltip for charts ---------- */
    var tip = null;
    function tipAt(el, ev) { if (!tip) { tip = document.createElement('div'); tip.id = 'lvTip'; tip.setAttribute('role', 'tooltip'); document.body.appendChild(tip); }
      tip.textContent = el.getAttribute('data-tip'); tip.style.display = 'block'; var r = el.getBoundingClientRect(), x = ev && ev.clientX != null ? ev.clientX : r.left + r.width / 2, y = ev && ev.clientY != null ? ev.clientY : r.top;
      var w = tip.offsetWidth; tip.style.left = Math.max(8, Math.min(innerWidth - w - 8, x - w / 2)) + 'px'; tip.style.top = Math.max(8, y - 40) + 'px'; }
    document.addEventListener('mouseover', function (ev) { var el = ev.target.closest && ev.target.closest('[data-tip]'); if (el) tipAt(el, ev); else if (tip) tip.style.display = 'none'; });
    document.addEventListener('mousemove', function (ev) { var el = ev.target.closest && ev.target.closest('[data-tip]'); if (el && tip && tip.style.display === 'block') tipAt(el, ev); });
    document.addEventListener('focusin', function (ev) { var el = ev.target.closest && ev.target.closest('[data-tip]'); if (el) tipAt(el); });
    document.addEventListener('focusout', function () { if (tip) tip.style.display = 'none'; });
    document.addEventListener('mouseleave', function () { if (tip) tip.style.display = 'none'; }); W.addEventListener('hashchange', function () { if (tip) tip.style.display = 'none'; }); W.lvHideTip = function () { if (tip) tip.style.display = 'none'; }; // 1.11.49: never left on screen

    function short(v, ccy) { var n = Number(v || 0), a = Math.abs(n), s = ccy === undefined ? '' : (ccy === 'USD' || !ccy ? '$' : ccy + ' ');
      return s + (a >= 1e6 ? (n / 1e6).toFixed(a >= 1e7 ? 0 : 1) + 'M' : a >= 1e3 ? (n / 1e3).toFixed(a >= 1e4 ? 0 : 1) + 'K' : String(Math.round(n))); }
    function niceMax(v) { if (v <= 0) return 1; var p = Math.pow(10, Math.floor(Math.log10(v))), f = v / p; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p; }
    function monthName(k) { var m = /^(\d{4})-(\d{2})/.exec(k || ''); return m ? MON[+m[2] - 1] : k; }
    /* one series of vertical bars (navy), each column with a hover/focus tooltip */
    function vbars(rows, key, fmt, axisFmt, label, wide) {
      var vals = rows.map(function (r) { return Number(r[key] || 0); }); if (!vals.some(function (v) { return v > 0; })) return '<p class="lv-empty-s">Nothing recorded in these 12 months yet.</p>';
      var nar = innerWidth < 640, W0 = nar ? 420 : wide ? 1120 : 640, H0 = nar ? 240 : wide ? 250 : 230, pl = nar ? 44 : 52, pr = 6, pt = 12, pb = 26, ch = H0 - pt - pb, cw = W0 - pl - pr, mx = niceMax(Math.max.apply(null, vals)), n = rows.length, bw = cw / n, w = Math.min(30, bw - 8);
      var g = ''; [0, .5, 1].forEach(function (f) { var y = pt + ch - f * ch; g += '<line class="grid" x1="' + pl + '" x2="' + (W0 - pr) + '" y1="' + y + '" y2="' + y + '"/><text class="ax" x="' + (pl - 8) + '" y="' + (y + 4) + '" text-anchor="end">' + e(axisFmt(mx * f)) + '</text>'; });
      var cols = rows.map(function (r, i) { var v = vals[i], h = v > 0 ? Math.max(2, v / mx * ch) : 0, x = pl + i * bw + (bw - w) / 2, y = pt + ch - h, rr = Math.min(4, h, w / 2);
        var path = h ? 'M' + x + ',' + (pt + ch) + 'V' + (y + rr) + 'Q' + x + ',' + y + ' ' + (x + rr) + ',' + y + 'H' + (x + w - rr) + 'Q' + (x + w) + ',' + y + ' ' + (x + w) + ',' + (y + rr) + 'V' + (pt + ch) + 'Z' : '';
        var t = new Date(String(r.month || '').slice(0, 7) + '-01T00:00:00').toLocaleDateString('en-US', { month: 'long', year: 'numeric' }) + ' · ' + String(label || '').replace(/ by month$/i, '') + ': ' + (key === 'bookings' ? String(v) : fmt(v)); // 1.11.49: "November 2026 · Booked sales: $77,928.00"
        return '<g class="col" tabindex="0" data-tip="' + e(t) + '" aria-label="' + e(t) + '"><rect class="hit" x="' + (pl + i * bw) + '" y="' + pt + '" width="' + bw + '" height="' + ch + '"/>' + (path ? '<path class="bar" d="' + path + '"/>' : '') +
          '<text class="ax" x="' + (pl + i * bw + bw / 2) + '" y="' + (H0 - 8) + '" text-anchor="middle">' + e(monthName(r.month)) + '</text></g>'; }).join('');
      return '<svg class="lv-vbars" viewBox="0 0 ' + W0 + ' ' + H0 + '" role="img" aria-label="' + e(label) + '">' + g + cols + '</svg>'; }
    function hbars(items, nameKey, valKey, fmt, empty) {
      if (!items || !items.length) return '<p class="lv-empty-s">' + e(empty) + '</p>'; var mx = Math.max.apply(null, items.map(function (i) { return Number(i[valKey] || 0); })) || 1;
      return '<div class="lv-hbars">' + items.map(function (i) { var v = Number(i[valKey] || 0); return '<div class="lv-hbar"><span title="' + e(i[nameKey]) + '">' + e(i[nameKey]) + '</span><div class="tr"><i style="width:' + Math.max(0.5, v / mx * 100).toFixed(1) + '%"></i></div><b>' + e(fmt(v)) + '</b></div>'; }).join('') + '</div>'; }
    function band(title, sub, actions) { return '<div class="hd lv-band"><div><h1>' + e(title) + '</h1>' + (sub ? '<p>' + e(sub) + '</p>' : '') + '</div><div class="row">' + (actions || '') + '</div></div>'; }
    function kpi(label, value, sub) { return '<div class="lv-kpi"><span>' + e(label) + '</span><b>' + e(value) + '</b><small>' + (sub || '&nbsp;') + '</small></div>'; }
    function delta(cur, prev) { cur = Number(cur || 0); prev = Number(prev || 0); if (!prev) return cur ? 'New this period' : 'No change'; var p = Math.round((cur - prev) / prev * 100);
      return '<span class="' + (p >= 0 ? 'lv-up' : 'lv-dn') + '">' + (p >= 0 ? '▲ ' : '▼ ') + Math.abs(p) + '%</span> vs previous period'; }

    /* ---------- Reporting › Overview ---------- */
    W.lvRpPer = function (p) { S.rpPer = p; draw(); };
    function rpOverview() {
      var per = S.rpPer || 'ytd', PER = [['mtd', 'Month'], ['qtd', 'Quarter'], ['ytd', 'Year'], ['12m', '12 months']];
      var acts = '<div class="lv-seg" role="group" aria-label="Period">' + PER.map(function (p) { return '<button type="button" class="' + (p[0] === per ? 'on' : '') + '" aria-pressed="' + (p[0] === per) + '" onclick="lvRpPer(\'' + p[0] + '\')">' + p[1] + '</button>'; }).join('') + '</div>' +
        (can('finance.view') ? '<button class="btn o" onclick="go(\'reporting2\')">Detailed reports</button>' : '');
      var a = load('rpa' + per, '/dashboard/analytics?period=' + per, 60000), head = band('Reporting', 'Sales, commission and pipeline at a glance', acts);
      if (!a.data) return head + (a.error ? '<div class="cd" style="padding:16px">' + e(a.error) + '</div>' : '<p class="mu">Loading…</p>');
      var d = a.data, c = d.currency || 'USD', k = d.kpis || {}, m = function (v) { return money2(v, c); }, m0 = function (v) { try { return Number(v || 0).toLocaleString('en-US', { style: 'currency', currency: c, maximumFractionDigits: 0 }); } catch (x) { return m(v); } }, cm = d.commission, rv = d.receivables;
      var html = head + '<div class="lv-kpis">' + kpi('Booked sales', m0(k.bookedSales), delta(k.bookedSales, k.bookedSalesPrev)) + kpi('Bookings', String(k.bookings || 0), 'Average ' + m0(k.avgBooking)) +
        kpi('Commission on sales', m0(k.commissionOnSales), 'Expected on bookings made this period') +
        (cm ? kpi('Commission received', m0(cm.received), m0(cm.outstanding) + ' still to come') : '') +
        (rv ? kpi('Client balances open', m0(rv.open), rv.overdue > 0 ? '<span class="lv-dn">' + m0(rv.overdue) + ' overdue</span>' : 'Nothing overdue') : '') +
        kpi('Trips won', String(k.tripsWon || 0), k.conversion != null ? k.conversion + '% of ' + (k.tripsCreated || 0) + ' new trips' : 'No new trips this period') + '</div>';
      var tr = d.trend || [];
      html += '<div class="lv-rgrid"><section class="lv-rcard lv-wide"><h2>Booked sales by month</h2><p>Last 12 months, ' + e(c) + (d.otherCurrencyBookings ? ' · ' + d.otherCurrencyBookings + ' booking(s) in other currencies not included' : '') + '</p>' + vbars(tr, 'sales', m, function (v) { return short(v, c); }, 'Booked sales by month', true) + '</section>' +
        '<section class="lv-rcard"><h2>Bookings by month</h2><p>Number of bookings, last 12 months</p>' + vbars(tr, 'bookings', function (v) { return v + (v === 1 ? ' booking' : ' bookings'); }, function (v) { return String(Math.round(v)); }, 'Bookings by month') + '</section>' +
        '<section class="lv-rcard"><h2>Commission by month</h2><p>Expected commission on bookings made, last 12 months</p>' + vbars(tr, 'commission', m, function (v) { return short(v, c); }, 'Commission by month') + '</section>' +
        '<section class="lv-rcard"><h2>Pipeline</h2><p>Open trips by stage</p>' + hbars((d.pipeline || []).filter(function (p) { return p.trips > 0; }), 'stage', 'trips', function (v) { return v + (v === 1 ? ' trip' : ' trips'); }, 'No open trips.') + '</section>' +
        '<section class="lv-rcard"><h2>Top suppliers</h2><p>Booked sales this period</p>' + hbars((d.topSuppliers || []).slice(0, 8), 'name', 'sales', m, 'No bookings this period.') + '</section>' +
        '<section class="lv-rcard"><h2>Sales by category</h2><p>Booked sales this period</p>' + hbars(d.mix || [], 'category', 'sales', m, 'No bookings this period.') + '</section>' +
        (d.advisors ? '<section class="lv-rcard"><h2>Advisors</h2><p>Bookings and sales this period</p>' + (d.advisors.length ? '<div class="tw"><table class="t2"><thead><tr><th>Advisor</th><th class="lv-num">Bookings</th><th class="lv-num">Sales</th></tr></thead><tbody>' +
          d.advisors.map(function (x) { return '<tr><td>' + e(x.name) + '</td><td class="lv-num">' + x.bookings + '</td><td class="lv-num">' + e(m(x.sales)) + '</td></tr>'; }).join('') + '</tbody></table></div>' : '<p class="lv-empty-s">No bookings this period.</p>') + '</section>' : '') + '</div>';
      return html + '<p class="lv-rnote">From ' + e(fmtIso(d.from)) + ' to ' + e(fmtIso(d.to)) + '. Operational figures from recorded data; not audited accounts.</p>';
    }

    /* ---------- Reporting › Reports ---------- */
    var REP = [['bookings', 'Bookings'], ['trips', 'Trips'], ['commissions', 'Commission'], ['advisors', 'Advisors'], ['payments', 'Client payments'], ['aging', 'Open invoices'], ['balances', 'Client balances'], ['payables', 'Supplier payables'], ['quotes', 'Quotes']];
    var COLN = { ConfNumber: 'Conf #', StartDate: 'Start date', SupplierCost: 'Supplier cost', CommissionExpected: 'Commission expected', SupplierUnpaid: 'Supplier unpaid', AgencyExpected: 'Agency expected', AgencyReceived: 'Agency received', AdvisorShare: 'Advisor share', AdvisorPaid: 'Advisor paid', AdvisorPayable: 'Advisor payable', BookedSales: 'Booked sales', OpenInvoices: 'Open invoices', DaysOverdue: 'Days overdue', SupplierInvoice: 'Supplier invoice', SupplierCosts: 'Supplier costs', AcceptedValue: 'Accepted value', AcceptanceRate: 'Acceptance rate' };
    var MONEY = /^(Amount|SupplierCost|CommissionExpected|SupplierUnpaid|AgencyExpected|AgencyReceived|AdvisorShare|AdvisorPaid|AdvisorPayable|BookedSales|Invoiced|Paid|Balance|Refunded|SupplierCosts|AcceptedValue)$/, DATE = /^(StartDate|Travel|Issued|Due|Received)$/;
    W.lvRp = function (k, v) { S['rp' + k] = v; draw(); };
    function rpUrl() { var n = S.rpName || 'bookings'; return '/finance/reports?name=' + n + (S.rpFrom ? '&from=' + encodeURIComponent(S.rpFrom) : '') + (S.rpTo ? '&to=' + encodeURIComponent(S.rpTo) : ''); }
    W.lvRpCsv = function () { location.href = './api' + rpUrl() + '&format=csv'; };
    function rpReports() {
      var head = band('Reports', 'Operational figures from recorded data', (can('finance.view') ? '<button class="btn o" onclick="lvRpCsv()">Export CSV</button>' : '') + '<button class="btn o" onclick="go(\'reporting\')">Overview</button>');
      if (!can('finance.view')) return head + '<div class="cd" style="padding:18px">Reports need finance access. Ask the owner if you need them.</div>';
      var n = S.rpName || 'bookings', r = load('rpr', rpUrl(), 30000);
      var top = '<div class="lv-rtabs" role="tablist">' + REP.map(function (x) { return '<button type="button" role="tab" aria-selected="' + (x[0] === n) + '" class="' + (x[0] === n ? 'on' : '') + '" onclick="lvRp(\'Name\',\'' + x[0] + '\')">' + x[1] + '</button>'; }).join('') + '</div>' +
        '<div class="lv-rfilt"><label>From <input type="date" value="' + e(S.rpFrom || '') + '" onchange="lvRp(\'From\',this.value)"></label><label>To <input type="date" value="' + e(S.rpTo || '') + '" onchange="lvRp(\'To\',this.value)"></label>' + (S.rpFrom || S.rpTo ? '<button class="btn o s" onclick="S.rpFrom=S.rpTo=\'\';draw()">Clear dates</button>' : '') + '</div>';
      if (!r.data) return head + top + (r.error ? '<div class="cd" style="padding:16px">' + e(r.error) + '</div>' : '<p class="mu">Loading…</p>');
      var cols = (r.data.columns || []).filter(function (c) { return c !== 'Currency'; }), rows = r.data.rows || [], ccys = {}; rows.forEach(function (x) { if (x.Currency) ccys[x.Currency] = 1; }); var one = Object.keys(ccys).length <= 1, ccy = Object.keys(ccys)[0] || 'USD';
      if (!rows.length) return head + top + '<div class="cd"><p class="lv-empty-s">Nothing to show for this report' + (S.rpFrom || S.rpTo ? ' in these dates' : '') + '.</p></div>';
      var cell = function (c, x) { var v = x[c]; if (v == null || v === '') return '<td class="' + (MONEY.test(c) ? 'lv-num' : '') + '">—</td>';
        if (MONEY.test(c)) return '<td class="lv-num">' + e(money2(v, x.Currency || ccy)) + '</td>'; if (DATE.test(c)) return '<td class="lv-nw">' + e(fmtIso(String(v))) + '</td>';
        if (c === 'Status') return '<td><span class="pl ' + e(String(v)) + '">' + e(String(v).replace(/_/g, ' ').replace(/^./, function (s) { return s.toUpperCase(); })) + '</span></td>';
        return '<td>' + e(v) + '</td>'; };
      var tot = one ? cols.map(function (c) { return MONEY.test(c) && rows.some(function (x) { return x[c] != null && x[c] !== ''; }) ? rows.reduce(function (s, x) { return s + Number(x[c] || 0); }, 0) : null; }) : null;
      var t = '<div class="cd"><div class="tw"><table class="t2"><thead><tr>' + cols.map(function (c) { return '<th class="' + (MONEY.test(c) ? 'lv-num' : '') + '">' + e(COLN[c] || c) + '</th>'; }).join('') + '</tr></thead><tbody>' +
        rows.map(function (x) { return '<tr>' + cols.map(function (c) { return cell(c, x); }).join('') + '</tr>'; }).join('') + '</tbody>' +
        (tot && tot.some(function (v) { return v != null; }) ? '<tfoot><tr>' + cols.map(function (c, i) { return i === 0 ? '<td data-label="">Total · ' + rows.length + ' rows</td>' : '<td class="' + (tot[i] != null ? 'lv-num' : '') + '">' + (tot[i] != null ? e(money2(tot[i], ccy)) : '') + '</td>'; }).join('') + '</tr></tfoot>' : '') + '</table></div></div>';
      return head + top + t + '<p class="lv-rnote">' + e(r.data.note || '') + (one ? '' : ' Several currencies: totals are not added up.') + '</p>';
    }

    /* ---------- after each draw ---------- */
    var BAND = { trips: 1, libit: 1, tasks: 1, calendar: 1, outbox: 1, emt: 1, calls: 1, callhist: 1, callan: 1, callset: 1, automations: 1, workflows: 1, contacts: 1, referrals: 1, trav: 1, forms: 1, docs: 1, suppliers: 1, bookings: 1, invoices: 1, payments: 1, cominv: 1, bocomm: 1, commission: 1, agency: 1, settings: 1, groups: 1, portal: 1, stmt: 1, libph: 1, libcr: 1, libta: 1, libwf: 1, content: 1, notifs: 1, help: 1, hsup: 1 };
    function utcLocal(s) { var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s); if (!m) return null; var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]));
      return MON[d.getMonth()] + ' ' + d.getDate() + (d.getFullYear() !== new Date().getFullYear() ? ', ' + d.getFullYear() : '') + ', ' + d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); }
    function stackTables(m) { m.querySelectorAll('table.t2:not(.lv-stack)').forEach(function (t) { if (t.closest('.lv-cal, .lv-nostack')) return; var hs = [].map.call(t.querySelectorAll('thead th'), function (th) { return th.textContent.replace(/[↑↓↕▲▼]/g, '').trim(); }); if (!hs.length) return;
      t.classList.add('lv-stack'); var w = t.closest('.tw'); if (w) w.classList.add('lv-stackw');
      var lead = hs.findIndex(function (h) { return h !== ''; });
      t.querySelectorAll('tbody tr, tfoot tr').forEach(function (tr) { [].forEach.call(tr.children, function (td, i) { if (td.hasAttribute('data-label')) { if (!td.getAttribute('data-label')) td.classList.add('lv-nolbl'); return; } var h = hs[i] || ''; td.setAttribute('data-label', h); if (!h) td.classList.add('lv-nolbl'); else if (i === lead && tr.parentElement.tagName === 'TBODY') td.classList.add('lv-lead'); }); }); }); }
    function calendar(m) { var g = m.querySelector('[data-live="calendar"]'); if (!g || g.classList.contains('lv-cal')) return; g.classList.add('lv-cal'); var w = g.closest('.tw'); if (w) w.classList.add('lv-calwrap');
      var now = new Date(), today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
      var ag = [];
      g.querySelectorAll('.cal-d[data-date]').forEach(function (c) { var dt = c.getAttribute('data-date'); if (dt === today) c.classList.add('lv-today');
        var evs = c.querySelectorAll('a.cev'); evs.forEach(function (a) { var s = a.getAttribute('style') || ''; a.classList.add(/2c6e9b/i.test(s) ? 'lv-ev-dep' : /8a5a00/i.test(s) ? 'lv-ev-call' : 'lv-ev-task'); if (!a.title) a.title = a.textContent.trim(); });
        if (evs.length > 3) { for (var i = 3; i < evs.length; i++) evs[i].parentElement.classList.add('lv-hide'); var b = document.createElement('button'); b.type = 'button'; b.className = 'lv-more'; b.textContent = '+' + (evs.length - 3) + ' more';
          b.onclick = function () { var open = c.classList.toggle('lv-open'); b.textContent = open ? 'Show less' : '+' + (evs.length - 3) + ' more'; }; c.appendChild(b); }
        if (evs.length) { var d = new Date(dt + 'T12:00:00'); ag.push('<h3' + (dt === today ? ' class="lv-today"' : '') + '>' + ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][d.getDay()] + ', ' + MON[d.getMonth()] + ' ' + d.getDate() + '</h3>' + [].map.call(evs, function (a) { return a.outerHTML; }).join('')); } });
      var cells = g.querySelectorAll('.cal-d').length; for (var f = cells % 7; f && f < 7; f++) { var blank = document.createElement('div'); blank.className = 'cal-d mu'; g.appendChild(blank); }
      var lg = document.createElement('div'); lg.className = 'lv-callegend'; lg.innerHTML = '<span><i style="background:#C9A24B"></i>Task due</span><span><i style="background:#2c6e9b"></i>Trip departs</span><span><i style="background:#8a5a00"></i>Call back</span>';
      (w || g).parentElement.insertBefore(lg, w || g);
      var am = document.createElement('div'); am.className = 'lv-agenda'; am.innerHTML = ag.length ? ag.join('') : '<p class="lv-none">Nothing scheduled this month.</p>'; (w || g).parentElement.insertBefore(am, (w || g).nextSibling); }
    function taskStats(m) { if (m.querySelector('.lv-tstats')) return; var tabs = m.querySelector(':scope > .tabs'); if (!tabs) return;
      var a = load('rpa_mtd_t', '/dashboard/analytics?period=mtd', 60000); if (!a.data || !a.data.tasks) return; var t = a.data.tasks, wk = (a.data.week || []).reduce(function (s, d) { return s + (d.tasks || 0); }, 0);
      var box = document.createElement('div'); box.className = 'lv-tstats';
      box.innerHTML = '<button type="button" class="lv-tstat" onclick="S.tab[\'tk2\']=\'Incomplete\';draw()"><b>' + t.open + '</b><span>Open</span></button>' +
        '<button type="button" class="lv-tstat' + (t.overdue ? ' lv-warn' : '') + '" onclick="S.tab[\'tk2\']=\'Overdue\';draw()"><b>' + t.overdue + '</b><span>' + (t.overdue ? '⚠ ' : '') + 'Overdue</span></button>' +
        '<button type="button" class="lv-tstat" onclick="go(\'calendar\')"><b>' + wk + '</b><span>Due this week</span></button>';
      tabs.parentElement.insertBefore(box, tabs); }
    W.lvDial = function () { var v = (document.getElementById('lvDialNum') || {}).value || ''; if (!/\d{3,}/.test(v)) { toast('Type a phone number first.'); return; } if (W.callTo) W.callTo(v.trim(), 'qd', ''); else W.lvQuo(v.replace(/[^\d+]/g, '')); };
    function callsPage(m) { if (m.querySelector('.lv-dial')) return; var hd = m.querySelector(':scope > .hd'); if (!hd) return;
      var dial = document.createElement('section'); dial.className = 'cd lv-dial'; dial.innerHTML = '<header><h2>Call a number</h2></header><div class="bd"><div class="row"><input id="lvDialNum" type="tel" inputmode="tel" autocomplete="off" placeholder="+1 352 555 0123" aria-label="Phone number" onkeydown="if(event.key===\'Enter\')lvDial()"><button class="btn" onclick="lvDial()">Call</button></div><p class="mu lv-small" style="margin:8px 0 0">Opens your phone or calling app. Afterwards, record the outcome with <a class="lk" onclick="phLog()">Log a call</a>.</p></div>';
      hd.parentElement.insertBefore(dial, hd.nextSibling);
      m.querySelectorAll(':scope > section.cd, :scope > .cd').forEach(function (s) { var h = s.querySelector('header h2, h2, header'); if (!h || !/Calling capability/i.test(h.textContent) || s.closest('details')) return;
        var dt = document.createElement('details'); dt.className = 'lv-about'; dt.innerHTML = '<summary>About calling in LTI</summary>'; s.parentElement.insertBefore(dt, null); dt.appendChild(s); });
      [].forEach.call(m.querySelectorAll(':scope > p.mu'), function (p) { if (/^Loading/.test(p.textContent.trim()) && m.querySelector('details.lv-about')) p.remove(); }); }
    function outboxTimes(m) { m.querySelectorAll('table.t2').forEach(function (t) { var hs = [].map.call(t.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); }); var ix = []; hs.forEach(function (h, i) { if (/^(Created|Scheduled|Sent|Scheduled for|When)$/i.test(h)) ix.push(i); }); if (!ix.length) return;
      t.querySelectorAll('tbody tr').forEach(function (tr) { ix.forEach(function (i) { var td = tr.children[i]; if (!td || td.dataset.lvt) return; var s = td.textContent.trim(), l = utcLocal(s); if (l) { td.dataset.lvt = 1; td.title = s + ' UTC'; td.textContent = l; } }); }); }); }
    /* 1.11.27 trip page: Send itinerary, Next Voyage Ideas, collaborators. */
    var NV = {}, STAFF = null;
    /* 1.11.53: the Next Voyage banner refreshes as soon as an email is stopped, cancelled, queued or resent anywhere on the page (no reload needed) */
    (function () { if (!window.fetch || window.__ltiNvHook) return; window.__ltiNvHook = 1; var of = window.fetch, tm = null;
      window.fetch = function (u, o) { var m = String((o && o.method) || 'GET').toUpperCase(), url = String(u && u.url || u || ''); var p = of.apply(this, arguments);
        if (m !== 'GET' && /\/api\/(payments|invoices)/.test(url.replace(/^\.\/api/, '/api'))) p.then(function (r) { if (!r || !r.ok) return; setTimeout(function () { var t = typeof tripById === 'function' ? tripById(S.cur) : null; if (t && t.db && typeof drop === 'function') { drop('tsum' + t.db); if (S.pg === 'trip') draw(); } }, 300); }, function () {}); /* 1.11.53: trip Paid / Balance due refresh right after a payment or invoice change */
        if (m !== 'GET' && /\/api\/(emails|trips\/\d+\/(automation|next-voyage|archive|reopen|status)|trips\/\d+$|bookings\/\d+\/cancel)/.test(url.replace(/^\.\/api/, '/api'))) p.then(function (r) { if (!r || !r.ok) return;
          clearTimeout(tm); tm = setTimeout(function () { var t = typeof tripById === 'function' ? tripById(S.cur) : null; if (S.pg !== 'trip' || !t || !t.db) { NV = {}; return; } var was = JSON.stringify(NV[t.db] || null);
            api('GET', '/trips/' + t.db + '/next-voyage').then(function (d) { NV = {}; NV[t.db] = d; if (JSON.stringify(d) !== was && S.pg === 'trip') draw(); }, function () { NV = {}; }); }, 400); }, function () {});
        return p; }; })();
    var STAFFP = null;
    function staffList() { if (STAFF) return Promise.resolve(STAFF); if (STAFFP) return STAFFP; return STAFFP = api('GET', '/contacts/staff-options').then(function (d) { STAFF = (d.items || []).map(function (u) { return { id: u.id, name: u.fullName || u.name }; }); return STAFF; }, function () { return []; }); }
    function tripExtras(m) { var t = tripById(S.cur); if (!t || !t.db) return; var hd = m.querySelector(':scope > .hd, :scope > .lv-page > .hd'); if (!hd) return;
      var bar = m.querySelector('.lv-tripx');
      if (!bar) { bar = document.createElement('section'); bar.className = 'cd lv-tripx'; hd.parentElement.insertBefore(bar, hd.nextSibling); }
      var nv = NV[t.db];
      if (nv === undefined) { NV[t.db] = null; api('GET', '/trips/' + t.db + '/next-voyage').then(function (d) { NV[t.db] = d; if (S.pg === 'trip') draw(); }, function () { NV[t.db] = { email: null }; }); }
      var send = can('trips.publish') ? '<button class="btn" onclick="propSend(\'' + String(S.cur).replace(/[^\w-]/g, '') + '\')">' + ic('mail', 13) + ' Send itinerary</button>' : '';
      var nvh = '';
      if (nv && nv.email && !t.arch && ['Archived', 'Cancelled'].indexOf(t.st) < 0) { /* 1.11.45: no Next Voyage banner on archived or cancelled trips */ var w = nv.email.waiting, when = nv.email.scheduledAt ? utcLocal(nv.email.scheduledAt) || nv.email.scheduledAt : '', nvSent = ['sent', 'accepted', 'sending', 'unknown'].indexOf(nv.email.status) >= 0, nvStop = nv.email.status === 'cancelled'; /* 1.11.52: Cancelled = stopped, not sent */
        nvh = '<div class="lv-nv' + (w ? ' wait' : '') + '"><div><b>Next Trip Ideas</b><span class="mu lv-small lv-block">' + (nvStop ? 'Cancelled (stopped), not sent. Pick itineraries and save to schedule it again.' : w ? 'Waiting for you to pick Library itineraries' + (when ? '. Goes out ' + e(when) + ' once picked.' : '. Goes out once a date is picked.') : (nvSent ? 'Sent' : 'Ready to go' + (when ? ' ' + e(when) : '')) + ': ' + e((nv.ideas || []).map(function (x) { return x.title; }).join(', '))) + '</span></div>' +
          (!nvSent ? '<button class="btn ' + (w || nvStop ? 'g1' : 'o') + ' s" onclick="lvNvPick(' + t.db + ')">' + (w || nvStop ? 'Pick itineraries' : 'Change ideas') + '</button>' : '') + '</div>'; }
      var del = me().role === 'owner' ? '<button class="lnk lv-small" style="margin-left:auto" onclick="lvDeleteTrip(' + t.db + ')">Delete trip permanently…</button>' : ''; // 1.11.45: owner only, for test and duplicate trips
      var html = '<div class="lv-tripx-row">' + (send ? '<div class="lv-tripx-act">' + send + '<span class="mu lv-small">Publishes the itinerary and opens an email to the client with the link and a PDF copy, for you to review.</span></div>' : '') + nvh + del + '</div>';
      if (bar.__h !== html) { bar.innerHTML = html; bar.__h = html; if (!send && !nvh && !del) bar.style.display = 'none'; else bar.style.display = ''; }
      collab(m, t); }
    function collab(m, t) { var box = m.querySelector('[data-live="trip-sharing"]'); if (!box || box.querySelector('.lv-collab')) return; var edit = can('trips.edit');
      var ids = (t.col || []).map(function (n) { var id = (t.colMap || {})[n]; if (!id && STAFF) { var u = STAFF.filter(function (x) { return x.name === n; })[0]; id = u ? u.id : 0; } return { id: id, name: n }; });
      if (!STAFF && edit) staffList().then(function () { var b = m.querySelector('.lv-collab'); if (b) { b.remove(); collab(m, t); } });
      var d = document.createElement('div'); d.className = 'lv-collab';
      d.innerHTML = '<span class="lv-small"><b>Collaborators</b></span> ' + (ids.length ? ids.map(function (c) { return '<span class="chip">' + e(c.name) + (edit ? ' <button class="lnk" aria-label="Remove ' + e(c.name) + '" onclick="lvColDel(' + c.id + ')">×</button>' : '') + '</span>'; }).join(' ') : '<span class="mu lv-small">None yet</span>') +
        (edit ? ' <select aria-label="Add a collaborator" onchange="lvColAdd(this.value)"><option value="">+ Add collaborator…</option></select>' : '');
      box.appendChild(d);
      [].forEach.call(box.querySelectorAll('button.btn'), function (b) { b.disabled = false; b.classList.add('lv-sharebtn'); });
      if (edit) staffList().then(function (st) { var sel = d.querySelector('select'); if (!sel) return; sel.innerHTML = '<option value="">+ Add collaborator…</option>' + st.filter(function (u) { return u.id !== t.ownerId && !ids.some(function (c) { return c.id === u.id; }); }).map(function (u) { return '<option value="' + u.id + '">' + e(u.name) + '</option>'; }).join(''); }); }
    function colSave(list) { var t = tripById(S.cur); if (!t || !t.db) return;
      return api('PUT', '/trips/' + t.db, { collaboratorIds: list, version: t.rev }).then(function (r) { var tr = r.trip || {}; t.rev = tr.version || t.rev; t.col = (tr.collaborators || []).map(function (c) { return c.fullName; }); t.colMap = {}; (tr.collaborators || []).forEach(function (c) { t.colMap[c.fullName] = c.id; }); toast('Collaborators saved'); draw(); }, function (x) { toast(errText(x)); }); }
    function colIds(t) { return (t.col || []).map(function (n) { var id = (t.colMap || {})[n]; if (!id && STAFF) { var u = STAFF.filter(function (x) { return x.name === n; })[0]; id = u ? u.id : 0; } return id; }).filter(Boolean); }
    W.lvColAdd = function (v) { var t = tripById(S.cur); if (!v || !t) return; var cur = colIds(t); if (cur.indexOf(Number(v)) < 0) cur.push(Number(v)); colSave(cur); };
    W.lvColDel = function (id) { var t = tripById(S.cur); if (!t) return; colSave(colIds(t).filter(function (x) { return x !== id; })); };
    var NVP = { picks: [], opts: [] };
    W.lvNvPick = function (db) { var cur = NV[db] || {}; NVP = { db: db, picks: (cur.ideas || []).map(function (x) { return { templateId: x.templateId, title: x.title, dates: x.dates || '', note: '' }; }), opts: [] };
      sheet('Next Trip Ideas', '<p class="mu lv-small">Pick up to 4 Library itineraries. Each shows in the email with its photo, name, length, dates and a short description.</p><div id="nvPicked"></div><label class="fm"><span>Search the Library</span><input type="search" id="nvQ" placeholder="e.g. Rhine, Grand European, Mediterranean" oninput="lvNvQ(this.value)"></label><div id="nvOpts" class="lv-nvopts"></div>', 'Save and schedule', function (close) {
        if (!NVP.picks.length) return Promise.reject('Pick at least one itinerary');
        return api('POST', '/trips/' + db + '/next-voyage', { ideas: NVP.picks.map(function (p) { return { templateId: p.templateId, dates: p.dates, note: p.note }; }) }).then(function (r) { NV[db] = r; close(); toast(r.email && r.email.status === 'queued' ? 'Next Trip Ideas scheduled' : 'Ideas saved; add the client email to send it'); if (W.__lvDropStore) W.__lvDropStore('tauto:' + db, 'tact:' + db); draw(); }); /* 1.11.56: the trip's Automation list reloads too */ });
      nvDraw(); };
    function nvDraw() { var b = document.getElementById('nvPicked'); if (b) b.innerHTML = NVP.picks.length ? NVP.picks.map(function (p, i) { return '<div class="lv-nvpick"><div class="row"><b style="flex:1">' + e(p.title) + '</b><button class="lnk" onclick="lvNvDel(' + i + ')">Remove</button></div><div class="lv-nvf"><input placeholder="Dates (optional), e.g. April – October 2028" value="' + e(p.dates) + '" oninput="lvNvSet(' + i + ',\'dates\',this.value)"><input placeholder="Short note (optional, otherwise the ports are listed)" value="' + e(p.note) + '" oninput="lvNvSet(' + i + ',\'note\',this.value)"></div></div>'; }).join('') : '<p class="mu lv-small">Nothing picked yet.</p>';
      var o = document.getElementById('nvOpts'); if (o) o.innerHTML = NVP.opts.map(function (t) { var on = NVP.picks.some(function (p) { return p.templateId === t.id; }); return '<button class="lv-nvopt" ' + (on || NVP.picks.length >= 4 ? 'disabled' : '') + ' onclick="lvNvAdd(' + t.id + ')">' + ic('plus', 12) + ' ' + e(t.title) + '</button>'; }).join(''); }
    var nvT; W.lvNvQ = function (q) { clearTimeout(nvT); nvT = setTimeout(function () { if (q.trim().length < 2) { NVP.opts = []; nvDraw(); return; } api('GET', '/library/templates?kind=itinerary&summary=1&perPage=25&q=' + encodeURIComponent(q.trim())).then(function (d) { NVP.opts = (d.items || []).map(function (t) { return { id: t.id, title: t.title }; }); nvDraw(); }); }, 300); };
    W.lvNvAdd = function (id) { var t = NVP.opts.filter(function (x) { return x.id === id; })[0]; if (t && NVP.picks.length < 4) NVP.picks.push({ templateId: t.id, title: t.title, dates: '', note: '' }); nvDraw(); };
    W.lvNvDel = function (i) { NVP.picks.splice(i, 1); nvDraw(); };
    W.lvNvSet = function (i, k, v) { if (NVP.picks[i]) NVP.picks[i][k] = v; };
    function v127Draw() {
      var m = document.getElementById('m'); if (!m) return;
      var hd = m.querySelector(':scope > .hd, :scope > .lv-acc > .lv-acc-main > .hd, :scope > .lv-page > .hd'); if (hd && BAND[S.pg] && !hd.classList.contains('lv-band')) hd.classList.add('lv-band');
      if (S.pg === 'calendar') calendar(m);
      if (S.pg === 'tasks') taskStats(m);
      if (S.pg === 'calls') callsPage(m);
      if (S.pg === 'outbox') outboxTimes(m);
      if (S.pg === 'trip') tripExtras(m);
      stackTables(m);
    }
    var lastNar = innerWidth < 640; W.addEventListener('resize', function () { var n = innerWidth < 640; if (n !== lastNar) { lastNar = n; if (S.pg === 'reporting') draw(); } });
    var d127 = W.draw; W.draw = function () { d127.apply(this, arguments); try { v127Draw(); } catch (x) { if (W.console) console.warn('1.11.27 layout', x); } };
    navMove();
  })();
})();

/* 1.11.19: stay signed in while working, warn before the idle sign-out, and say so plainly when the server stops answering. */
(function () {
  var W = window, IDLE = 30 * 60e3, WARN = 3 * 60e3, PING = 10 * 60e3;
  function idleText() { var m = Math.round(IDLE / 60e3); return m < 60 ? m + ' minutes' : (m / 60) + (m === 60 ? ' hour' : ' hours'); }
  var lastAct = Date.now(), lastServer = Date.now(), signedIn = false, down = false, warnEl = null, bar = null, poll = null;
  var of = W.fetch.bind(W);
  function isApi(u) { try { return new URL(typeof u === 'string' ? u : u.url, location.href).pathname.indexOf('/api/') !== -1; } catch (x) { return false; } }
  function tripStatusSaved(u, o) { try { var mth = String((o && o.method) || 'GET').toUpperCase();
      /* 1.11.57: any change to an email (Stop sending, Delete, Send now… in the email window) reloads the trips' Automation lists */
      if (mth !== 'GET' && /\/api\/emails\/\d+/.test(new URL(typeof u === 'string' ? u : u.url, location.href).pathname)) { setTimeout(function () { if (W.__lvDropPrefix) W.__lvDropPrefix('tauto:'); if (typeof W.draw === 'function') W.draw(); }, 60); return; }
      if (!o || mth !== 'PUT' || typeof o.body !== 'string' || o.body.indexOf('"status"') < 0) return;
      var m = /\/api\/trips\/(\d+)(?:\?|$)/.exec(new URL(typeof u === 'string' ? u : u.url, location.href).pathname); if (!m) return;
      setTimeout(function () { if (W.__lvDropStore) W.__lvDropStore('tauto:' + m[1], 'tact:' + m[1]); if (typeof W.draw === 'function') W.draw(); }, 60); } catch (x) { } } /* 1.11.55 */
  W.fetch = function (u, o) { var api = isApi(u);
    return of(u, o).then(function (r) { if (api) { if (r.status >= 502 && r.status <= 504) setDown(true); else { setDown(false); lastServer = Date.now(); if (r.status === 401) signedIn = false; if (r.ok) tripStatusSaved(u, o); } } return r; },
      function (x) { if (api && !(x && x.name === 'AbortError')) setDown(true); throw x; }); };
  ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'].forEach(function (k) { W.addEventListener(k, function () { lastAct = Date.now(); if (warnEl) stay(); }, { passive: true, capture: true }); });
  function me() { return of('/api/auth/me', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (r) { lastServer = Date.now(); setDown(r.status >= 502 && r.status <= 504 ? true : false); signedIn = r.ok; if (r.ok) r.clone().json().then(function (j) { var m = Number(j && j.idleMinutes); if (m >= 5) IDLE = m * 60e3; }).catch(function () { }); return r; }); }
  function stay() { hideWarn(); me().catch(function () { }); }
  function hideWarn() { if (warnEl) { warnEl.remove(); warnEl = null; } }
  function showWarn() { if (warnEl) return; warnEl = document.createElement('div'); warnEl.className = 'lv-idle'; warnEl.setAttribute('role', 'alertdialog'); warnEl.setAttribute('aria-live', 'assertive');
    warnEl.innerHTML = '<div class="lv-idle-box"><b>Still there?</b><p>For security, LTI signs you out after ' + idleText() + ' without activity. You will be signed out in <span id="lvIdleLeft">3 minutes</span>.</p><button class="btn g1" type="button">Stay signed in</button></div>';
    warnEl.querySelector('button').onclick = stay; document.body.appendChild(warnEl); }
  function setDown(v) { if (v === down) return; down = v;
    if (v) { if (!bar) { bar = document.createElement('div'); bar.className = 'lv-offline'; bar.setAttribute('role', 'status'); bar.textContent = 'The server is not answering right now. LTI keeps trying every 15 seconds; what you typed stays on this page. Wait before saving again.'; document.body.appendChild(bar); }
      if (!poll) poll = setInterval(function () { of('/api/health', { cache: 'no-store' }).then(function (r) { if (r.ok) setDown(false); }, function () { }); }, 15000); }
    else { if (bar) { bar.textContent = 'Connected again.'; bar.classList.add('ok'); var b = bar; bar = null; setTimeout(function () { b.remove(); }, 2500); } if (poll) { clearInterval(poll); poll = null; } } }
  setInterval(function () { if (!signedIn || down) return; var now = Date.now(), idleFor = now - Math.max(lastAct, lastServer);
    if (now - lastAct < 2 * 60e3 && now - lastServer >= PING) { me().catch(function () { }); return; } // working: keep the session alive
    var left = IDLE - (now - lastServer); if (now - lastAct >= IDLE - WARN && left <= WARN && left > 0) { showWarn(); var s = document.getElementById('lvIdleLeft'); if (s) { var m = Math.max(1, Math.ceil(left / 60e3)); s.textContent = m + (m === 1 ? ' minute' : ' minutes'); } }
    else if (left <= 0 && warnEl) { hideWarn(); location.reload(); } }, 20000);
  W.lvSessionState = function () { return { signedIn: signedIn, down: down, idleMinutes: IDLE / 60e3, sinceActivity: Math.round((Date.now() - lastAct) / 1000), sinceServer: Math.round((Date.now() - lastServer) / 1000) }; };
  setTimeout(function () { me().catch(function () { }); }, 3000);
})();

/* 1.11.41: Advisor default shares (opened from Edit booking > "Set default share per advisor"). */
;(function () {
  var W = window;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function csrf() { return fetch('/api/auth/me', { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) { return j.csrf; }); }
  W.lvAdvShares = function () {
    fetch('/api/advisor-shares', { headers: { Accept: 'application/json' } }).then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); }).then(function (x) {
      var d = x.d; if (!x.ok) { alert(d.error || 'Could not load advisor shares'); return; }
      var ov = document.createElement('div');
      ov.setAttribute('style', 'position:fixed;inset:0;background:rgba(11,31,58,.45);z-index:100000;display:flex;align-items:center;justify-content:center;padding:16px');
      var rows = d.items.map(function (s) {
        return '<tr><td style="padding:6px 8px">' + esc(s.name) + '</td><td style="padding:6px 8px;white-space:nowrap"><input data-id="' + s.id + '" type="number" min="0" max="100" step="1" value="' + (s.advisorSharePct == null ? '' : esc(s.advisorSharePct)) + '" placeholder="' + esc(d.agencyDefault) + ' (default)" style="width:140px"' + (d.canEdit ? '' : ' disabled') + '> %</td></tr>';
      }).join('');
      ov.innerHTML = '<div role="dialog" aria-modal="true" aria-label="Advisor default shares" style="background:#fff;border-radius:10px;max-width:520px;width:100%;max-height:90vh;overflow:auto;padding:20px;box-shadow:0 10px 40px rgba(0,0,0,.25)">' +
        '<h3 style="margin:0 0 6px">Advisor default shares</h3>' +
        '<p class="lv-small mu" style="margin:0 0 12px">Each advisor\'s share of the agency commission on their bookings. Leave a box empty to use the agency default (' + esc(d.agencyDefault) + '%). A share set on a single booking still wins. Commissions already calculated keep their split until they are recalculated.</p>' +
        '<table style="width:100%;border-collapse:collapse">' + rows + '</table><p id="lvAdvErr" style="color:#b42318;min-height:1em;margin:8px 0"></p>' +
        '<div style="display:flex;gap:8px;justify-content:flex-end"><button class="btn o" type="button" data-x>' + (d.canEdit ? 'Cancel' : 'Close') + '</button>' + (d.canEdit ? '<button class="btn" type="button" data-s>Save</button>' : '') + '</div></div>';
      document.body.appendChild(ov);
      ov.querySelector('[data-x]').onclick = function () { ov.remove(); };
      ov.addEventListener('click', function (ev) { if (ev.target === ov) ov.remove(); });
      var sb = ov.querySelector('[data-s]'); if (!sb) return;
      sb.onclick = function () {
        sb.disabled = true; var err = ov.querySelector('#lvAdvErr'); err.textContent = '';
        var changed = [].filter.call(ov.querySelectorAll('input[data-id]'), function (i) {
          var s = d.items.filter(function (y) { return String(y.id) === i.dataset.id; })[0]; var cur = s.advisorSharePct == null ? '' : String(s.advisorSharePct);
          if (i.value === '' && cur === '') return false; if (i.value !== '' && cur !== '' && Number(i.value) === Number(cur)) return false; return true; });
        csrf().then(function (tok) {
          return changed.reduce(function (p, i, k) { return p.then(function () {
            return fetch('/api/advisor-shares/' + i.dataset.id, { method: 'PUT', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': tok, 'Idempotency-Key': 'as' + Date.now() + '-' + k },
              body: JSON.stringify({ advisorSharePct: i.value === '' ? null : Number(i.value) }) }).then(function (r) { if (r.ok) return; return r.json().catch(function () { return {}; }).then(function (j) { throw new Error(j.error || ('Save failed (' + r.status + ')')); }); }); }); }, Promise.resolve());
        }).then(function () { ov.remove(); if (typeof W.toast === 'function') W.toast('Advisor default shares saved'); },
          function (e2) { err.textContent = e2.message; sb.disabled = false; });
      };
    });
  };
})();
