/* Public itinerary page: itinerary.html#<token>. Shows one itinerary only (no sign-in, no staff app). */
(function () {
  'use strict';
  var root = document.getElementById('it');
  var token = (location.hash || '').replace(/^#\/?/, '').trim();
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  /* The server already cleans the HTML; this is a second guard that keeps only simple formatting. */
  var ALLOW = { P: 1, BR: 1, STRONG: 1, B: 1, EM: 1, I: 1, U: 1, UL: 1, OL: 1, LI: 1, H3: 1, H4: 1, BLOCKQUOTE: 1, A: 1 };
  function clean(html) {
    var doc = new DOMParser().parseFromString('<div>' + (html || '') + '</div>', 'text/html'), box = doc.body.firstChild;
    (function walk(n) { Array.prototype.slice.call(n.childNodes).forEach(function (c) {
      if (c.nodeType === 8) { n.removeChild(c); return; } if (c.nodeType !== 1) return;
      if (/^(SCRIPT|STYLE|IFRAME|OBJECT|EMBED|FORM|IMG|SVG)$/.test(c.tagName)) { n.removeChild(c); return; }
      walk(c);
      if (!ALLOW[c.tagName]) { while (c.firstChild) n.insertBefore(c.firstChild, c); n.removeChild(c); return; }
      var href = c.tagName === 'A' ? c.getAttribute('href') || '' : '';
      Array.prototype.slice.call(c.attributes).forEach(function (a) { c.removeAttribute(a.name); });
      if (c.tagName === 'A' && /^(https?:|mailto:)/i.test(href)) { c.setAttribute('href', href); c.setAttribute('rel', 'noopener noreferrer'); c.setAttribute('target', '_blank'); }
    }); })(box);
    return box.innerHTML;
  }
  var money = function (v) { var n = Number(v || 0); return n.toLocaleString(undefined, { style: 'currency', currency: 'USD' }); };
  var D = null, tab = 'Full Itinerary', det = null;

  function fail(msg) { root.innerHTML = '<div class="it-error"><h1>Itinerary not available</h1><p>' + esc(msg) + '</p><p>Please ask your travel advisor for a new link.</p></div>'; document.title = 'Itinerary not available'; }
  var isTrip = /^t[a-f0-9]{32}$/.test(token);
  if (!isTrip && !/^[a-f0-9]{32}$/.test(token)) { fail('This link is incomplete.'); return; }
  var fmtD = function (s, o) { if (!s) return ''; var d = new Date(String(s).slice(0, 10) + 'T00:00:00Z'); return isNaN(d) ? '' : d.toLocaleDateString('en-US', Object.assign({ timeZone: 'UTC' }, o || { month: 'short', day: 'numeric', year: 'numeric' })); };

  fetch('./api/public/' + (isTrip ? 'trips/' + token.slice(1) : 'itineraries/' + token), { headers: { Accept: 'application/json' }, credentials: 'omit' })
    .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error(j.message || j.error || 'This link is no longer active.'); return j.itinerary; }); })
    .then(function (it) { D = it; document.title = it.title + ' · ' + (it.agency || 'Itinerary'); draw(); })
    .catch(function (x) { fail(x.message || 'This link is no longer active.'); });

  function sec(h) { return '<div class="it-sec"><h2>' + h + '</h2></div>'; }
  function itemHtml(it, di, j) {
    var tmp = document.createElement('div'); tmp.innerHTML = clean(it.html); var txt = tmp.textContent.replace(/\s+/g, ' ').trim();
    return '<article class="it-item' + (it.photo ? '' : ' it-noimg') + '"><div><h3>' + esc(it.title) + '</h3>' + (it.time ? '<div class="it-meta">' + esc(it.time) + '</div>' : '') +
      (txt ? '<p class="it-txt">' + esc(txt) + '</p>' : '') + (txt ? '<button class="it-more" data-d="' + di + '" data-j="' + j + '">View details</button>' : '') + '</div>' +
      (it.photo ? '<img loading="lazy" src="' + esc(it.photo) + '" alt="' + esc(it.title) + '">' : '') + '</article>';
  }
  /* Hero: one big sharp cover, or three of the itinerary's own photos side by side (a small photo is never stretched). */
  function strip(list) { return '<div class="it-hero it-strip it-strip' + list.length + '" role="img" aria-label="' + esc(D.title) + '">' + list.map(function (u) { return '<img src="' + esc(u) + '" alt="">'; }).join('') + '</div>'; }
  function heroHtml() { var picks = D.heroPhotos || [], main = D.cover || '';
    if (!main && picks.length >= 2) return strip(picks.slice(0, 3));
    main = main || picks[0] || ''; if (!main) return '<div class="it-hero it-nocover"></div>';
    return '<div class="it-hero" role="img" aria-label="' + esc(D.title) + '"><img class="it-hero-img" src="' + esc(main) + '" alt=""></div>'; }
  root.addEventListener('load', function (ev) { var img = ev.target; if (!img.classList || !img.classList.contains('it-hero-img')) return; var box = img.parentNode;
    if (img.naturalWidth >= Math.min(1400, box.clientWidth * 0.85)) return; var alt = (D.heroPhotos || []).filter(function (u) { return u !== img.getAttribute('src'); }).slice(0, 2);
    if (alt.length) { var t = document.createElement('div'); t.innerHTML = strip([img.getAttribute('src')].concat(alt)); box.parentNode.replaceChild(t.firstChild, box); } else box.classList.add('it-small'); }, true);
  /* 1.11.18: itinerary videos (Vimeo or YouTube embed links), under the overview text. The player URL is rebuilt from the video id. */
  function vids() { return (D.videos || []).map(function (u) { var m, src = '';
      if ((m = /^https:\/\/player\.vimeo\.com\/video\/(\d+)/.exec(u))) src = 'https://player.vimeo.com/video/' + m[1] + '?dnt=1&title=0&byline=0';
      else if ((m = /^https:\/\/www\.youtube-nocookie\.com\/embed\/([\w-]{6,})/.exec(u))) src = 'https://www.youtube-nocookie.com/embed/' + m[1] + '?rel=0';
      return src ? '<div class="it-video"><iframe src="' + esc(src) + '" title="Itinerary video" loading="lazy" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div>' : ''; }).join(''); }
  function draw() {
    var ini = (D.agency || 'LTI').split(/\s+/).map(function (w) { return w.charAt(0); }).join('').slice(0, 2).toUpperCase(), body = '';
    if (tab === 'Full Itinerary') {
      var v = vids(); body = (D.overviewHtml || v ? sec('Overview') + '<div class="it-ov">' + (D.overviewHtml ? clean(D.overviewHtml) : '') + v + '</div>' : '') + D.days.map(function (d, i) {
        return sec('Day ' + d.day + (d.title ? ' <span>· ' + esc(d.title) + '</span>' : '') + (d.date ? ' <em class="it-date">' + esc(fmtD(d.date, { weekday: 'short', month: 'short', day: 'numeric' })) + '</em>' : '')) + (d.cover ? '<img class="it-daycov" loading="lazy" src="' + esc(d.cover) + '" alt="">' : '') +
          (d.items.length ? d.items.map(function (it, j) { return itemHtml(it, i, j); }).join('') : '<p style="color:var(--mu)">Free time to explore.</p>');
      }).join('');
    } else if (tab === 'Overview') {
      body = sec('Overview') + (D.overviewHtml || (D.videos || []).length ? '<div class="it-ov">' + (D.overviewHtml ? clean(D.overviewHtml) : '') + vids() + '</div>' : '<p style="color:var(--mu)">Your advisor will share the overview soon.</p>') +
        sec('At a glance') + '<ol class="it-glance">' + D.days.map(function (d) { return '<li><b>Day ' + d.day + '</b> ' + esc(d.title) + '</li>'; }).join('') + '</ol>';
    } else {
      body = sec('Pricing') + (D.kind === 'trip' && D.bookings && D.bookings.length ? '<table class="it-table"><tbody>' + D.bookings.map(function (b) { return '<tr><td>' + esc(b.item) + (b.date ? ' <span style="color:var(--mu)">· ' + esc(fmtD(b.date)) + '</span>' : '') + '</td><td>' + money(b.amount) + '</td></tr>'; }).join('') + '<tr><td><b>Total</b></td><td><b>' + money(D.total) + '</b></td></tr></tbody></table>' : (Number(D.total) > 0 ? '<table class="it-table"><tbody><tr><td><b>Total</b></td><td><b>' + money(D.total) + '</b></td></tr></tbody></table>' : '<p style="color:var(--mu)">Pricing depends on your travel dates and stateroom. Your advisor will send a quote.</p>')) + (D.budgetRange ? '<p>Budget range: ' + esc(D.budgetRange) + ' per person</p>' : '');
    }
    var drawer = '';
    if (det) { var it = D.days[det[0]] && D.days[det[0]].items[det[1]]; if (it) drawer = '<div class="it-back" data-close="1"></div><aside class="it-drawer" role="dialog" aria-modal="true" aria-label="' + esc(it.title) + '"><header><h2>' + esc(it.title) + '</h2><button aria-label="Close" data-close="1">×</button></header><div class="it-dscroll">' +
      (it.photoLarge || it.photo ? '<img src="' + esc(it.photoLarge || it.photo) + '" alt="' + esc(it.title) + '">' : '') + '<div class="it-det"><div style="color:var(--mu);font-size:14px;margin-bottom:6px">Day ' + D.days[det[0]].day + (D.days[det[0]].title ? ' · ' + esc(D.days[det[0]].title) : '') + '</div><h3>Details</h3>' + clean(it.html) + '</div></div></aside>'; }
    root.innerHTML = '<header class="it-bar"><img src="./logo.png" alt=""><span>' + esc(D.agency || 'Luxury Travel Institute') + '</span></header>' +
      heroHtml() +
      '<div class="it-wrap"><div class="it-kick"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6l6-3 6 3 6-3v15l-6 3-6-3-6 3z"/><path d="M9 3v15M15 6v15"/></svg> ' + (D.kind === 'trip' ? 'Your trip' : 'Itinerary') + '</div><h1 class="it-h1">' + esc(D.title) + '</h1>' +
      (D.kind === 'trip' && (D.startDate || (D.travelers || []).length) ? '<div class="it-sub">' + esc([D.startDate ? fmtD(D.startDate) + (D.endDate ? ' – ' + fmtD(D.endDate) : '') : '', (D.travelers || []).length ? 'Prepared for ' + D.travelers.join(', ') : ''].filter(Boolean).join(' · ')) + '</div>' : '') +
      '<div class="it-by"><span class="it-av" aria-hidden="true">' + esc(D.kind === 'trip' && D.advisor && D.advisor.name ? D.advisor.name.split(/\s+/).map(function (w) { return w.charAt(0); }).join('').slice(0, 2).toUpperCase() : ini) + '</span><span>' + esc(D.kind === 'trip' && D.advisor && D.advisor.name && D.advisor.name !== D.agency ? D.advisor.name + ' • ' + (D.agency || '') : (D.agency || '')) + '</span>' +
      (D.kind === 'trip' && D.advisor ? '<span class="it-contact">' + (D.advisor.email ? '<a class="it-btn" href="mailto:' + esc(D.advisor.email) + '?subject=' + encodeURIComponent(D.title) + '">Email your advisor</a>' : '') + (D.advisor.phone ? '<a class="it-btn it-btn-o" href="tel:' + esc(String(D.advisor.phone).replace(/[^\d+]/g, '')) + '">Call</a>' : '') + '</span>' : '') + '</div>' +
      (Number(D.total) > 0 ? '<div class="it-price">' + money(D.total) + '</div>' : '') + '</div>' +
      '<nav class="it-tabs" aria-label="Itinerary sections"><div class="it-wrap" role="tablist">' + ['Full Itinerary', 'Overview', 'Pricing'].filter(function (x) { return !(x === 'Pricing' && D.pricingHidden); }).map(function (x) { return '<button role="tab" aria-selected="' + (tab === x) + '" data-tab="' + x + '">' + x + '</button>'; }).join('') + '</div></nav>' +
      '<main class="it-wrap it-body">' + body + '</main><footer class="it-wrap it-foot">Prepared by ' + esc(D.agency || 'your travel advisor') + '. Itineraries can change with river and port conditions.</footer>' + drawer;
    if (det) { var b = root.querySelector('.it-drawer header button'); if (b) b.focus(); }
  }
  root.addEventListener('click', function (ev) {
    var t = ev.target.closest ? ev.target.closest('[data-tab],[data-d],[data-close]') : null; if (!t) return;
    if (t.hasAttribute('data-tab')) { tab = t.getAttribute('data-tab'); det = null; draw(); var tb = root.querySelector('.it-tabs'); if (tb && window.scrollY > tb.offsetTop) window.scrollTo(0, tb.offsetTop); }
    else if (t.hasAttribute('data-d')) { det = [Number(t.getAttribute('data-d')), Number(t.getAttribute('data-j'))]; draw(); }
    else { det = null; draw(); }
  });
  window.addEventListener('hashchange', function () { location.reload(); });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && det) { det = null; draw(); } });
})();
