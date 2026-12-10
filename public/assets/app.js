(function () {
'use strict';

/* ---------- helpers ---------- */
var $ = function (s, r) { return (r || document).querySelector(s); };
var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
var fmt = function (t) { return new Date(t).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); };
var fmtDate = function (t) { return new Date(t).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }); };
var fmtDeadline = function (v) { return fmtDate(v + 'T12:00:00+08:00'); };
var DAY = 864e5;
var daysAgo = function (t) { return Math.floor((Date.now() - t) / DAY); };
var agoText = function (t) { var d = daysAgo(t); return d <= 0 ? 'today' : d === 1 ? '1 day ago' : d + ' days ago'; };
var size = function (n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; };

var STATUS = { missing: ['Not uploaded', 'idle'], submitted: ['In review queue', 'info'], returned: ['Sent back', 'bad'], verified: ['Verified', 'ok'] };
var pill = function (label, tone) { return '<span class="pill ' + tone + '">' + esc(label) + '</span>'; };
var docPill = function (s) { return pill(STATUS[s][0], STATUS[s][1]); };
var tone = function (s) { var t = STATUS[s][1]; return t === 'idle' ? '' : t; };
var progressHTML = function (a) {
  var p = a.progress, parts = [];
  if (p.verified) parts.push(p.verified + ' verified');
  if (p.submitted) parts.push(p.submitted + ' in review');
  if (p.returned) parts.push(p.returned + ' sent back');
  if (p.missing) parts.push(p.missing + ' to upload');
  return '<div class="progress-box"><div class="progress-head"><span class="pct">' + p.percent + '%</span>' +
    '<span class="muted small">' + p.verified + ' of ' + p.total + ' requirements verified</span></div>' +
    '<progress class="progress" max="100" value="' + p.percent + '" aria-label="Requirements verified">' + p.percent + '%</progress>' +
    '<p class="small muted progress-legend">' + (parts.length ? parts.join(' &middot; ') : 'Nothing to upload yet') + '</p></div>';
};

var app = $('#app'), nav = $('#nav'), toastEl = $('#toast'), toastTimer;
function toast(msg, isError) {
  toastEl.textContent = msg;
  toastEl.className = 'on' + (isError ? ' err' : '');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(function () { toastEl.className = ''; }, isError ? 5200 : 3800);
}

function api(path, opts) {
  opts = opts || {};
  var init = { method: opts.method || 'GET', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'pup-ros' } };
  // Laravel puts its CSRF token in the XSRF-TOKEN cookie; send it back in a header.
  var xsrf = document.cookie.split('; ').filter(function (c) { return c.indexOf('XSRF-TOKEN=') === 0; })[0];
  if (xsrf) init.headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrf.slice(11));
  if (opts.body) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opts.body); }
  if (opts.form) init.body = opts.form;
  return fetch('/api' + path, init).then(function (r) {
    return r.json().catch(function () { return null; }).then(function (data) {
      if (!r.ok) {
        var e = new Error((data && (data.error || data.message)) || 'Request failed.');
        e.status = r.status;
        throw e;
      }
      return data;
    });
  });
}

/* ---------- state ---------- */
var cfg = null, me = null, seq = 0;
var R = { queue: [], applicants: [], audit: [], summary: null, selId: null, checks: {}, q: '', more: true };
var trackRef = '', trackResult = null, trackError = '';

function currentView() {
  var h = location.hash.replace('#', '');
  if (h === 'tracker') return 'tracker';
  if (!me) return h === 'register' ? 'register' : 'login';
  return me.role === 'registrar' ? 'registrar' : 'application';
}

function renderNav() {
  var v = currentView(), links = [];
  if (!me) { links.push(['#login', 'Log in', 'login']); links.push(['#register', 'Register', 'register']); }
  else if (me.role === 'registrar') links.push(['#registrar', 'Registrar desk', 'registrar']);
  else links.push(['#application', 'My application', 'application']);
  links.push(['#tracker', 'Public tracker', 'tracker']);
  nav.innerHTML = '<nav class="seg" aria-label="Main">' + links.map(function (l) {
    return '<a href="' + l[0] + '"' + (l[2] === v ? ' aria-current="page"' : '') + '>' + l[1] + '</a>';
  }).join('') + '</nav>' +
    (me ? '<div class="who"><span>' + esc(me.name) + '</span><button class="btn sm" type="button" data-act="logout">Log out</button></div>' : '');
}

