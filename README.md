# Daily Pass — carrier-billing daily subscription

A narrow but complete implementation of the assignment: opt-in, Platform webhooks, once-per-billing-day Direct Debit, retry/grace, `STOP`, status/audit, and a configurable Platform mock.

Everything runs with one command:

```bash
docker compose up
```

Compose builds the images on first run; rebuild with `--build` after any change to `service/` or `platform-mock/` source — the code is baked into the images (nothing is bind-mounted). No PHP, Composer or database is required on the host.

| Piece | URL |
|---|---|
| Subscription service + demo UI | <http://localhost:8080> |
| Carrier Platform mock + demo UI | <http://localhost:8081> |
| Service health | <http://localhost:8080/healthz> |
| Mock health | <http://localhost:8081/healthz> |

The local demo credentials are supplied through Compose environment variables and are local-only: `APP_000123` / `daily-pass-local-demo-password` (override them with the values in `.env.example` in a local `.env`). The service refuses to start if `CARRIER_PASSWORD` or `ADMIN_TOKEN` is missing; there are no credential defaults in PHP code.

---

## What is implemented

- **F1 Opt-in** — `POST /api/opt-in` validates `tel:` + digits, calls `POST /subscription/send` with `action:"1"`, persists **ACTIVE**, and sends one welcome SMS. An already-active subscriber is not subscribed twice.
- **F2 Subscription webhook** — `POST /webhooks/subscription` handles `REGISTERED`, `UNREGISTERED`, `PENDING`, `CHARGE`, replies `S1000`, and is idempotent by event key. It never calls Direct Debit.
- **F3 Daily charging** — `POST /admin/run-daily` or `php bin/charge.php` charges every ACTIVE subscriber at most once per billing day. Success stores the transaction and sends a receipt with `referenceId`. `E1326`/`E1318` retry with backoff; `E1308` suspends; `E1337` is terminal duplicate.
- **F4 Opt-out** — `POST /webhooks/mo` handles `STOP`, marks **INACTIVE before replying/calling the Platform**, sends a goodbye SMS, and ensures later charge runs skip the subscriber.
- **F5 Status / audit** — `GET /api/subscribers/{subscriberId}` and `GET /api/finance/charges?msisdn=...&day=YYYY-MM-DD` expose state, charges and every attempt.
- **Platform mock** — configurable debit status (`S1000`, `E1326`, `E1308`, `E1337`, `E1318`), a per-subscriber status override, debit idempotency, SMS inbox, subscription callbacks, and MO STOP injection.
- **Tests** — 20 fast unit tests plus 9 integration tests against the real `platform-mock` over HTTP, including restart idempotency and a real two-process opt-out/charge race test.

---

## Code map

| Path | Responsibility |
|---|---|
| `service/src/Billing/ChargeService.php` | The money path: deterministic key, daily uniqueness, Direct Debit, status classification, retries/grace |
| `service/src/Billing/DailyChargeJob.php` | ACTIVE-subscriber snapshot and per-subscriber result summary |
| `service/src/Subscription/SubscriptionService.php` | F1 opt-in and F4 STOP, including the opt-out/charge lock ordering |
| `service/src/Subscription/WebhookService.php` | F2 callback idempotency, stale-event guard, REGISTERED/UNREGISTERED handling |
| `service/src/Sms/SmsService.php` | At-most-once welcome/receipt/goodbye SMS with dedupe keys |
| `service/src/Support/IdempotencyKey.php` | The `externalTrxId` formula |
| `service/src/Database.php` | SQLite schema and `BEGIN IMMEDIATE` transaction helper |
| `service/src/App.php` | HTTP routes, validation/error mapping, status and finance APIs |
| `platform-mock/src/MockApp.php` | Configurable Platform endpoints, callbacks, MO STOP, mock state |
| `service/tests/run.php` | 20 fast money-path tests, including the two-process race test |
| `service/tests/integration.php` | 9 integration tests that drive the real `platform-mock` over HTTP |

---

## Drive the scenarios

