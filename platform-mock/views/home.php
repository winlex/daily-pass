<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Carrier Platform mock</title>
<style>
:root { color-scheme: light; --ink:#17212b; --muted:#5e6d7a; --line:#d9e2ea; --accent:#1d4ed8; --bg:#f5f8fa; --card:#fff; --danger:#b42318; }
* { box-sizing: border-box; }
body { margin:0; font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; color:var(--ink); background:var(--bg); }
main { max-width: 1060px; margin: 0 auto; padding: 28px 18px 60px; }
header { display:flex; align-items:end; justify-content:space-between; gap:16px; margin-bottom:22px; }
h1 { margin:0; font-size:26px; letter-spacing:-.03em; }
p.lead { margin:6px 0 0; color:var(--muted); }
a { color:var(--accent); }
.grid { display:grid; grid-template-columns: repeat(auto-fit,minmax(290px,1fr)); gap:16px; }
.card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:18px; box-shadow:0 8px 24px rgba(23,33,43,.04); }
.card h2 { margin:0 0 12px; font-size:16px; }
label { display:block; font-size:12px; font-weight:650; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; margin:12px 0 6px; }
input, select { width:100%; border:1px solid var(--line); border-radius:9px; padding:10px 11px; font:inherit; background:#fff; }
.row { display:flex; flex-wrap:wrap; gap:8px; margin-top:14px; }
button { border:0; border-radius:9px; padding:10px 14px; font:inherit; font-weight:600; cursor:pointer; color:#fff; background:var(--accent); }
button.secondary { background:#334155; }
button.danger { background:var(--danger); }
button.ghost { background:#e8eef3; color:var(--ink); }
pre { margin:14px 0 0; padding:14px; border-radius:10px; background:#0f172a; color:#bfdbfe; overflow:auto; max-height:460px; font:12px/1.55 ui-monospace,SFMono-Regular,Menlo,monospace; }
.hint { color:var(--muted); font-size:13px; }
.badge { display:inline-block; padding:2px 8px; border-radius:999px; background:#e8efff; color:#1d4ed8; font-size:12px; font-weight:700; }
.log { border-top:1px solid var(--line); margin-top:16px; padding-top:14px; }
.log h3 { font-size:13px; text-transform:uppercase; letter-spacing:.04em; color:var(--muted); margin:0 0 8px; }
.log ul { list-style:none; margin:0; padding:0; display:grid; gap:6px; }
.log li { padding:8px 10px; background:#f8fafc; border:1px solid var(--line); border-radius:8px; font-size:13px; }
code { font-family: ui-monospace,SFMono-Regular,Menlo,monospace; }
</style>
</head>
<body>
<main>
<header>
  <div>
    <h1>Carrier Platform <span class="badge">mock</span></h1>
    <p class="lead">Drives subscription notifications, SMS, MO STOP and configurable Direct Debit results. Service UI: <a href="http://localhost:8080" target="_blank" rel="noreferrer">localhost:8080</a></p>
  </div>
</header>

<div class="grid">
  <section class="card">
    <h2>Direct Debit config</h2>
    <label for="chargeStatus">Response status</label>
    <select id="chargeStatus">
      <option value="S1000">S1000 — success</option>
      <option value="E1326">E1326 — insufficient balance (retryable)</option>
      <option value="E1308">E1308 — permanent error</option>
      <option value="E1337">E1337 — duplicate request</option>
      <option value="E1318">E1318 — per-second limit (retryable)</option>
    </select>
    <label for="chargeDelayMs">Debit delay, ms (race demos)</label>
    <input id="chargeDelayMs" type="number" min="0" max="10000" value="0">
    <label><input type="checkbox" id="autoPush" style="width:auto;margin-right:8px"> Auto-push subscription notification</label>
    <div class="row">
      <button onclick="saveSettings()">Save config</button>
      <button class="ghost" onclick="loadState()">Refresh state</button>
    </div>
    <p class="hint">By default a duplicate successful <code>externalTrxId</code> returns E1337. Selecting E1337 here forces it for new keys too. Failed attempts may be retried with the same key.</p>
  </section>

  <section class="card">
    <h2>Drive scenarios</h2>
    <label for="subscriberId">Subscriber</label>
    <input id="subscriberId" value="tel:1000000001" autocomplete="off">
    <div class="row">
      <button onclick="pushDuplicate()">Push duplicate REGISTERED</button>
      <button class="danger" onclick="sendStop()">Send MO STOP</button>
    </div>
    <div class="row">
      <button class="secondary" onclick="pushEvent('UNREGISTERED')">Push UNREGISTERED</button>
      <button class="ghost" onclick="resetMock()">Reset mock data</button>
    </div>
    <p class="hint">The duplicate button sends two callbacks with the same timestamp. The service must accept both and never charge twice.</p>
  </section>

  <section class="card">
    <h2>Per-subscriber charge status</h2>
    <label for="overrideSubscriber">Subscriber</label>
    <input id="overrideSubscriber" value="tel:1000000001" autocomplete="off">
    <label for="overrideStatus">Response for this subscriber</label>
    <select id="overrideStatus">
      <option value="S1000">S1000 — success</option>
      <option value="E1326">E1326 — insufficient balance (retryable)</option>
      <option value="E1308">E1308 — permanent error</option>
      <option value="E1337">E1337 — duplicate request</option>
      <option value="E1318">E1318 — per-second limit (retryable)</option>
    </select>
    <div class="row">
      <button onclick="setSubscriberStatus()">Set override</button>
      <button class="ghost" onclick="clearSubscriberStatus()">Clear override</button>
    </div>
    <p class="hint">Overrides beat the global status. They are cleared by “Reset mock data”.</p>
    <div class="log">
      <h3>Active overrides</h3>
      <ul id="overrideList"></ul>
    </div>
  </section>
</div>

<section class="card" style="margin-top:16px">
  <h2>Mock state</h2>
  <pre id="out">Loading...</pre>
  <div class="log">
    <h3>SMS visible in the mock</h3>
    <ul id="smsList"></ul>
  </div>
  <div class="log">
    <h3>Direct Debit requests</h3>
    <ul id="debitList"></ul>
  </div>
</section>
</main>
<script>
const out = document.getElementById('out');

async function call(url, options = {}) {
  try {
    const response = await fetch(url, options);
    const text = await response.text();
    let body;
    try { body = JSON.parse(text); } catch { body = text; }
    out.textContent = JSON.stringify({ http_status: response.status, body }, null, 2);
    if (body && body.sms) renderLists(body);
    return body;
  } catch (error) {
    out.textContent = 'Network error: ' + error.message;
    throw error;
  }
}

function jsonOptions(body) {
  return {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body)
  };
}

async function loadState() {
  const state = await call('/mock/state', { method: 'GET' });
  if (state && state.settings) {
    document.getElementById('chargeStatus').value = state.settings.charge_status || 'S1000';
    document.getElementById('chargeDelayMs').value = state.settings.charge_delay_ms || '0';
    document.getElementById('autoPush').checked = state.settings.auto_push === '1';
    renderLists(state);
  }
}

function renderLists(state) {
  const smsList = document.getElementById('smsList');
  smsList.innerHTML = '';
  for (const sms of (state.sms || [])) {
    const li = document.createElement('li');
    li.textContent = sms.created_at + ' → ' + sms.destination + ': ' + sms.message;
    smsList.appendChild(li);
  }
  if (!smsList.children.length) smsList.innerHTML = '<li>No SMS yet.</li>';

  const debitList = document.getElementById('debitList');
  debitList.innerHTML = '';
  for (const debit of (state.debits || [])) {
    const li = document.createElement('li');
    li.textContent = debit.updated_at + ' · ' + debit.status_code + ' · ' + debit.external_trx_id + (debit.reference_id ? ' · ref ' + debit.reference_id : '');
    debitList.appendChild(li);
  }
  if (!debitList.children.length) debitList.innerHTML = '<li>No debit requests yet.</li>';

  const overrideList = document.getElementById('overrideList');
  overrideList.innerHTML = '';
  for (const override of (state.charge_status_overrides || [])) {
    const li = document.createElement('li');
    li.textContent = override.subscriber_id + ' → ' + override.status_code;
    overrideList.appendChild(li);
  }
  if (!overrideList.children.length) overrideList.innerHTML = '<li>No per-subscriber overrides.</li>';
}

async function saveSettings() {
  const body = {
    chargeStatus: document.getElementById('chargeStatus').value,
    autoPush: document.getElementById('autoPush').checked,
    chargeDelayMs: parseInt(document.getElementById('chargeDelayMs').value || '0', 10)
  };
  const state = await call('/mock/settings', jsonOptions(body));
  if (state && state.sms) renderLists(state);
}

async function setSubscriberStatus() {
  await call('/mock/subscriber-status', jsonOptions({
    subscriberId: document.getElementById('overrideSubscriber').value.trim(),
    chargeStatus: document.getElementById('overrideStatus').value
  }));
}

async function clearSubscriberStatus() {
  await call('/mock/subscriber-status', jsonOptions({
    subscriberId: document.getElementById('overrideSubscriber').value.trim(),
    chargeStatus: null
  }));
}

function subscriberId() {
  return document.getElementById('subscriberId').value.trim();
}

async function pushEvent(status, timestamp = String(Date.now())) {
  const body = { subscriberId: subscriberId(), status, timeStamp: timestamp };
  return call('/mock/notifications/push', jsonOptions(body));
}

async function pushDuplicate() {
  const timestamp = String(Date.now());
  await pushEvent('REGISTERED', timestamp);
  await pushEvent('REGISTERED', timestamp);
}

async function sendStop() {
  await call('/mock/mo', jsonOptions({ subscriberId: subscriberId(), message: 'STOP' }));
  await loadState();
}

async function resetMock() {
  await call('/mock/reset', { method: 'POST' });
  await loadState();
}

loadState();
</script>
</body>
</html>