/* ---------- views: log in / register (separate pages) ---------- */
var LOGO = document.body.getAttribute('data-logo') || 'assets/logo.png';

function authSide(eyebrow, title, text) {
  return '<aside class="auth-side"><img class="logo" src="' + esc(LOGO) + '" alt="" width="96" height="96">' +
    '<span class="eyebrow">' + esc(eyebrow) + '</span><h2>' + esc(title) + '</h2><p>' + esc(text) + '</p>' +
    '<ul class="reqs">' + cfg.documents.map(function (d) { return '<li><div>' + esc(d.name) + '<span>' + esc(d.purpose) + '</span></div></li>'; }).join('') + '</ul>' +
    '<p class="auth-note">Deadline: ' + esc(fmtDeadline(cfg.deadline)) + '. Accepted files: PDF, JPG or PNG, up to 5 MB each.</p></aside>';
}

function loginHTML() {
  return '<div class="auth">' +
    authSide('Polytechnic University of the Philippines', 'Welcome back', 'Log in to upload your documents and follow your clearance.') +
    '<form class="auth-main" data-form="login" novalidate><h1>Log in</h1>' +
    '<p class="muted">Students and registrar staff log in here.</p>' +
    '<div class="field"><label for="l-email">Email</label><input type="email" id="l-email" autocomplete="username" placeholder="you@example.com" required></div>' +
    '<div class="field"><label for="l-pass">Password</label><input type="password" id="l-pass" autocomplete="current-password" required></div>' +
    '<p class="form-error" id="l-err" role="alert"></p>' +
    '<button class="btn primary wide" type="submit">Log in</button>' +
    '<p class="auth-switch">No account yet? <a href="#register">Register as a student</a></p>' +
    '<p class="auth-switch">Only checking progress? <a href="#tracker">Use the public tracker</a></p></form></div>';
}

function registerHTML() {
  return '<div class="auth">' +
    authSide('Polytechnic University of the Philippines', 'Submit your requirements online', 'Create an account, upload four documents, and the registrar will verify them. Your reference code lets you follow progress at any time.') +
    '<form class="auth-main" data-form="register" novalidate><h1>Create an account</h1>' +
    '<div class="field"><label for="r-name">Full name</label><input type="text" id="r-name" autocomplete="name" placeholder="Juan Dela Cruz" required></div>' +
    '<div class="field"><label for="r-prog">Program</label><select id="r-prog">' + cfg.programs.map(function (p) { return '<option>' + esc(p) + '</option>'; }).join('') + '</select></div>' +
    '<div class="field"><label for="r-email">Email</label><input type="email" id="r-email" autocomplete="email" placeholder="you@example.com" required></div>' +
    '<div class="field"><label for="r-pass">Password</label><input type="password" id="r-pass" autocomplete="new-password" minlength="8" required><span class="muted small">At least 8 characters.</span></div>' +
    '<p class="form-error" id="r-err" role="alert"></p>' +
    '<button class="btn primary wide" type="submit">Register and get reference code</button>' +
    '<p class="auth-switch">Already have an account? <a href="#login">Log in</a></p></form></div>';
}