All examples assume the default local credentials and admin token. Use another subscriber ID per scenario when you do not reset the database.

### 0. Clean state

```bash
docker compose down -v
docker compose up --build
```

`down -v` removes both SQLite volumes, which is the simplest way to reset the demo. The service UI at <http://localhost:8080> and the mock UI at <http://localhost:8081> are also usable for most steps.

### 1. Opt-in + welcome SMS

```bash
curl -sS -X POST http://localhost:8080/api/opt-in \
  -H 'Content-Type: application/json' \
  -d '{"msisdn":"tel:1000000001"}'
```

Expected: `ACTIVE`, `already_active:false`, one welcome SMS. The mock was called with `action:"1"` and auto-pushed a `REGISTERED` notification (`MOCK_AUTO_PUSH=true` by default). See it at <http://localhost:8081> or:

```bash
curl -sS http://localhost:8081/mock/state
```

### 2. Daily charge success, then a safe re-run

```bash
curl -sS -X POST http://localhost:8080/admin/run-daily \
  -H 'X-Admin-Token: local-admin-token' \
  -H 'Content-Type: application/json' \
  -d '{}'

# Same day, same job again: must be a no-op
curl -sS -X POST http://localhost:8080/admin/run-daily \
  -H 'X-Admin-Token: local-admin-token' \
  -H 'Content-Type: application/json' \
  -d '{}'
```

Expected: first run `"charged": 1`; second run `"charged": 0`, `"skipped": 1`. The mock shows exactly one debit and one receipt SMS with a `referenceId`.

Finance answer for “was this MSISDN charged today and what is the reference?”:

```bash
curl -sS 'http://localhost:8080/api/finance/charges?msisdn=tel%3A1000000001'
```

`charged` is true for `SUCCESS`, and also for a `DUPLICATE` that carries the original `referenceId` (the Platform says that key already settled). A duplicate never triggers a second receipt.

### 3. Duplicate subscription notification

```bash
TS="$(date +%s)000"
for i in 1 2; do
  curl -sS -X POST http://localhost:8081/mock/notifications/push \
    -H 'Content-Type: application/json' \
    -d "{\"subscriberId\":\"tel:1000000001\",\"status\":\"REGISTERED\",\"timeStamp\":\"$TS\"}"
  echo
done
```

Both calls reply `S1000`. Re-run the daily job if you want; it still sees `SUCCESS` and does not debit again. You can also post directly to the service webhook with the same timestamp:

```bash
TS="$(date +%s)000"
curl -sS -X POST http://localhost:8080/webhooks/subscription \
  -H 'Content-Type: application/json' \
  -d "{\"applicationId\":\"APP_000123\",\"subscriberId\":\"tel:1000000001\",\"frequency\":\"DAILY\",\"status\":\"REGISTERED\",\"version\":\"1.0\",\"timeStamp\":\"$TS\"}"
```

### Per-subscriber mock status (recommended for scenarios)

`POST /mock/settings` changes the debit status for **every** subscriber. To exercise one subscriber without contaminating other `ACTIVE` subscribers, set a per-subscriber override instead:

```bash
curl -sS -X POST http://localhost:8081/mock/subscriber-status \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000002","chargeStatus":"E1326"}'
```

The override wins over the global setting. Clear it with `"chargeStatus":null`; `POST /mock/reset` also clears every override. The mock UI exposes the same controls. The global setting remains available when you deliberately want to affect all subscribers at once.

### 4. Insufficient balance (`E1326`) → retry/grace

Use a fresh subscriber and give that subscriber an `E1326` override:

```bash
curl -sS -X POST http://localhost:8081/mock/subscriber-status \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000002","chargeStatus":"E1326"}'

curl -sS -X POST http://localhost:8080/api/opt-in \
  -H 'Content-Type: application/json' \
  -d '{"msisdn":"tel:1000000002"}'

curl -sS -X POST http://localhost:8080/admin/run-daily \
  -H 'X-Admin-Token: local-admin-token' \
  -H 'Content-Type: application/json' \
  -d '{}'
```

