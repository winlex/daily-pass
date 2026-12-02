<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Daily Pass — service demo</title>
<style>
:root { color-scheme: light; --ink:#17212b; --muted:#5e6d7a; --line:#d9e2ea; --accent:#0f766e; --bg:#f5f8fa; --card:#fff; --danger:#b42318; }
* { box-sizing: border-box; }
body { margin:0; font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; color:var(--ink); background:var(--bg); }
main { max-width: 980px; margin: 0 auto; padding: 28px 18px 60px; }
header { display:flex; align-items:end; justify-content:space-between; gap:16px; margin-bottom:22px; }
h1 { margin:0; font-size:26px; letter-spacing:-.03em; }
p.lead { margin:6px 0 0; color:var(--muted); }
a { color:var(--accent); }
.grid { display:grid; grid-template-columns: repeat(auto-fit,minmax(280px,1fr)); gap:16px; }
.card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:18px; box-shadow:0 8px 24px rgba(23,33,43,.04); }
.card h2 { margin:0 0 12px; font-size:16px; }
label { display:block; font-size:12px; font-weight:650; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; margin:12px 0 6px; }
input, select { width:100%; border:1px solid var(--line); border-radius:9px; padding:10px 11px; font:inherit; background:#fff; }
.row { display:flex; flex-wrap:wrap; gap:8px; margin-top:14px; }
button { border:0; border-radius:9px; padding:10px 14px; font:inherit; font-weight:600; cursor:pointer; color:#fff; background:var(--accent); }
button.secondary { background:#334155; }
button.danger { background:var(--danger); }
button.ghost { background:#e8eef3; color:var(--ink); }
button:hover { filter:brightness(.96); }
pre { margin:14px 0 0; padding:14px; border-radius:10px; background:#0f172a; color:#d9f99d; overflow:auto; max-height:420px; font:12px/1.55 ui-monospace,SFMono-Regular,Menlo,monospace; }
.hint { color:var(--muted); font-size:13px; }
.badge { display:inline-block; padding:2px 8px; border-radius:999px; background:#e6f4f1; color:#0f766e; font-size:12px; font-weight:700; }
footer { margin-top:22px; color:var(--muted); font-size:13px; }
</style>
</head>
<body>
<main>
<header>
  <div>
    <h1>Daily Pass <span class="badge">service</span></h1>
    <p class="lead">Daily subscription charging demo. Platform mock: <a href="http://localhost:8081" target="_blank" rel="noreferrer">localhost:8081</a></p>
  </div>
</header>

<div class="grid">
  <section class="card">
    <h2>Subscriber</h2>
    <label for="msisdn">MSISDN (tel: + digits)</label>
    <input id="msisdn" value="tel:1000000001" autocomplete="off">
    <div class="row">
      <button onclick="optIn()">Opt in</button>
      <button class="danger" onclick="stop()">Send STOP</button>
      <button class="secondary" onclick="status()">Status</button>
    </div>
    <p class="hint">STOP is delivered to the service MO webhook, the same path a real SMS uses. The mock UI can drive the Platform-side MO STOP.</p>
  </section>

  <section class="card">
    <h2>Billing job</h2>
    <label for="token">Admin token</label>
    <input id="token" type="password" placeholder="value of ADMIN_TOKEN" autocomplete="off">
    <label><input type="checkbox" id="forceRetry" style="width:auto;margin-right:8px"> Bypass retry backoff (demo only)</label>
    <div class="row">
      <button onclick="runDaily()">Run daily charge</button>
      <button class="secondary" onclick="finance()">Finance view</button>
      <button class="ghost" onclick="loadSubscribers()">All subscribers</button>
    </div>
    <p class="hint">Re-running the same day is safe: one logical charge per subscriber/day.</p>
  </section>
</div>

<section class="card" style="margin-top:16px">
  <h2>Result</h2>
  <pre id="out">Ready.</pre>
</section>

<footer>F1 opt-in · F2 webhook · F3 daily charging · F4 STOP · F5 status. Money-critical paths are covered by <code>tests/run.php</code> and <code>tests/integration.php</code>.</footer>
</main>
<script>
const APP_ID = <?= json_encode($applicationId, JSON_UNESCAPED_SLASHES) ?>;
const out = document.getElementById('out');

async function call(url, options = {}) {
  out.textContent = 'Working...';
  try {
    const response = await fetch(url, options);
    const text = await response.text();
    let body;
    try { body = JSON.parse(text); } catch { body = text; }
    out.textContent = JSON.stringify({ http_status: response.status, body }, null, 2);
    return { response, body };
  } catch (error) {
    out.textContent = 'Network error: ' + error.message;
    throw error;
  }
}

function jsonOptions(body, token = null) {
  const headers = { 'Content-Type': 'application/json' };
  if (token) headers['X-Admin-Token'] = token;
  return { method: 'POST', headers, body: JSON.stringify(body) };
}

function msisdn() { return document.getElementById('msisdn').value.trim(); }

async function optIn() {
  await call('/api/opt-in', jsonOptions({ msisdn: msisdn() }));
}

async function stop() {
  await call('/webhooks/mo', jsonOptions({
    applicationId: APP_ID,
    sourceAddress: msisdn(),
    message: 'STOP',
    encoding: '0',
    version: '1.0'
  }));
}

async function status() {
  await call('/api/subscribers/' + encodeURIComponent(msisdn()), { method: 'GET' });
}

async function runDaily() {
  const token = document.getElementById('token').value;
  const forceRetry = document.getElementById('forceRetry').checked;
  await call('/admin/run-daily', jsonOptions({ force_retry: forceRetry }, token));
}

async function finance() {
  await call('/api/finance/charges?msisdn=' + encodeURIComponent(msisdn()), { method: 'GET' });
}

async function loadSubscribers() {
  await call('/api/subscribers', { method: 'GET' });
}
</script>
</body>
</html>
