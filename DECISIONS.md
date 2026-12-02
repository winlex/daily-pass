# Decisions and trade-offs

## The money path

I made one logical daily charge per `(subscriberId, billingDay)` and made it deterministic. `externalTrxId` is a hash of `applicationId + subscriberId + billingDay` only. It excludes the attempt number, amount, currency and wall-clock time on purpose: a retry, a re-run, a restart or even a same-day amount config change must reuse the same Platform key. The local `charges` table has a `UNIQUE(subscriber_id, billing_day)` constraint and a terminal success row, so a second job run never reaches the Platform.

The charge executes inside `BEGIN IMMEDIATE` and holds the SQLite write lock across the Direct Debit HTTP call. This is a deliberate throughput-for-correctness trade-off. It makes STOP and charge linearizable: STOP either waits for the in-flight debit and commits after it, or wins the lock first and the charge transaction sees `INACTIVE` and skips. The alternative — a distributed “in-flight” flag plus a lease — is more scalable but adds failure modes. For this single-node demo, a real lock is easier to prove and is covered by a two-process test. Production would use Postgres row locks or a per-subscriber queue, not hold a DB transaction over HTTP.

The audit tables separate the logical charge from each attempt. Every attempt stores status code, `externalTrxId`, `referenceId`, timestamp and transport success. That answers the finance question without reconstructing history from logs.

## Error policy

`E1326` and `E1318` are retryable; retries use the same key and bounded exponential backoff. After the last attempt the subscriber stays `ACTIVE` with `grace_until`, while the day’s charge becomes `RETRY_EXHAUSTED`; there is no fourth same-day attempt. `E1308` is permanent and suspends immediately. `E1337` is terminal duplicate: I do not retry it and do not send a second receipt. Unknown status codes are also terminal (`MANUAL_REVIEW`) because retrying an unknown money operation is how double charges happen.

A transport error or a 5xx is treated as “outcome unknown”. The service retries with the same key, so if the Platform actually charged, it answers `E1337` and we stop. If that happens after the Platform success was lost before our DB commit, the local row is `DUPLICATE`, not `SUCCESS`; the mock returns the original `referenceId` on `E1337`, so finance can still report charged plus the reference. A real Platform may not return it, in which case that reference remains an accepted reconciliation gap. We still do not send a second receipt on `E1337`, because we cannot prove the first one was not already delivered.

The mock deliberately returns `E1337` only when the same key previously succeeded. After `E1326`/`E1318`/`E1308`, retrying the same key is allowed because no money moved; this models the assignment’s “reusing the same value for a logical retry is intentional” note.

## Webhooks and SMS

Subscription webhooks are idempotent by a hash of the full event payload and never call Direct Debit. A replayed event returns `S1000` and changes nothing. Events with an older `timeStamp` cannot resurrect an older state; local transitions (opt-in start and STOP) also advance the watermark with millisecond precision, so a delayed `REGISTERED` cannot revive a STOP and a delayed `UNREGISTERED` cannot cancel a re-opt-in. SMS uses a unique dedupe key per logical message (`welcome`, `receipt:{chargeId}`, `goodbye:{cycle}`), so duplicate webhooks/job re-runs cannot produce duplicate receipts. A later job run also repairs a receipt that was never claimed after the charge committed. The remaining trade-off is at-most-once, not exactly-once: a crash after claiming an SMS but before the carrier answers can lose that SMS. I chose a possible missing receipt over a duplicate charge or duplicate receipt; a production system would add an outbox/retry worker.

`SUSPENDED` is still a live Platform subscription, so `STOP` from a suspended subscriber follows the same opt-out path as `ACTIVE`: the local state becomes `INACTIVE`, the Platform receives `action:"0"`, and one goodbye SMS is sent. Without that, a suspended subscriber could stop locally while remaining `REGISTERED` on the Platform.

## Storage and infrastructure

SQLite is intentional for a zero-install `docker compose up` demo: no external DB container, no migrations service, no credentials to bootstrap. It is not the production choice. The schema and repository/service boundaries are small enough to swap for Postgres. The built-in PHP server with `PHP_CLI_SERVER_WORKERS=4` is also demo infrastructure, not a production web server.

## Security and validation

Credentials are required env vars in PHP; Compose supplies local-only demo values. There are no credential literals in application code and no request bodies or passwords in logs. Public opt-in validates `tel:` + digits. Platform IDs are treated as opaque (real or masked) and never parsed. Amounts are validated as positive 2-decimal strings. Admin job/retry uses a demo `X-Admin-Token`; real authentication/SSO is explicitly out of scope, as are multi-currency, USSD, DLR and Query Balance.

## Known gaps

- No reconciliation call for a lost `S1000` reference (not in the supplied contract).
- SMS is at-most-once, not retried by an outbox.
- The mock has global settings plus per-subscriber status overrides; it is still not a full scriptable scenario engine.
- Opt-out is committed locally before the Platform call. If that call fails, the subscriber stays `INACTIVE` with `optout_sync_pending`, but the sync is retried by the next STOP, not by a background worker.
- Admin endpoints and the status/finance views have no real auth.
- SQLite serializes all writers while a debit is in flight, so throughput is intentionally low.