/* ---------- views: student ---------- */
function studentHTML(a) {
  var h = '<section class="panel"><div class="row between start">' +
    '<div class="col tight grow"><h1 class="sm">' + esc(a.name) + '</h1><p class="muted">' + esc(a.program) + ' &middot; ' + esc(a.email) + '</p></div>' +
    '<div class="col tight"><span class="muted small">Your reference code</span><div class="code"><b>' + esc(a.ref) + '</b><button class="btn sm" type="button" data-act="copy" data-ref="' + esc(a.ref) + '">Copy</button></div></div></div>' +
    progressHTML(a) +
    '<div class="row between"><span class="small muted">Deadline: ' + esc(fmtDeadline(a.deadline)) + '</span>' + pill(a.status.label, a.status.tone) + '</div></section>';

  if (a.clearance) {
    h += '<section class="slip"><h3>Clearance slip</h3><p class="no">' + esc(a.clearance.number) + '</p>' +
      '<p>' + esc(a.name) + ' is cleared for enrollment in ' + esc(a.program) + '.</p>' +
      '<p class="small muted">Issued ' + esc(fmtDate(a.clearance.issuedAt)) + '. Show this slip, or your reference code, at enrollment.</p></section>';
  }

  h += '<section class="panel"><h2>Your requirements</h2><div class="docs">' + a.documents.map(function (d) {
    var label = d.status === 'returned' ? 'Upload corrected copy' : d.status === 'missing' ? 'Upload' : 'Replace file';
    var accept = d.accepts === 'image' ? '.jpg,.jpeg,.png,image/jpeg,image/png' : '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png';
    var act = d.status === 'verified' ? '' :
      '<label class="btn sm file-btn' + (d.status === 'missing' || d.status === 'returned' ? ' primary' : '') + '" for="up-' + d.type + '">' + label +
      '</label><input class="hidden-input" type="file" id="up-' + d.type + '" data-up="' + d.type + '" accept="' + accept + '">' +
      (d.removable ? '<button class="btn sm danger" type="button" data-remove="' + d.type + '" data-name="' + esc(d.name) + '">Remove</button>' : '');
    var file = d.fileName
      ? '<span class="small"><a href="/api/my/documents/' + d.type + '/file" target="_blank" rel="noopener">' + esc(d.fileName) + '</a> <span class="muted">&middot; ' + size(d.size) + ' &middot; uploaded ' + esc(fmt(d.submittedAt)) + '</span></span>'
      : '';
    var hint = d.accepts === 'image' ? ' JPG or PNG image only.' : '';
    return '<div class="doc"><div class="meta"><b>' + esc(d.name) + '</b><span class="muted small">' + esc(d.purpose) + esc(hint ? (d.purpose ? ' ' : '') + hint.trim() : '') + '</span>' + file + '</div>' +
      '<div class="act">' + docPill(d.status) + act + '</div>' +
      (d.status === 'returned' ? '<div class="note"><b>Registrar remarks:</b> ' + esc(d.remarks) + '</div>' : '') + '</div>';
  }).join('') + '</div><p class="muted small">Accepted files: PDF, JPG or PNG, up to 5 MB each. Uploaded the wrong file? Use Remove, it works from any device you log in on.</p></section>';

  if (a.risk.length) {
    h += '<section class="panel"><div class="row">' + pill('Action needed', 'warn') + '</div><p>' + a.risk.map(esc).join('. ') + '. Upload what is missing so the registrar can finish your clearance.</p></section>';
  }

  if (a.notices.length) {
    h += '<section class="panel"><h2>Notices</h2><ul class="notices">' + a.notices.slice(0, 8).map(function (n) {
      return '<li class="' + (n.readAt ? '' : 'new') + '"><time>' + esc(fmt(n.createdAt)) + '</time><span>' + esc(n.message) + '</span></li>';
    }).join('') + '</ul></section>';
  }
  return h;
}

function renderStudent(s) {
  return api('/my/application').then(function (a) {
    if (s !== seq) return;
    app.innerHTML = studentHTML(a);
    if (a.notices.some(function (n) { return !n.readAt; })) api('/my/notices/read', { method: 'POST' }).catch(function () {});
  });
}

/* ---------- views: registrar ---------- */
function loadRegistrar() {
  return Promise.all([
    api('/registrar/summary'), api('/registrar/queue'),
    api('/registrar/applicants' + (R.q ? '?q=' + encodeURIComponent(R.q) : '')),
    api('/registrar/audit?limit=15')
  ]).then(function (r) {
    R.summary = r[0]; R.queue = r[1]; R.applicants = r[2]; R.audit = r[3]; R.more = r[3].length === 15;
    if (!R.queue.some(function (i) { return i.id === R.selId; })) R.selId = R.queue.length ? R.queue[0].id : null;
  });
}