Expected: charge status `RETRY_SCHEDULED`, subscriber remains `ACTIVE` (grace), no receipt. The next retry is at least `RETRY_BACKOFF_SECONDS` (default `5,15,45`) away; a re-run before then is skipped. After top-up, clear that subscriber's override and force the demo retry with the **same** `externalTrxId`:

```bash
curl -sS -X POST http://localhost:8081/mock/subscriber-status \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000002","chargeStatus":null}'

curl -sS -X POST 'http://localhost:8080/admin/run-daily?force_retry=1' \
  -H 'X-Admin-Token: local-admin-token' \
  -H 'Content-Type: application/json' \
  -d '{}'
```

Expected: one successful charge, one receipt, two audited attempts with the same external transaction ID.

### 5. Permanent error (`E1308`) → suspend

Use a fresh subscriber with an `E1308` override:

```bash
curl -sS -X POST http://localhost:8081/mock/subscriber-status \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000003","chargeStatus":"E1308"}'

curl -sS -X POST http://localhost:8080/api/opt-in \
  -H 'Content-Type: application/json' \
  -d '{"msisdn":"tel:1000000003"}'

curl -sS -X POST http://localhost:8080/admin/run-daily \
  -H 'X-Admin-Token: local-admin-token' \
  -H 'Content-Type: application/json' \
  -d '{}'

curl -sS 'http://localhost:8080/api/subscribers/tel%3A1000000003'
```

Expected: subscriber `SUSPENDED`, charge `PERMANENT_FAILED`, no retry and no receipt. A later job run skips the subscriber.

`SUSPENDED` is still a live Platform subscription. Sending `STOP` now marks the subscriber `INACTIVE`, calls the Platform opt-out (`action:"0"`), and sends one goodbye SMS:

```bash
curl -sS -X POST http://localhost:8081/mock/mo \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000003","message":"STOP"}'

curl -sS 'http://localhost:8080/api/subscribers/tel%3A1000000003'
```

Expected: `INACTIVE`, Platform subscription `UNREGISTERED`, one goodbye SMS, and no later charge.

### 6. STOP → never charged again

Use a fresh subscriber:

```bash
curl -sS -X POST http://localhost:8081/mock/settings \
  -H 'Content-Type: application/json' \
  -d '{"chargeStatus":"S1000"}'

curl -sS -X POST http://localhost:8080/api/opt-in \
  -H 'Content-Type: application/json' \
  -d '{"msisdn":"tel:1000000004"}'

# Drive an MO SMS through the mock
curl -sS -X POST http://localhost:8081/mock/mo \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000004","message":"STOP"}'

# Or call the service MO webhook directly
# curl -sS -X POST http://localhost:8080/webhooks/mo \
#   -H 'Content-Type: application/json' \
#   -d '{"applicationId":"APP_000123","sourceAddress":"tel:1000000004","message":"STOP","encoding":"0","version":"1.0"}'

curl -sS 'http://localhost:8080/api/subscribers/tel%3A1000000004'
curl -sS -X POST http://localhost:8080/admin/run-daily \
  -H 'X-Admin-Token: local-admin-token' \
  -H 'Content-Type: application/json' \
  -d '{}'
```

Expected: status `INACTIVE`, platform subscription `UNREGISTERED`, one goodbye SMS, and **zero** new debits for that subscriber.

### 7. `E1337` duplicate response (optional)

Give a fresh subscriber an `E1337` override, opt in, and run the job. The charge becomes `DUPLICATE`, is not retried, and produces no second receipt. This is the terminal safety net if a previous Platform success was lost before our DB commit.

```bash
curl -sS -X POST http://localhost:8081/mock/subscriber-status \
  -H 'Content-Type: application/json' \
  -d '{"subscriberId":"tel:1000000005","chargeStatus":"E1337"}'
```

By default the mock also returns `E1337` on its own when the same `externalTrxId` already succeeded. The override forces `E1337` even for a brand-new key, which makes this scenario easy to reproduce.

---

## Automated tests

There are two suites:

