/* FitSmart trainer web dashboard. Uses the same API as the mobile app (/api/v1/trainer/...).
 * The login token is in an HttpOnly cookie; every call sends X-FS-Web: 1 so the API accepts it. */
(function () {
  'use strict';

  const API = '../api/v1';
  const view = document.getElementById('tw-view');
  const title = document.getElementById('tw-title');

  // ------------------------------------------------------------------ helpers
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const inr = (n) => (Number(n) < 0 ? '−' : '') + '₹' + Math.abs(Number(n || 0)).toLocaleString('en-IN', { maximumFractionDigits: 0 });
  const fmtDate = (d) => {
    if (!d) return '';
    const x = new Date(String(d).slice(0, 10) + 'T00:00:00');
    return isNaN(x) ? esc(d) : x.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
  };
  const ymd = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  const today = () => ymd(new Date());
  const key = () => (window.crypto && crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random());
  const pill = (text, cls) => `<span class="pill pill-${esc(cls || text)}">${esc(text)}</span>`;

  class ApiError extends Error {
    constructor(msg, code, fields, extra) { super(msg); this.code = code; this.fields = fields || {}; this.extra = extra || {}; }
  }

  async function api(method, path, body, opts = {}) {
    const headers = { 'X-FS-Web': '1', Accept: 'application/json' };
    let payload;
    if (body instanceof FormData) payload = body;
    else if (body !== undefined) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
    if (method === 'POST') headers['Idempotency-Key'] = key();
    let res;
    try {
      res = await fetch(API + path, { method, headers, body: payload, credentials: 'same-origin', cache: 'no-store' });
    } catch (e) {
      throw new ApiError('No internet connection. Please try again.', 'NETWORK');
    }
    if (res.status === 401) { location.href = '../admin/login.php'; throw new ApiError('Please log in again.', 'AUTH'); }
    let j = null;
    try { j = await res.json(); } catch (e) { /* not json */ }
    if (!res.ok || !j || j.status === false) {
      const er = (j && j.error) || {};
      const fields = er.fields || {};
      const first = Object.values(fields)[0];
      throw new ApiError(first || er.message || 'Something went wrong. Please try again.', er.code || 'ERROR', fields, er);
    }
    return opts.full ? j : j.data;
  }
  const get = (p, q) => api('GET', p + (q ? '?' + new URLSearchParams(q) : ''));
  const post = (p, b) => api('POST', p, b ?? {});
  const put = (p, b) => api('PUT', p, b ?? {});
  const del = (p, b) => api('DELETE', p, b);

  function toast(msg, error) {
    const box = document.getElementById('tw-toast');
    const el = document.createElement('div');
    el.className = 'alert ' + (error ? 'alert-danger' : 'alert-success') + ' shadow-sm py-2';
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(() => el.remove(), error ? 6000 : 3500);
  }
  const fail = (e) => toast(e.message || String(e), true);

  /** Simple modal with a form. onSubmit(form) returns a promise; on success the modal closes. */
  function modal(heading, inner, onSubmit, okLabel = 'Save') {
    const wrap = document.createElement('div');
    wrap.className = 'tw-modal';
    wrap.innerHTML = `<form class="fm-card" novalidate><div class="d-flex align-items-center mb-3"><h5 class="m-0">${esc(heading)}</h5>
      <button type="button" class="btn-close ms-auto" data-x aria-label="Close"></button></div>${inner}
      <div class="text-danger small mb-2" data-err></div>
      ${onSubmit ? `<div class="d-flex gap-2 justify-content-end"><button type="button" class="btn btn-ghost" data-x>Cancel</button><button class="btn btn-fm" data-ok>${esc(okLabel)}</button></div>` : ''}</form>`;
    document.body.appendChild(wrap);
    const close = () => wrap.remove();
    wrap.querySelectorAll('[data-x]').forEach((b) => b.addEventListener('click', close));
    wrap.addEventListener('click', (e) => { if (e.target === wrap) close(); });
    const form = wrap.querySelector('form');
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!onSubmit) return;
      const btn = form.querySelector('[data-ok]');
      btn.disabled = true;
      form.querySelector('[data-err]').textContent = '';
      try { await onSubmit(form); close(); } catch (er) { form.querySelector('[data-err]').textContent = er.message || String(er); } finally { btn.disabled = false; }
    });
    const f = form.querySelector('input,select,textarea');
    if (f) f.focus();
    return { wrap, form, close };
  }
  const val = (form, name) => (form.elements[name] ? form.elements[name].value.trim() : '');
  const num = (form, name) => { const v = val(form, name); return v === '' ? undefined : Number(v); };

  function confirmBox(message, okLabel = 'OK') {
    return new Promise((resolve) => {
      const m = modal('Please confirm', `<p class="mb-3">${esc(message)}</p>`, async () => resolve(true), okLabel);
      m.wrap.querySelectorAll('[data-x]').forEach((b) => b.addEventListener('click', () => resolve(false)));
    });
  }

  const loading = () => { view.innerHTML = '<div class="tw-loading">Loading…</div>'; };
  const errorView = (e, retry) => {
    view.innerHTML = `<div class="fm-card text-center py-5"><div class="mb-3">${esc(e.message || e)}</div><button class="btn btn-fm" id="tw-retry">Try again</button></div>`;
    document.getElementById('tw-retry').onclick = retry;
  };

  // ------------------------------------------------------------------ router
  const routes = {};
  function route() {
    const h = location.hash.replace(/^#\/?/, '') || 'home';
    const [name, arg] = h.split('/');
    const fn = routes[name] || routes.home;
    document.querySelectorAll('#tw-nav a[data-r]').forEach((a) => a.classList.toggle('active', a.dataset.r === (name === 'trainee' ? 'trainees' : name)));
    const sel = document.getElementById('tw-mnav');
    if (sel) sel.value = name === 'trainee' ? 'trainees' : name;
    loading();
    const run = () => fn(arg).catch((e) => errorView(e, run));
    run();
  }
  window.addEventListener('hashchange', route);
  document.getElementById('tw-mnav')?.addEventListener('change', (e) => { location.hash = '#/' + e.target.value; });

  // ------------------------------------------------------------------ Home
  routes.home = async () => {
    title.textContent = 'Home';
    const d = await get('/trainer/home');
    const t = d.today || {};
    const list = (rows, extra) => rows.length
      ? rows.map((r) => `<a class="d-flex justify-content-between py-1 text-decoration-none" href="#/trainee/${r.id}"><span>${esc(r.name)}</span><span class="muted small">${extra(r)}</span></a>`).join('')
      : '<div class="muted small">Nobody right now.</div>';
    view.innerHTML = `
      <p class="muted mb-3">${esc(d.greeting)}${d.center_name ? ' · ' + esc(d.center_name) : ''}</p>
      <div class="row g-3 mb-3">
        ${kpi('Check-ins today', `${t.shakes_done ?? 0} / ${t.shakes_total ?? 0}`, '<a href="#/checkins">See selfies</a>')}
        ${kpi('Active trainees', t.active_trainees ?? 0, `${t.logged_pct ?? 0}% logged food today`)}
        ${kpi('Income this month', inr(d.month_income), '<a href="#/reports">Reports</a>')}
        ${kpi('Over calorie target', t.over_target ?? 0, 'today')}
      </div>
      <div class="row g-3">
        <div class="col-lg-6"><div class="fm-card h-100"><h5>Low balance</h5>${list(d.todo?.low_balance || [], (r) => inr(r.balance))}</div></div>
        <div class="col-lg-6"><div class="fm-card h-100"><h5>Package ending in 3 days</h5>${list(d.todo?.ending_soon || [], (r) => fmtDate(r.end_date))}</div></div>
      </div>`;
  };
  const kpi = (label, value, sub) => `<div class="col-6 col-xl-3"><div class="fm-card fm-kpi h-100"><div class="label">${esc(label)}</div><div class="value">${esc(value)}</div><div class="sub">${sub || ''}</div></div></div>`;

  // ------------------------------------------------------------------ Trainees
  let tState = { q: '', status: 'active', filter: '', page: 1 };
  routes.trainees = async () => {
    title.textContent = 'Trainees';
    const j = await api('GET', '/trainer/trainees?' + new URLSearchParams({ q: tState.q, status: tState.status, filter: tState.filter, page: tState.page, per_page: 25 }), undefined, { full: true });
    const items = j.data || [];
    const meta = j.meta || { page: 1, last_page: 1, total: items.length };
    view.innerHTML = `
      <form class="fm-filters" id="tf">
        <div><label class="form-label">Search</label><input name="q" class="form-control" value="${esc(tState.q)}" placeholder="Name or phone"></div>
        <div><label class="form-label">Status</label><select name="status" class="form-select">${['active', 'paused', 'completed', 'left', 'all'].map((s) => `<option ${tState.status === s ? 'selected' : ''}>${s}</option>`).join('')}</select></div>
        <div><label class="form-label">Show</label><select name="filter" class="form-select">
          ${[['', 'Everyone'], ['low_balance', 'Low balance'], ['ending_soon', 'Package ending soon'], ['shake_pending', 'Not checked in today'], ['not_logged', 'No food logged today']].map(([v, l]) => `<option value="${v}" ${tState.filter === v ? 'selected' : ''}>${l}</option>`).join('')}</select></div>
        <button class="btn btn-fm">Filter</button>
        <button type="button" class="btn btn-ghost ms-auto" id="t-add"><i class="bi bi-person-plus"></i> Add trainee</button>
      </form>
      <div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Name</th><th>Phone</th><th class="num">Balance</th><th>Package ends</th><th>Today</th><th>App</th></tr>
      ${items.map((t) => `<tr class="tw-row-link" data-id="${t.id}"><td class="fw-semibold">${esc(t.name)} ${t.status !== 'active' ? pill(t.status) : ''}</td><td>${esc(t.phone)}</td>
        <td class="num ${t.package?.low_balance ? 'text-danger fw-semibold' : ''}">${t.package ? inr(t.package.balance) : '<span class="muted">No package</span>'}</td>
        <td>${t.package?.end_date ? fmtDate(t.package.end_date) : ''}</td>
        <td class="small">${t.today?.shake_taken ? '✓ Checked in' : '<span class="muted">Not yet</span>'} · ${t.today?.kcal ?? 0} kcal</td>
        <td>${t.app_joined ? pill('joined', 'active') : pill('invited', 'pending')}</td></tr>`).join('') || '<tr><td colspan="6" class="text-center muted py-5">No trainees found.</td></tr>'}
      </table></div>
      <div class="d-flex align-items-center gap-2 mt-3 small"><span class="muted">${meta.total} trainee${meta.total === 1 ? '' : 's'}</span>
        <button class="btn btn-ghost btn-sm ms-auto" id="pp" ${meta.page <= 1 ? 'disabled' : ''}>Previous</button><span>Page ${meta.page} of ${meta.last_page}</span>
        <button class="btn btn-ghost btn-sm" id="pn" ${meta.page >= meta.last_page ? 'disabled' : ''}>Next</button></div>`;
    document.getElementById('tf').onsubmit = (e) => {
      e.preventDefault();
      const f = e.target;
      tState = { q: val(f, 'q'), status: val(f, 'status'), filter: val(f, 'filter'), page: 1 };
      route();
    };
    view.querySelectorAll('tr[data-id]').forEach((tr) => tr.addEventListener('click', () => { location.hash = '#/trainee/' + tr.dataset.id; }));
    document.getElementById('pp').onclick = () => { tState.page--; route(); };
    document.getElementById('pn').onclick = () => { tState.page++; route(); };
    document.getElementById('t-add').onclick = addTrainee;
  };

  function addTrainee() {
    modal('Add trainee', `
      <div class="row g-2">
        <div class="col-md-6"><label class="form-label">Name</label><input name="name" class="form-control" required></div>
        <div class="col-md-6"><label class="form-label">Mobile number</label><input name="phone" class="form-control" inputmode="numeric" maxlength="10" required></div>
        <div class="col-md-4"><label class="form-label">Gender</label><select name="gender" class="form-select"><option value="">-</option><option value="female">Female</option><option value="male">Male</option><option value="other">Other</option></select></div>
        <div class="col-md-4"><label class="form-label">Height (cm)</label><input name="height_cm" type="number" class="form-control"></div>
        <div class="col-md-4"><label class="form-label">Weight (kg)</label><input name="start_weight" type="number" step="0.1" class="form-control"></div>
        <div class="col-12"><label class="form-label">Goal</label><select name="goal" class="form-select"><option value="weight_loss">Weight loss</option><option value="weight_gain">Weight gain</option><option value="muscle_gain">Muscle gain</option><option value="healthy_life">Healthy life</option></select></div>
        <div class="col-12 form-check ms-1 mt-2"><input class="form-check-input" type="checkbox" name="informed" id="inf"><label class="form-check-label small" for="inf">I have told this person that their details will be stored in FitSmart.</label></div>
      </div>`, async (f) => {
      const r = await post('/trainer/trainees', {
        name: val(f, 'name'), phone: val(f, 'phone'), gender: val(f, 'gender') || undefined,
        height_cm: num(f, 'height_cm'), start_weight: num(f, 'start_weight'), goal: val(f, 'goal'),
        informed_trainee: f.elements.informed.checked,
      });
      toast('Trainee added.');
      location.hash = '#/trainee/' + r.id;
    }, 'Add trainee');
  }

  // ------------------------------------------------------------------ Trainee detail
  routes.trainee = async (id) => {
    const t = await get('/trainer/trainees/' + Number(id));
    title.textContent = t.name;
    const p = t.package;
    const [ledger, plans] = await Promise.all([
      p ? get('/trainer/packages/' + p.id + '/ledger').catch(() => []) : Promise.resolve([]),
      get('/trainer/meal-plans').catch(() => []),
    ]);
    const typeLabel = { purchase: 'Package', topup: 'Top-up', shake: 'Session', undo: 'Session undone', refund: 'Refund', adjust: 'Adjustment', carry_forward: 'Carried forward' };
    view.innerHTML = `
      <p><a href="#/trainees">← All trainees</a></p>
      <div class="row g-3">
        <div class="col-lg-4">
          <div class="fm-card mb-3">
            <h5>${esc(t.name)} ${pill(t.status)}</h5>
            <div class="small">${esc(t.phone)}</div>
            <div class="small muted mb-2">Joined ${fmtDate(t.joined_on)} · ${t.app_joined ? 'Uses the app' : 'Not on the app yet'}</div>
            <table class="small w-100">
              ${[['Goal', (t.goal || '').replace('_', ' ')], ['Height', t.height_cm ? t.height_cm + ' cm' : '-'], ['Start weight', t.start_weight ? t.start_weight + ' kg' : '-'],
                 ['Current weight', t.current_weight ? t.current_weight + ' kg' : '-'], ['Weight lost', (t.weight_lost || 0) + ' kg'], ['BMI', t.bmi ?? '-'], ['Streak', (t.streak || 0) + ' days']]
                .map(([k, v]) => `<tr><td class="muted py-1">${k}</td><td class="text-end fw-semibold">${esc(v)}</td></tr>`).join('')}
            </table>
          </div>
          <div class="fm-card">
            <h5>Diet plan</h5>
            <div class="small mb-2">${t.meal_plan ? esc(t.meal_plan.title) + ' · ' + esc(t.meal_plan.kcal) + ' kcal' : '<span class="muted">No plan assigned</span>'}</div>
            <div class="d-flex gap-2"><select class="form-select" id="mp">${plans.map((m) => `<option value="${m.id}">${esc(m.title)} (${m.kcal} kcal)</option>`).join('')}</select>
            <button class="btn btn-fm" id="mp-go" ${plans.length ? '' : 'disabled'}>Assign</button></div>
          </div>
        </div>
        <div class="col-lg-8">
          <div class="fm-card mb-3">
            <div class="d-flex align-items-center mb-2"><h5 class="m-0">Balance</h5>
              <div class="ms-auto d-flex gap-2">${p ? '<button class="btn btn-fm btn-sm" id="topup">Add credit</button>' : ''}<button class="btn btn-ghost btn-sm" id="newpkg">New package</button></div></div>
            ${p ? `<div class="row g-3">
                ${kpiS('Balance', inr(p.balance), p.low_balance ? 'Low balance' : '')}${kpiS('Session price', inr(p.shake_price), '')}
                ${kpiS('Sessions left', p.shakes_left ?? '-', '')}${kpiS('Ends', fmtDate(p.end_date), (p.days_left ?? '') + ' days left')}
              </div><div class="small muted mt-2">${esc(p.package_name || 'Package')} · Paid ${inr(p.amount_received)} of ${inr(p.amount)}${p.due_amount > 0 ? ' · <span class="text-danger">Due ' + inr(p.due_amount) + '</span>' : ''}</div>`
              : '<div class="muted">No active package. Create one to start sessions.</div>'}
          </div>
          <div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Date</th><th>Entry</th><th class="num">Amount</th><th class="num">Balance</th></tr>
            ${ledger.map((l) => `<tr><td class="small">${esc(String(l.created_at).slice(0, 16))}</td><td>${esc(typeLabel[l.type] || l.type)}${l.reason && String(l.reason).toLowerCase() !== String(typeLabel[l.type] || l.type).toLowerCase() && l.reason !== 'Package created' ? ' <span class="muted small">· ' + esc(l.reason) + '</span>' : ''}</td>
              <td class="num ${l.amount < 0 ? 'text-danger' : (l.amount > 0 ? 'text-success' : 'muted')}">${l.amount > 0 ? '+' : ''}${inr(l.amount)}</td><td class="num">${inr(l.balance_after)}</td></tr>`).join('') || '<tr><td colspan="4" class="text-center muted py-4">No entries yet.</td></tr>'}
          </table></div>
        </div>
      </div>`;
    document.getElementById('mp-go').onclick = async () => {
      try { await post('/trainer/trainees/' + t.id + '/meal-plan', { template_id: Number(document.getElementById('mp').value) }); toast('Diet plan assigned.'); route(); } catch (e) { fail(e); }
    };
    if (p) {
      document.getElementById('topup').onclick = () => modal('Add credit', `
        <label class="form-label">Credit to add (₹)</label><input name="amount" type="number" min="1" class="form-control mb-2" required>
        <label class="form-label">Money received now (₹)</label><input name="received" type="number" min="0" class="form-control mb-2" placeholder="Same as credit">
        <label class="form-label">Paid by</label><select name="mode" class="form-select mb-3">${modes()}</select>`, async (f) => {
        await post('/trainer/packages/' + p.id + '/topup', { amount: num(f, 'amount'), amount_received: num(f, 'received'), mode: val(f, 'mode') });
        toast('Credit added.');
        route();
      }, 'Add credit');
    }
    document.getElementById('newpkg').onclick = () => modal('New package', `
      <label class="form-label">Name</label><input name="name" class="form-control mb-2" placeholder="Monthly package">
      <div class="row g-2"><div class="col-6"><label class="form-label">Package amount (₹)</label><input name="amount" type="number" min="1" class="form-control" required></div>
      <div class="col-6"><label class="form-label">Received now (₹)</label><input name="received" type="number" min="0" class="form-control"></div>
      <div class="col-6"><label class="form-label">Session price (₹)</label><input name="price" type="number" min="1" class="form-control" placeholder="Your default"></div>
      <div class="col-6"><label class="form-label">Valid for (days)</label><input name="days" type="number" min="1" class="form-control" value="30"></div>
      <div class="col-6"><label class="form-label">Paid by</label><select name="mode" class="form-select">${modes()}</select></div></div>
      ${p ? '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="carry" id="cf" checked><label class="form-check-label small" for="cf">Move the old balance into this package</label></div>' : ''}`, async (f) => {
      await post('/trainer/trainees/' + t.id + '/packages', {
        package_name: val(f, 'name') || undefined, amount: num(f, 'amount'), amount_received: num(f, 'received'),
        shake_price: num(f, 'price'), duration_days: num(f, 'days'), mode: val(f, 'mode'),
        carry_forward: f.elements.carry ? f.elements.carry.checked : undefined,
      });
      toast('Package created.');
      route();
    }, 'Create package');
  };
  const kpiS = (l, v, s) => `<div class="col-6 col-md-3"><div class="fm-kpi"><div class="label">${esc(l)}</div><div class="value" style="font-size:20px">${esc(v)}</div><div class="sub">${esc(s)}</div></div></div>`;
  const modes = () => ['cash', 'upi', 'card', 'bank', 'other'].map((m) => `<option value="${m}">${m.toUpperCase()}</option>`).join('');

  // ------------------------------------------------------------------ Check-ins
  let ciDate = today();
  routes.checkins = async () => {
    title.textContent = 'Check-ins';
    const d = await get('/trainer/checkins', { date: ciDate });
    view.innerHTML = `
      <div class="fm-filters"><div><label class="form-label">Date</label><input type="date" id="cd" class="form-control" value="${esc(ciDate)}" max="${today()}"></div></div>
      <div class="row g-3 mb-3">${kpi('Checked in', `${d.count} / ${d.active}`, 'active trainees')}${kpi('Sessions value', inr(d.income), '')}</div>
      <div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Selfie</th><th>Name</th><th>Time</th><th>How</th><th>Items</th><th class="num">Amount</th><th></th></tr>
      ${d.items.map((s) => `<tr><td>${s.selfie_thumb_url ? `<a href="${esc(s.selfie_url)}" target="_blank" rel="noopener"><img class="tw-thumb" src="${esc(s.selfie_thumb_url)}" alt=""></a>` : '<div class="tw-thumb"></div>'}</td>
        <td class="fw-semibold"><a href="#/trainee/${s.trainee_id}">${esc(s.name)}</a></td><td>${esc(s.time)}</td>
        <td class="small">${s.source === 'selfie' ? 'Selfie' + (s.distance_m != null ? ' · ' + s.distance_m + ' m away' : '') : 'Marked by you'}</td>
        <td class="small">${esc(s.includes)}</td><td class="num">${inr(s.amount)}</td>
        <td><button class="btn btn-ghost btn-sm" data-undo="${s.id}" data-name="${esc(s.name)}">Undo</button></td></tr>`).join('') || '<tr><td colspan="7" class="text-center muted py-5">No check-ins on this day.</td></tr>'}
      </table></div>`;
    document.getElementById('cd').onchange = (e) => { ciDate = e.target.value || today(); route(); };
    view.querySelectorAll('[data-undo]').forEach((b) => b.addEventListener('click', () => {
      const past = ciDate !== today();
      modal('Undo session of ' + b.dataset.name + '?', `<p class="small">The amount goes back to their balance and the stock goes back.</p>
        ${past ? '<label class="form-label">Reason</label><input name="reason" class="form-control mb-3" required>' : ''}`, async (f) => {
        await del('/trainer/shakes/' + b.dataset.undo, past ? { reason: val(f, 'reason') } : undefined);
        toast('Session undone.');
        route();
      }, 'Undo');
    }));
  };

  // ------------------------------------------------------------------ Session setup
  routes.setup = async () => {
    title.textContent = 'Session setup';
    const d = await get('/trainer/session-setup');
    const chosen = Object.fromEntries((d.items || []).map((i) => [i.product_id, i.qty]));
    let lat = d.club_lat, lng = d.club_lng, clear = false;
    view.innerHTML = `
      <div class="row g-3"><div class="col-xl-7">
        <div class="fm-card mb-3"><h5>Price of one session</h5>
          <p class="small muted">Taken from the member's balance at every check-in. New members get ${inr(d.join_credit)} free credit when they join with your club code.</p>
          <div class="input-group" style="max-width:220px"><span class="input-group-text">₹</span><input id="price" type="number" min="1" class="form-control" value="${esc(d.price)}"></div></div>
        <div class="fm-card mb-3"><h5>Each session includes</h5>
          ${(d.products || []).length ? (d.products || []).map((p) => `<div class="d-flex align-items-center gap-2 py-1 border-bottom">
              <input class="form-check-input mt-0" type="checkbox" data-p="${p.id}" ${chosen[p.id] ? 'checked' : ''}>
              <div class="flex-grow-1"><div class="fw-semibold">${esc(p.name)}</div><div class="small ${p.is_low ? 'text-danger' : 'muted'}">In stock: ${esc(p.stock)} ${esc(p.unit)}</div></div>
              <input type="number" min="0.5" max="10" step="0.5" class="form-control" style="width:90px" data-q="${p.id}" value="${chosen[p.id] || 1}"><span class="small muted" style="width:60px">${esc(p.unit)}</span></div>`).join('')
            : '<div class="muted">Add your products in <a href="#/stock">Stock</a> first, like Shake or Fresh tea.</div>'}
        </div>
      </div><div class="col-xl-5">
        <div class="fm-card mb-3"><h5>Club location</h5>
          <p class="small muted" id="locText"></p>
          <label class="form-label">Members can check in within</label>
          <select id="radius" class="form-select mb-3">${[100, 200, 500, 1000].map((r) => `<option value="${r}" ${d.club_radius_m === r ? 'selected' : ''}>${r} m</option>`).join('')}</select>
          <div class="row g-2 mb-2"><div class="col"><input id="lat" class="form-control" placeholder="Latitude"></div><div class="col"><input id="lng" class="form-control" placeholder="Longitude"></div></div>
          <div class="small muted mb-2">Easiest: save the location from the mobile app while standing at your club. Or paste it from Google Maps (right-click the club → copy the numbers).</div>
          <div class="d-flex gap-2"><button class="btn btn-ghost btn-sm" id="here">Use this computer's location</button><button class="btn btn-ghost btn-sm text-danger" id="clr">Remove location</button></div>
        </div>
      </div></div>
      <button class="btn btn-fm px-4" id="save">Save</button>`;
    const showLoc = () => {
      document.getElementById('lat').value = clear || lat == null ? '' : lat;
      document.getElementById('lng').value = clear || lng == null ? '' : lng;
      document.getElementById('locText').textContent = !clear && lat != null ? 'Saved. Members can check in only near this place.' : 'Not saved. Members can check in from anywhere.';
    };
    showLoc();
    document.getElementById('here').onclick = () => {
      if (!navigator.geolocation) return toast('This browser cannot find the location.', true);
      navigator.geolocation.getCurrentPosition((pos) => { lat = +pos.coords.latitude.toFixed(7); lng = +pos.coords.longitude.toFixed(7); clear = false; showLoc(); toast('Location found (about ' + Math.round(pos.coords.accuracy) + ' m). Click Save.'); },
        () => toast('Could not get the location. Allow location for this site, or paste it from Google Maps.', true), { enableHighAccuracy: true, timeout: 20000 });
    };
    document.getElementById('clr').onclick = () => { clear = true; showLoc(); };
    document.getElementById('save').onclick = async (e) => {
      e.target.disabled = true;
      try {
        const items = [...view.querySelectorAll('[data-p]')].filter((c) => c.checked).map((c) => ({ product_id: Number(c.dataset.p), qty: Number(view.querySelector(`[data-q="${c.dataset.p}"]`).value) || 1 }));
        const la = document.getElementById('lat').value.trim(), lo = document.getElementById('lng').value.trim();
        const body = { price: Number(document.getElementById('price').value), items, club_radius_m: Number(document.getElementById('radius').value) };
        if (clear || (la === '' && lo === '' && lat != null)) body.clear_location = true;
        else if (la !== '' && lo !== '') { body.club_lat = Number(la); body.club_lng = Number(lo); }
        await put('/trainer/session-setup', body);
        toast('Saved.');
        route();
      } catch (er) { fail(er); e.target.disabled = false; }
    };
  };

  // ------------------------------------------------------------------ Stock
  routes.stock = async () => {
    title.textContent = 'Stock';
    const items = await get('/trainer/products');
    view.innerHTML = `
      <div class="d-flex mb-3"><p class="small muted m-0">Products used in sessions go down by themselves at every check-in.</p><button class="btn btn-fm ms-auto" id="padd"><i class="bi bi-plus-lg"></i> Add product</button></div>
      <div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Product</th><th class="num">In stock</th><th>Alert at</th><th class="num">Selling price</th><th></th></tr>
      ${items.map((p) => `<tr><td class="fw-semibold">${esc(p.name)} ${p.in_session ? pill('In sessions', 'active') : ''}</td>
        <td class="num ${p.is_low ? 'text-danger fw-bold' : 'fw-semibold'}">${esc(p.stock)} ${esc(p.unit)}${p.is_low ? ' · Low' : ''}</td>
        <td class="small">${esc(p.low_stock)} ${esc(p.unit)}</td><td class="num">${p.price != null ? inr(p.price) : '-'}</td>
        <td class="text-nowrap text-end"><button class="btn btn-fm btn-sm" data-a="add" data-id="${p.id}">Add stock</button>
          <button class="btn btn-ghost btn-sm" data-a="more" data-id="${p.id}" aria-label="More actions"><i class="bi bi-three-dots"></i></button></td></tr>`).join('') || '<tr><td colspan="5" class="text-center muted py-5">No products yet. Add Shake, Fresh tea or anything you give or sell.</td></tr>'}
      </table></div>`;
    const byId = Object.fromEntries(items.map((p) => [p.id, p]));
    document.getElementById('padd').onclick = () => productForm();
    async function handler(ev) {
      const b = ev.currentTarget;
      const p = byId[b.dataset.id];
      if (b.dataset.a === 'more') {
        const m = modal(p.name, `<div class="d-grid gap-2">
          <button type="button" class="btn btn-ghost text-start" data-m="set"><i class="bi bi-clipboard-check me-2"></i>Count stock</button>
          <button type="button" class="btn btn-ghost text-start" data-m="hist"><i class="bi bi-clock-history me-2"></i>History</button>
          <button type="button" class="btn btn-ghost text-start" data-m="edit"><i class="bi bi-pencil me-2"></i>Edit</button>
          <button type="button" class="btn btn-ghost text-start text-danger" data-m="del"><i class="bi bi-trash me-2"></i>Remove</button></div>`, null);
        m.wrap.querySelectorAll('[data-m]').forEach((x) => x.addEventListener('click', () => {
          m.close();
          const fake = document.createElement('button');
          fake.dataset.a = x.dataset.m; fake.dataset.id = p.id;
          view.appendChild(fake); fake.style.display = 'none';
          fake.addEventListener('click', handler); fake.click(); fake.remove();
        }));
        return;
      }
      if (b.dataset.a === 'edit') return productForm(p);
      if (b.dataset.a === 'hist') return history(p);
      if (b.dataset.a === 'del') {
        if (!(await confirmBox(`Remove ${p.name}? It will also be taken out of your sessions. History is kept.`, 'Remove'))) return;
        try { await del('/trainer/products/' + p.id); toast('Product removed.'); route(); } catch (e) { fail(e); }
        return;
      }
      const add = b.dataset.a === 'add';
      modal((add ? 'Add stock: ' : 'Count stock: ') + p.name, `<p class="small muted">Now: ${esc(p.stock)} ${esc(p.unit)}</p>
        <label class="form-label">${add ? 'How much came in?' : 'How much do you have now?'} (${esc(p.unit)})</label><input name="qty" type="number" step="0.5" min="0" class="form-control mb-2" required>
        <label class="form-label">Note (optional)</label><input name="note" class="form-control mb-3" maxlength="150" placeholder="${add ? 'New box' : 'Monthly count'}">`, async (f) => {
        await post('/trainer/products/' + p.id + '/stock', { mode: add ? 'add' : 'set', qty: num(f, 'qty'), note: val(f, 'note') || undefined });
        toast('Stock updated.');
        route();
      });
    }
    view.querySelectorAll('[data-a]').forEach((b) => b.addEventListener('click', handler));
  };
  function productForm(p) {
    const units = ['serving', 'cup', 'scoop', 'pack', 'bottle', 'piece'];
    if (p && !units.includes(p.unit)) units.push(p.unit);
    modal(p ? 'Edit product' : 'Add product', `
      <label class="form-label">Name</label><input name="name" class="form-control mb-2" value="${esc(p?.name || '')}" placeholder="Shake, Fresh tea" required>
      <label class="form-label">Counted in</label><select name="unit" class="form-select mb-2">${units.map((u) => `<option ${p?.unit === u ? 'selected' : ''}>${u}</option>`).join('')}</select>
      ${p ? '' : '<label class="form-label">Stock you have now</label><input name="stock" type="number" step="0.5" min="0" class="form-control mb-2" placeholder="0">'}
      <label class="form-label">Alert me at or below</label><input name="low" type="number" step="0.5" min="0" class="form-control mb-2" value="${esc(p?.low_stock ?? 5)}">
      <label class="form-label">Selling price (optional, ₹)</label><input name="price" type="number" min="0" class="form-control mb-3" value="${p?.price != null ? esc(p.price) : ''}">`, async (f) => {
      const body = { name: val(f, 'name'), unit: val(f, 'unit'), low_stock: num(f, 'low') ?? 0, price: num(f, 'price') };
      if (p) await put('/trainer/products/' + p.id, body);
      else await post('/trainer/products', { ...body, stock: num(f, 'stock') });
      toast(p ? 'Saved.' : 'Product added.');
      route();
    }, p ? 'Save' : 'Add product');
  }
  async function history(p) {
    const m = modal('History: ' + p.name, '<div class="tw-loading">Loading…</div>', null);
    try {
      const d = await get('/trainer/products/' + p.id + '/moves');
      const lab = { add: 'Stock added', session: 'Session', undo: 'Session undone', adjust: 'Stock count', sale: 'Sold' };
      m.form.querySelector('.tw-loading').outerHTML = `<div style="max-height:60vh;overflow:auto"><table class="fm-table"><tr><th>When</th><th>What</th><th class="num">Change</th><th class="num">Left</th></tr>
        ${d.moves.map((x) => `<tr><td class="small">${esc(x.at)}</td><td>${esc(x.note || lab[x.reason] || x.reason)}</td><td class="num ${x.qty > 0 ? 'text-success' : 'text-danger'}">${x.qty > 0 ? '+' : ''}${esc(x.qty)}</td><td class="num">${esc(x.stock_after)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted text-center py-4">No changes yet.</td></tr>'}</table></div>`;
    } catch (e) { m.form.querySelector('.tw-loading').textContent = e.message; }
  }

  // ------------------------------------------------------------------ Reports
  let rep = { from: ymd(new Date(Date.now() - 29 * 864e5)), to: today(), group: 'day' };
  routes.reports = async () => {
    title.textContent = 'Reports';
    const d = await get('/trainer/reports/income', rep);
    const max = Math.max(1, ...d.series.map((s) => s.income));
    view.innerHTML = `
      <form class="fm-filters" id="rf">
        <div><label class="form-label">From</label><input type="date" name="from" class="form-control" value="${esc(rep.from)}"></div>
        <div><label class="form-label">To</label><input type="date" name="to" class="form-control" value="${esc(rep.to)}"></div>
        <div><label class="form-label">Group by</label><select name="group" class="form-select">${['day', 'week', 'month'].map((g) => `<option ${rep.group === g ? 'selected' : ''}>${g}</option>`).join('')}</select></div>
        <button class="btn btn-fm">Show</button></form>
      <div class="row g-3 mb-3">${kpi('Income', inr(d.totals.income), '')}${kpi('Expenses', inr(d.totals.expense), '')}${kpi('Net', inr(d.totals.net), '')}</div>
      <div class="fm-card mb-3"><h5>Income by ${esc(d.group)}</h5>
        ${d.series.length ? `<div class="tw-chart">${d.series.map((s) => `<div title="${esc(s.key)}: ${inr(s.income)}" style="height:${Math.round((s.income / max) * 100)}%"></div>`).join('')}</div>
        <div class="d-flex justify-content-between small muted mt-1"><span>${esc(d.series[0].key)}</span><span>${esc(d.series[d.series.length - 1].key)}</span></div>` : '<div class="muted">No income in these dates.</div>'}</div>
      <div class="row g-3">
        <div class="col-md-6"><div class="fm-card"><h5>By type</h5>${d.by_category.map((c) => `<div class="d-flex justify-content-between py-1"><span>${esc(String(c.category).replace('_', ' '))}</span><b>${inr(c.total)}</b></div>`).join('') || '<div class="muted small">-</div>'}</div></div>
        <div class="col-md-6"><div class="fm-card"><h5>By payment mode</h5>${d.by_mode.map((c) => `<div class="d-flex justify-content-between py-1"><span>${esc(String(c.mode).toUpperCase())}</span><b>${inr(c.total)}</b></div>`).join('') || '<div class="muted small">-</div>'}</div></div>
      </div>`;
    document.getElementById('rf').onsubmit = (e) => { e.preventDefault(); rep = { from: val(e.target, 'from'), to: val(e.target, 'to'), group: val(e.target, 'group') }; route(); };
  };

  // ------------------------------------------------------------------ Videos
  let vPoll = null;
  routes.videos = async () => {
    title.textContent = 'Videos';
    clearTimeout(vPoll);
    const items = await get('/trainer/videos');
    const status = (v) => {
      if (v.removal_requested) return pill('Removed', 'failed');
      if (['receiving', 'queued', 'uploading'].includes(v.upload_status)) return pill('Going to YouTube…', 'pending');
      if (v.upload_status === 'failed') return pill('Upload failed', 'failed');
      if (v.admin_hidden) return pill('Hidden by FitSmart', 'grace');
      if (v.published) return pill('In Tutorials', 'active');
      return pill(v.status, v.status === 'live' ? 'live' : 'grace');
    };
    view.innerHTML = `
      <div class="d-flex mb-3 align-items-center"><p class="small muted m-0">Short videos (up to 2 minutes) for your trainees. They go to FitSmart's YouTube channel as unlisted.</p>
        <label class="btn btn-fm ms-auto mb-0"><i class="bi bi-upload"></i> Upload video<input type="file" id="vf" accept="video/*" hidden></label></div>
      <div id="vprog"></div>
      <div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Video</th><th>Category</th><th class="num">Views</th><th>Status</th><th></th></tr>
      ${items.map((v) => `<tr><td><div class="d-flex gap-2 align-items-center">${v.thumbnail ? `<img src="${esc(v.thumbnail)}" width="72" style="border-radius:8px" alt="">` : '<div class="tw-thumb"></div>'}
          <div><div class="fw-semibold">${esc(v.title)}</div><div class="small muted">${v.source === 'upload' ? 'Recorded' + (v.duration_sec ? ' · ' + Math.floor(v.duration_sec / 60) + ':' + String(v.duration_sec % 60).padStart(2, '0') : '') : 'YouTube link'}</div></div></div></td>
        <td>${esc(v.category)}</td><td class="num">${esc(v.views)}</td><td>${status(v)}</td>
        <td class="text-nowrap">${v.youtube_id ? `<a class="btn btn-ghost btn-sm" href="https://www.youtube.com/watch?v=${esc(v.youtube_id)}" target="_blank" rel="noopener">Play</a>` : ''}
          ${v.upload_status === 'failed' ? `<button class="btn btn-ghost btn-sm" data-v="retry" data-id="${v.id}">Retry</button>` : ''}
          ${v.status === 'live' ? `<button class="btn btn-ghost btn-sm" data-v="hide" data-id="${v.id}">Hide</button>` : (!v.removal_requested && !v.admin_hidden && (!v.upload_status || v.upload_status === 'ready') ? `<button class="btn btn-ghost btn-sm" data-v="show" data-id="${v.id}">Show</button>` : '')}
          ${!v.removal_requested ? `<button class="btn btn-ghost btn-sm text-danger" data-v="del" data-id="${v.id}" data-rec="${v.source === 'upload' && v.youtube_id ? 1 : 0}">Remove</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="5" class="text-center muted py-5">No videos yet.</td></tr>'}
      </table></div>`;
    if (items.some((v) => ['receiving', 'queued', 'uploading'].includes(v.upload_status))) vPoll = setTimeout(() => { if (location.hash.startsWith('#/videos')) route(); }, 15000);
    view.querySelectorAll('[data-v]').forEach((b) => b.addEventListener('click', async () => {
      const id = b.dataset.id;
      try {
        if (b.dataset.v === 'retry') await post('/trainer/videos/' + id + '/retry');
        else if (b.dataset.v === 'hide' || b.dataset.v === 'show') await put('/trainer/videos/' + id, { status: b.dataset.v === 'hide' ? 'hidden' : 'live' });
        else {
          const msg = b.dataset.rec === '1' ? 'It will be hidden from your trainees right away. FitSmart will remove it from YouTube.' : 'Remove this video?';
          if (!(await confirmBox(msg, 'Remove'))) return;
          await del('/trainer/videos/' + id);
        }
        route();
      } catch (e) { fail(e); }
    }));
    document.getElementById('vf').onchange = (e) => { const f = e.target.files[0]; e.target.value = ''; if (f) uploadVideo(f); };
  };

  async function uploadVideo(file) {
    let ag;
    try { ag = await get('/trainer/videos/agreement'); } catch (e) { return fail(e); }
    if (!ag.ready) return toast('Video upload is not switched on yet. Please try again later.', true);
    if (!ag.accepted) {
      const ok = await new Promise((resolve) => {
        const m = modal(ag.title, `<p class="small">${esc(ag.intro)}</p><ol class="small">${ag.points.map((p) => `<li class="mb-1">${esc(p)}</li>`).join('')}</ol>
          <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="agree" id="agr" required><label class="form-check-label" for="agr">I agree</label></div>`, async (f) => {
          if (!f.elements.agree.checked) throw new Error('Please tick "I agree".');
          await post('/trainer/videos/agreement', { agree: true });
          resolve(true);
        }, 'Continue');
        m.wrap.querySelectorAll('[data-x]').forEach((b) => b.addEventListener('click', () => resolve(false)));
      });
      if (!ok) return;
    }
    const secs = await new Promise((resolve) => {
      const v = document.createElement('video');
      v.preload = 'metadata';
      v.onloadedmetadata = () => { URL.revokeObjectURL(v.src); resolve(Math.ceil(v.duration || 0)); };
      v.onerror = () => resolve(0);
      v.src = URL.createObjectURL(file);
    });
    if (!secs) return toast('Could not read this video. Use an MP4 video.', true);
    if (secs > ag.max_seconds + 2) return toast(`This video is ${Math.floor(secs / 60)}:${String(secs % 60).padStart(2, '0')}. Videos can be up to ${Math.floor(ag.max_seconds / 60)}:${String(ag.max_seconds % 60).padStart(2, '0')}.`, true);
    modal('New video', `
      <label class="form-label">Title</label><input name="title" class="form-control mb-2" maxlength="100" required placeholder="How to do a squat">
      <label class="form-label">Category</label><select name="cat" class="form-select mb-2">${['exercise', 'diet', 'shake', 'lifestyle', 'other'].map((c) => `<option>${c}</option>`).join('')}</select>
      <label class="form-label">Description (optional)</label><textarea name="desc" class="form-control mb-3" rows="3" maxlength="1000"></textarea>`, async (f) => {
      if (val(f, 'title').length < 3) throw new Error('Give the video a title.');
      const meta = { title: val(f, 'title'), category: val(f, 'cat'), description: val(f, 'desc') || undefined, assign_all: true, size: file.size, duration_sec: secs };
      runUpload(file, meta);
    }, 'Upload');
  }

  async function runUpload(file, meta) {
    const box = document.getElementById('vprog');
    const show = (pct, text) => { if (box) box.innerHTML = `<div class="fm-card mb-3"><div class="small mb-2">${esc(text)}</div><div class="tw-bar"><div style="width:${pct}%"></div></div></div>`; };
    window.onbeforeunload = () => 'Upload in progress';
    try {
      show(0, 'Starting upload…');
      const s = await post('/trainer/videos/upload', meta);
      const chunk = s.chunk_size || 2 * 1024 * 1024;
      let off = 0, fails = 0;
      while (off < file.size) {
        const fd = new FormData();
        fd.append('offset', String(off));
        fd.append('chunk', file.slice(off, Math.min(off + chunk, file.size)), 'part.bin');
        try {
          const r = await api('POST', '/trainer/videos/' + s.id + '/chunk', fd);
          off = r.bytes_received; fails = 0;
        } catch (e) {
          if (e.code === 'OFFSET_MISMATCH' && e.extra.bytes_received != null) { off = e.extra.bytes_received; continue; }
          if (e.code === 'NETWORK' && fails < 4) { fails++; await new Promise((r) => setTimeout(r, 2000 * fails)); continue; }
          throw e;
        }
        show(Math.round((off / file.size) * 100), `Uploading ${Math.round((off / file.size) * 100)}%. Keep this page open.`);
      }
      await post('/trainer/videos/' + s.id + '/finish');
      toast('Uploaded. It shows to your trainees in a few minutes.');
    } catch (e) {
      fail(e);
    } finally {
      window.onbeforeunload = null;
      if (location.hash.startsWith('#/videos')) route();
    }
  }

  // ------------------------------------------------------------------ Diet plans
  routes.diet = async () => {
    title.textContent = 'Diet plans';
    const plans = await get('/trainer/meal-plans');
    const label = { breakfast: 'Breakfast', lunch: 'Lunch', tea: 'Evening tea', snacks: 'Snacks', dinner: 'Dinner' };
    view.innerHTML = `
      <div class="d-flex mb-3 align-items-center"><p class="small muted m-0">Make a plan once, then assign it from a trainee's page.</p><button class="btn btn-fm ms-auto" id="dadd"><i class="bi bi-plus-lg"></i> New plan</button></div>
      <div class="row g-3">${plans.map((p) => `<div class="col-md-6 col-xl-4"><div class="fm-card h-100"><div class="d-flex"><h5 class="mb-1">${esc(p.title)}</h5><span class="ms-auto">${p.is_global ? pill('FitSmart', 'pending') : ''}</span></div>
        <div class="small muted mb-2">${esc(p.diet_type)} · ${esc(p.kcal)} kcal</div>
        ${(p.plan || []).map((m) => `<div class="small mb-1"><b>${esc(label[m.meal_type] || m.meal_type)}:</b> ${esc((m.items || []).join(', '))}</div>`).join('')}</div></div>`).join('') || '<div class="col-12"><div class="fm-card text-center muted py-5">No plans yet.</div></div>'}</div>`;
    document.getElementById('dadd').onclick = () => modal('New diet plan', `
      <div class="row g-2 mb-2"><div class="col-12"><label class="form-label">Title</label><input name="title" class="form-control" required placeholder="1500 kcal veg plan"></div>
      <div class="col-6"><label class="form-label">Food type</label><select name="dt" class="form-select"><option value="veg">Veg</option><option value="egg">Egg</option><option value="nonveg">Non-veg</option></select></div>
      <div class="col-6"><label class="form-label">Calories per day</label><input name="kcal" type="number" min="800" max="5000" class="form-control" required></div></div>
      <div class="small muted mb-2">One item per line.</div>
      ${Object.entries(label).map(([k, l]) => `<label class="form-label">${l}</label><textarea name="m_${k}" class="form-control mb-2" rows="2"></textarea>`).join('')}`, async (f) => {
      const plan = Object.keys(label).map((k) => ({ meal_type: k, items: val(f, 'm_' + k).split('\n').map((x) => x.trim()).filter(Boolean) })).filter((m) => m.items.length);
      await post('/trainer/meal-plans', { title: val(f, 'title'), diet_type: val(f, 'dt'), kcal: num(f, 'kcal'), plan });
      toast('Diet plan saved.');
      route();
    }, 'Save plan');
  };

  route();
})();