function applicantRows(list) {
  if (!list.length) return '<tr><td colspan="5"><div class="empty">No applicants match.</div></td></tr>';
  return list.map(function (a) {
    var st = a.clearedAt ? pill('Cleared', 'ok')
      : a.risk.length ? pill('At risk', 'warn') + a.risk.map(function (t) { return '<span class="why">' + esc(t) + '</span>'; }).join('')
      : pill(a.status.label, a.status.tone);
    var act = '<span class="muted small">None needed</span>';
    if (a.risk.length) {
      act = a.remindedAt && Date.now() - a.remindedAt < DAY
        ? '<span class="small muted">Reminder sent ' + esc(fmt(a.remindedAt)) + '</span>'
        : '<button class="btn sm" type="button" data-act="remind" data-id="' + a.id + '">Send reminder</button>';
    }
    return '<tr><td><b>' + esc(a.name) + '</b><br><span class="mono muted small">' + esc(a.ref) + '</span><br><span class="muted small">' + esc(a.program) + '</span></td>' +
      '<td><div class="dots">' + a.documents.map(function (d) { return '<i class="' + tone(d.status) + '" title="' + esc(d.name + ': ' + STATUS[d.status][0]) + '"></i>'; }).join('') + '</div><span class="small muted">' + a.progress.verified + ' of ' + a.progress.total + ' verified</span></td>' +
      '<td>' + esc(agoText(a.touchedAt)) + '<br><span class="muted small">' + esc(fmt(a.touchedAt)) + '</span></td><td>' + st + '</td><td>' + act + '</td></tr>';
  }).join('');
}

function auditItems(list) {
  return list.map(function (e) {
    return '<li><time>' + esc(fmt(e.ts)) + '</time><span class="actor">' + esc(e.actor) + '</span><span>' + esc(e.message) + (e.ref ? ' <span class="mono muted small">' + esc(e.ref) + '</span>' : '') + '</span></li>';
  }).join('');
}

function reviewPanel() {
  var cur = R.queue.filter(function (i) { return i.id === R.selId; })[0];
  if (!cur) return '<section class="panel"><div class="empty">Select a document from the queue to open its checklist.</div></section>';
  var spec = { checklist: cur.checklist || [] };
  var cs = R.checks[cur.id] = R.checks[cur.id] || spec.checklist.map(function () { return false; });
  return '<section class="panel" id="review"><div class="col tight"><h2>' + esc(cur.docName) + '</h2>' +
    '<p class="muted small">' + esc(cur.name) + ' &middot; ' + esc(cur.program) + ' &middot; <span class="mono">' + esc(cur.ref) + '</span></p>' +
    '<p class="small">File: <b>' + esc(cur.fileName) + '</b> (' + size(cur.size) + ') &middot; uploaded ' + esc(fmt(cur.submittedAt)) + '</p>' +
    '<div class="row"><a class="btn sm" href="/api/registrar/documents/' + cur.id + '/file" target="_blank" rel="noopener">Open file</a>' +
    '<a class="btn sm" href="/api/registrar/documents/' + cur.id + '/file?download=1">Download</a></div></div><hr class="hr">' +
    '<div class="col snug"><h3>Verification checklist</h3><ul class="checks">' + spec.checklist.map(function (c, i) {
      return '<li><label><input type="checkbox" data-check="' + i + '"' + (cs[i] ? ' checked' : '') + '><span>' + esc(c) + '</span></label></li>';
    }).join('') + '</ul></div><hr class="hr">' +
    '<div class="decide"><div class="col snug"><h3>Document is valid</h3><p class="muted small">Marks it Verified and records it in the audit trail.</p>' +
    '<button class="btn good" type="button" data-act="verify" id="btn-verify" disabled>Mark Verified</button></div>' +
    '<div class="col snug"><h3>Document is not valid</h3><div class="field"><label for="remarks">Required remarks for the student</label>' +
    '<textarea id="remarks" maxlength="500" placeholder="Explain what needs to be fixed"></textarea></div>' +
    '<button class="btn danger" type="button" data-act="return" id="btn-return" disabled>Send back with remarks</button></div></div></section>';
}