1. **Fast unit tests** (`tests/run.php`) use an in-memory fake carrier and temporary SQLite databases; they do not depend on the running mock.
2. **Integration tests** (`tests/integration.php`) use the real `platform-mock` over HTTP, including its debit idempotency, SMS inbox and subscription state.

Run the fast suite:

```bash
docker compose run --rm service php tests/run.php
```

or, while the stack is running:

```bash
docker compose exec service php tests/run.php
```

Run the integration suite while the stack is running (it needs `platform-mock` reachable from the service container):

```bash
docker compose exec service php tests/integration.php
```

The integration suite calls `POST /mock/reset` before and after the run, so it wipes mock demo data. During tests it also pins `autoPush:false` for determinism; the final reset restores the mock's configured defaults (`MOCK_AUTO_PUSH`, `MOCK_CHARGE_STATUS`), so scenario 1 below still auto-pushes `REGISTERED` after a test run. It does not touch the service's persistent database because it uses temporary SQLite files.

Run both suites in one command while the stack is up:

```bash
docker compose exec service sh -c 'php tests/run.php && php tests/integration.php'
```

Coverage of the fast suite:

1. daily job re-run charges once and sends one receipt;
2. a lost receipt is repaired on the next run without a second charge;
3. a second opt-in for an ACTIVE subscriber is a no-op;
4. duplicate/subsequent webhooks create no charge;
5. a restarted process reuses the persisted charge and never debits again;
6. `UNREGISTERED` webhook deactivates, sends one goodbye and stops charging;
7. `E1326` retries with the same `externalTrxId`, then succeeds;
8. `E1308` suspends and is never retried;
9. `E1337` is terminal and sends no receipt;
10. retry exhaustion enters grace and stops same-day attempts;
11. stale job snapshot after STOP charges nobody;
12. **real concurrent race** — a child PHP process holds an in-flight debit while another process commits STOP; the write lock linearizes them and no later charge is allowed;
13. masked `subscriberId` is treated as an opaque alias;
14. malformed MSISDN is rejected before the Platform call;
15. `E1318` is classified as retryable, not permanent;
16. amount validation accepts exactly 2 decimals and rejects junk;
17. idempotency key is deterministic per subscriber/day and not attempt-scoped;
18. `STOP` on a `SUSPENDED` subscriber still syncs the Platform opt-out and sends goodbye;
19. a delayed `REGISTERED` event older than `STOP` cannot revive the subscription (millisecond-precision watermark);
20. a delayed `UNREGISTERED` from the previous cycle cannot cancel a re-opt-in.

The concurrency test starts a second PHP process and uses the real SQLite file, not a mock of the lock.

The integration suite covers the same money path against the real mock: opt-in + welcome, one charge with `referenceId`, `E1326` retry with the same key, `E1308` suspension, terminal `E1337`, per-subscriber override isolation, duplicate webhook, `STOP`, and `STOP` from `SUSPENDED`.

The same job is also available from the CLI:

```bash
docker compose exec service php bin/charge.php
docker compose exec service php bin/charge.php --day=2026-12-01 --force-retry
```

---

## Money-safety design in one page

### Idempotency key

```text
externalTrxId = "DP1" + first 32 hex chars of
                SHA-256("daily-pass\0v1\0{applicationId}\0{subscriberId}\0{billingDay}")
```

It deliberately does **not** include attempt number, amount, currency, or “current time”. A retry, a job re-run, a restart, or a config change during the same billing day reuses the exact same logical key. Reusing a key for a retry is intentional; inventing a new key would create a second charge.

The service also has a local unique row per `(subscriber_id, billing_day)`; `SUCCESS`, `PERMANENT_FAILED`, `DUPLICATE`, `RETRY_EXHAUSTED`, `MANUAL_REVIEW` are terminal for that day.

### The charge transaction

The charge path runs inside `BEGIN IMMEDIATE` and holds the SQLite write reservation across the Direct Debit call:

1. re-read subscriber; must be `ACTIVE`;
2. check/create the unique daily charge row;
3. call Direct Debit with the deterministic key;
4. persist the attempt, result and reference;
5. commit.