function registrarHTML() {
  var s = R.summary;
  return '<section class="intro"><h1>Registrar desk</h1><p class="lede">Review documents oldest first. Verify a document only after every checklist item is confirmed. Otherwise send it back with remarks.</p></section>' +
    '<div class="row between start"><dl class="stats"><div><dd>' + s.inQueue + '</dd><dt>In review queue</dt></div><div><dd>' + s.atRisk + '</dd><dt>At risk</dt></div><div><dd>' + s.cleared + '</dd><dt>Cleared</dt></div><div><dd>' + s.applicants + '</dd><dt>Applicants</dt></div></dl>' +
    '<form class="deadline-form" data-form="deadline"><div class="field"><label for="deadline">Document deadline</label><input type="date" id="deadline" value="' + esc(s.deadline) + '" required></div><button class="btn sm" type="submit">Save deadline</button></form></div>' +
    '<div class="split"><section class="panel"><div class="row between"><h2>Review queue</h2><span class="muted small">Oldest first</span></div>' +
    (R.queue.length
      ? '<ul class="queue">' + R.queue.map(function (i) {
        return '<li><button type="button" class="qitem" data-act="select" data-id="' + i.id + '" aria-current="' + (i.id === R.selId) + '"><b>' + esc(i.docName) + '</b><span>' + esc(i.name) + ' &middot; <span class="mono">' + esc(i.ref) + '</span></span><span>Waiting since ' + esc(fmt(i.submittedAt)) + ' (' + esc(agoText(i.submittedAt)) + ')</span></button></li>';
      }).join('') + '</ul>'
      : '<div class="empty">The queue is clear. New uploads will appear here.</div>') + '</section>' + reviewPanel() + '</div>' +
    '<section class="col snug"><div class="row between"><h2>Applicants</h2><input class="search" type="search" id="search" placeholder="Search name, code or email" aria-label="Search applicants" value="' + esc(R.q) + '"></div>' +
    '<div class="tablewrap"><table><thead><tr><th>Applicant</th><th>Documents</th><th>Last activity</th><th>Status</th><th>Action</th></tr></thead><tbody id="applicant-rows">' + applicantRows(R.applicants) + '</tbody></table></div>' +
    '<p class="muted small">An applicant is flagged At risk when documents are still needed within 7 days of the ' + esc(fmtDeadline(s.deadline)) + ' deadline, or when nothing has happened for 14 days or more.</p></section>' +
    '<section class="panel"><h2>Audit trail</h2><ul class="audit" id="audit-list">' + (R.audit.length ? auditItems(R.audit) : '<li><span>No activity yet.</span></li>') + '</ul>' +
    '<div id="audit-more">' + (R.more ? '<button class="btn sm" type="button" data-act="more-audit">Show older entries</button>' : '') + '</div></section>';
}

function syncReview() {
  var v = $('#btn-verify'), r = $('#remarks'), rb = $('#btn-return');
  if (v) { var cs = R.checks[R.selId] || []; v.disabled = !cs.length || !cs.every(Boolean); }
  if (rb) rb.disabled = !r || r.value.trim().length < 5;
}

function renderRegistrar(s) {
  return loadRegistrar().then(function () {
    if (s !== seq) return;
    app.innerHTML = registrarHTML();
    syncReview();
  });
}

/* ---------- views: public tracker ---------- */
function trackerHTML() {
  var h = '<section class="intro"><h1>Track your application</h1><p class="lede">Enter a reference code to see where each document stands. This page shows status only. No names, files or remarks are shown.</p></section>' +
    '<form class="panel" data-form="track" novalidate><div class="field"><label for="t-code">Reference code</label><input type="text" id="t-code" placeholder="PUPC-26-0001" autocapitalize="characters" autocomplete="off" value="' + esc(trackRef) + '"></div>' +
    '<div><button class="btn primary" type="submit">Check status</button></div></form>';
  if (trackResult) {
    var t = trackResult;
    h += '<section class="panel"><div class="row between"><h2 class="mono">' + esc(t.ref) + '</h2>' + pill(t.status.label, t.status.tone) + '</div>' + bar(t.documents) +
      '<div class="docs">' + t.documents.map(function (d) { return '<div class="doc"><div class="meta"><b>' + esc(d.name) + '</b></div><div class="act">' + docPill(d.status) + '</div></div>'; }).join('') + '</div>' +
      '<p class="muted small">Last updated ' + esc(fmt(t.updatedAt)) + '. ' + (t.cleared ? 'The clearance slip is available in the student account.' : 'Log in to upload or replace documents.') + '</p></section>';
  } else if (trackError) {
    h += '<div class="empty">' + esc(trackError) + '</div>';
  }
  return h;
}