The lock is what closes the opt-out race. A STOP either waits for the in-flight charge transaction (charge linearizes before STOP) or commits first, in which case the charge transaction sees `INACTIVE` and skips. After STOP commits, no new charge can begin.

### Status classification

| Code | Meaning | Action |
|---|---|---|
| `S1000` | charged | `SUCCESS`, store `referenceId`, send receipt |
| `E1326` | insufficient balance | retry with backoff, same key; grace, never immediate suspend |
| `E1318` | per-second limit | retry with backoff, same key |
| `E1308` | permanent | `PERMANENT_FAILED`, suspend subscriber, no retry |
| `E1337` | duplicate `externalTrxId` | `DUPLICATE`, terminal, no retry, no second receipt |
| transport/5xx | unknown outcome | retry same key; if attempts exhaust, `MANUAL_REVIEW` |
| any other code | unknown | `MANUAL_REVIEW`, never retry blindly |

`E1326` after the last attempt leaves the subscriber `ACTIVE` with `grace_until`; the charge is `RETRY_EXHAUSTED` for that billing day. A new day gets a new logical charge. `E1308` is different: service is suspended immediately.

### Webhooks and SMS

- Every webhook event is stored by a hash of the full event payload. A replay returns `S1000` and changes nothing.
- Webhooks never call Direct Debit, so they cannot double-charge by construction.
- Old events (lower `timeStamp`) cannot overwrite newer state.
- SMS is at-most-once via a unique dedupe key (`welcome`, `receipt:{chargeId}`, `goodbye:{cycle}`). A carrier failure cannot roll back money state. A terminal successful charge also repairs a never-claimed receipt on the next job run; the dedupe key prevents a second one.

### Validation and secrets

- Public opt-in accepts only `tel:` + 5–15 digits.
- Platform-originated `subscriberId` is opaque: it may be a real number or a stable masked alias. No code parses a phone number from it.
- Amounts are positive decimal strings with exactly two fractional digits.
- Credentials come from environment; they are never hard-coded in PHP and never logged.
- Admin job/retry is protected by `X-Admin-Token` (demo token, not real auth).

---

## Configuration

| Variable | Default in Compose | Purpose |
|---|---|---|
| `CARRIER_APPLICATION_ID` | `APP_000123` | Platform application ID |
| `CARRIER_PASSWORD` | local demo password | Platform password, required |
| `CARRIER_BASE_URL` | `http://platform-mock:8081` | Platform base URL |
| `DAILY_AMOUNT` / `CURRENCY` | `5.00` / `XTS` | Daily fee |
| `BILLING_TIMEZONE` | `UTC` | Defines the billing-day boundary |
| `ADMIN_TOKEN` | `local-admin-token` | Demo admin endpoint token |
| `MAX_CHARGE_ATTEMPTS` | `3` | Bounded attempts per billing day |
| `RETRY_BACKOFF_SECONDS` | `5,15,45` | Backoff per attempt |
| `GRACE_DAYS` | `3` | Grace after retry exhaustion |
| `MOCK_CHARGE_STATUS` | `S1000` | Initial mock debit status |
| `MOCK_AUTO_PUSH` | `true` | Push subscription callbacks to the service |

The mock has global runtime settings: status, callback auto-push, and debit delay. Use its UI or `POST /mock/settings`. Use `POST /mock/subscriber-status` for a per-subscriber override so one scenario does not change every `ACTIVE` subscriber. By default the mock returns `E1337` only when the same `externalTrxId` already succeeded; setting `chargeStatus` to `E1337` (globally or for one subscriber) forces it for a new key too. A previous non-success may be retried with the same key (the assignment explicitly calls that out as an intentional logical retry).

---

## Deliberately out of scope

Real auth/SSO, multi-currency, USSD, DLR handling, Query Balance, production infrastructure, pixel-perfect UI, and a reconciliation API for a lost `S1000` response. Those trade-offs and known gaps are recorded in [`DECISIONS.md`](DECISIONS.md).