/* ---------- router ---------- */
function render() {
  var v = currentView(), s = ++seq;
  document.body.classList.toggle('has-photo', v === 'login' || v === 'register' || v === 'tracker');
  renderNav();
  var p;
  if (v === 'login') { app.innerHTML = loginHTML(); p = Promise.resolve(); }
  else if (v === 'register') { app.innerHTML = registerHTML(); p = Promise.resolve(); }
  else if (v === 'tracker') { app.innerHTML = trackerHTML(); p = Promise.resolve(); }
  else if (v === 'registrar') p = renderRegistrar(s);
  else p = renderStudent(s);
  return p.catch(function (e) {
    if (e.status === 401) { me = null; render(); return; }
    app.innerHTML = '<div class="empty">' + esc(e.message) + ' <button class="btn sm" type="button" data-act="retry">Try again</button></div>';
  });
}

function busy(btn, on) { if (btn) { btn.disabled = on; btn.classList.toggle('busy', on); } }
// onError (optional) handles a failed request itself, e.g. by showing a message next to a form field.
function guard(btn, promise, ok, onError) {
  busy(btn, true);
  return promise.then(function (r) { busy(btn, false); return ok ? ok(r) : r; }, function (e) {
    busy(btn, false);
    if (onError) { onError(e); return; }
    if (e.status === 401) { me = null; render(); return; }
    toast(e.message, true);
    if (e.status === 409) render();
  });
}

/* ---------- events ---------- */
document.addEventListener('click', function (e) {
  var rm = e.target.closest('[data-remove]');
  if (rm) {
    if (!window.confirm('Remove your uploaded file for ' + rm.dataset.name + '? You can upload a new one afterwards.')) return;
    guard(rm, api('/my/documents/' + rm.dataset.remove, { method: 'DELETE' }), function () {
      toast('File removed. You can upload a new one.'); return render();
    }, function (x) { toast(x.message, true); if (x.status === 409 || x.status === 401) render(); });
    return;
  }
  var b = e.target.closest('[data-act]'); if (!b) return;
  var act = b.dataset.act;
  if (act === 'logout') {
    api('/auth/logout', { method: 'POST' }).catch(function () {}).then(function () { me = null; R.selId = null; R.checks = {}; location.hash = '#login'; render(); });
  } else if (act === 'retry') render();
  else if (act === 'copy') {
    (navigator.clipboard && navigator.clipboard.writeText ? navigator.clipboard.writeText(b.dataset.ref) : Promise.reject())
      .then(function () { toast('Reference code copied.'); }, function () { toast('Select the code and copy it by hand.', true); });
  } else if (act === 'select') { R.selId = Number(b.dataset.id); app.innerHTML = registrarHTML(); syncReview(); }
  else if (act === 'verify') {
    guard(b, api('/registrar/documents/' + R.selId + '/verify', { method: 'POST', body: { checks: R.checks[R.selId] } }), function (r) {
      delete R.checks[R.selId];
      toast(r.cleared ? 'Verified. Every requirement is done, so the clearance slip was issued.' : 'Document verified.');
      return render();
    });
  } else if (act === 'return') {
    guard(b, api('/registrar/documents/' + R.selId + '/return', { method: 'POST', body: { remarks: $('#remarks').value } }), function () {
      delete R.checks[R.selId]; toast('Sent back. The student is notified.'); return render();
    });
  } else if (act === 'remind') {
    guard(b, api('/registrar/applicants/' + b.dataset.id + '/remind', { method: 'POST' }), function () { toast('Reminder sent to the student.'); return render(); });
  } else if (act === 'more-audit') {
    guard(b, api('/registrar/audit?limit=15&offset=' + R.audit.length), function (rows) {
      R.audit = R.audit.concat(rows); R.more = rows.length === 15;
      $('#audit-list').insertAdjacentHTML('beforeend', auditItems(rows));
      $('#audit-more').innerHTML = R.more ? '<button class="btn sm" type="button" data-act="more-audit">Show older entries</button>' : '';
    });
  }
});

document.addEventListener('submit', function (e) {
  var f = e.target.dataset.form; if (!f) return;
  e.preventDefault();
  var btn = e.target.querySelector('button[type=submit]');
  if (f === 'register') {
    var err = $('#r-err'); err.textContent = '';
    guard(btn, api('/auth/register', { method: 'POST', body: {
      name: $('#r-name').value, program: $('#r-prog').value, email: $('#r-email').value, password: $('#r-pass').value } }),
    function () { return refreshMe().then(function () { location.hash = '#application'; return render(); }).then(function () { toast('Account created. Your reference code is ready.'); }); },
    function (x) { err.textContent = x.message; });
  } else if (f === 'login') {
    var lerr = $('#l-err'); lerr.textContent = '';
    guard(btn, api('/auth/login', { method: 'POST', body: { email: $('#l-email').value, password: $('#l-pass').value } }),
    function () { return refreshMe().then(function () { location.hash = me && me.role === 'registrar' ? '#registrar' : '#application'; return render(); }); },
    function (x) { lerr.textContent = x.message; });
  } else if (f === 'deadline') {
    guard(btn, api('/registrar/settings', { method: 'PUT', body: { deadline: $('#deadline').value } }), function (r) {
      cfg.deadline = r.deadline; toast('Deadline saved.'); return render();
    });
  } else if (f === 'track') {
    trackRef = $('#t-code').value.trim().toUpperCase(); trackResult = null; trackError = '';
    guard(btn, api('/track/' + encodeURIComponent(trackRef)).then(function (r) { trackResult = r; }, function (x) { trackError = x.message; if (x.status === 429) throw x; }),
      function () { app.innerHTML = trackerHTML(); });
  }
});

document.addEventListener('change', function (e) {
  var t = e.target;
  if (t.dataset.up) {
    var file = t.files && t.files[0]; if (!file) return;
    if (file.size > 5 * 1024 * 1024) { toast('That file is over 5 MB. Choose a smaller scan.', true); t.value = ''; return; }
    var fd = new FormData(); fd.append('file', file);
    toast('Uploading ' + file.name + '...');
    api('/my/documents/' + t.dataset.up, { method: 'POST', form: fd }).then(function () {
      toast('Uploaded. The document joined the registrar review queue.'); return render();
    }, function (x) { toast(x.message, true); if (x.status === 409 || x.status === 401) render(); t.value = ''; });
  } else if (t.dataset.check !== undefined) {
    R.checks[R.selId][Number(t.dataset.check)] = t.checked; syncReview();
  }
});

var searchTimer;
document.addEventListener('input', function (e) {
  if (e.target.id === 'remarks') syncReview();
  else if (e.target.id === 'search') {
    clearTimeout(searchTimer);
    var v = e.target.value;
    searchTimer = setTimeout(function () {
      R.q = v.trim();
      api('/registrar/applicants' + (R.q ? '?q=' + encodeURIComponent(R.q) : '')).then(function (list) {
        R.applicants = list; var tb = $('#applicant-rows'); if (tb) tb.innerHTML = applicantRows(list);
      }).catch(function (x) { toast(x.message, true); });
    }, 250);
  }
});

window.addEventListener('hashchange', function () { render(); window.scrollTo(0, 0); });

/* ---------- boot ---------- */
function refreshMe() { return api('/me').then(function (r) { me = r.user; }); }
Promise.all([api('/config'), refreshMe()]).then(function (r) { cfg = r[0]; return render(); }).catch(function (e) {
  app.innerHTML = '<div class="empty">The server could not be reached. ' + esc(e.message) + '</div>';
});
})();
