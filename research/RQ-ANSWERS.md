# Research questions and answers

Tags: `[verified]` (checked against a source, add link and section), `[unverified]` (read or heard, not checked), `[opinion]` (my judgment).
Rule: stop a question when you can write its "Done when" line. Time boxes are a ceiling.

---
## Day 1: money core

### RQ1. Idempotency (90 min)
Feeds: idempotency table design, payload fingerprint.

Sources:
- https://docs.stripe.com/api/idempotent_requests
- https://brandur.org/idempotency-keys
- https://github.com/brandur/rocket-rides-atomic

Done when: I can say what is stored and when, what happens with the same key and a different payload, when keys expire, and what happens with two parallel requests on one key.

Answer:
- **What is stored and when:** Claim the key up front when a request starts (scoped by merchant/mode/method/path/key) with a canonical payload fingerprint (e.g., SHA-256 hash of normalized parameters), status (`in_progress`), and lease/lock timestamp so concurrent duplicates see it immediately. Once execution finishes, persist the response status code and response body with status `completed`. Keep business records (`payments`, `payment_attempts`, wallet/transaction rows) independent of and longer-lived than the idempotency table.
- **Same key and a different payload:** Reject the request with an idempotency mismatch error (`idempotency_error`) because the payload fingerprint differs from the stored record.
- **When keys expire:** Keys are kept for at least 24 hours (Stripe v1 baseline) before pruning; after pruning, the key may be treated as a new request. Never rely on key expiry alone to protect settled money—use payment state machines, unique references, and wallet/transaction constraints.
- **Two parallel requests on one key:** Only one request claims the key and executes; the concurrent duplicate hits an `in_progress` record and returns a conflict error (`409` `idempotency_error`) instead of executing twice. If a winning worker dies mid-flight, lease/recovery rules plus payment attempt verification prevent a dead lock or duplicate external charge.

Open questions:
- Exact key lease/stale-lock recovery window before allowing recovery/re-check (`D-001`).
- Exact canonicalization rules for nested JSON/arrays/query params when computing the payload fingerprint (`D-002`).
- Whether `422` validation errors before external calls clear/release the key or store a failed/validation outcome.

### RQ2. Webhooks (90 min)
Feeds: inbound verification, outbound signing, retry rules.

Sources:
- https://docs.stripe.com/webhooks
- https://docs.stripe.com/events/manage-webhook-endpoints
- https://paystack.com/docs/v2/developer-tools/integration/webhooks

Done when: I know how signing works (raw body, HMAC, timestamp), the retry rules, how duplicates and out-of-order events are handled.

Check: which Paystack signature header does my account send? Is the old one deprecated?

Answer:
- **How signing works (raw body, HMAC, timestamp):** Compute the HMAC over `<timestamp>.<raw_request_body>` using the exact raw bytes received before any JSON parsing/re-serialization, compare with constant-time equality, and reject timestamps outside the allowed tolerance window (such as 300 seconds) to prevent replay attacks. Support multiple candidate signatures/keys during secret rotation windows.
- **Retry rules:** Non-2xx responses and timeouts trigger automatic retries over hours or up to days (e.g., Paystack retries live failures every 3 minutes for the first 4 attempts, then hourly for up to 72 hours, with a 30-second timeout). Return `200` quickly after durable receipt/enqueue, make handlers retry-safe, and stop retrying once a `2xx` is returned.
- **Duplicates and out-of-order events:** Deduplicate by unique event ID (`evt_...` for outbound; provider event ID / `(provider, event_id)` for inbound) and enforce idempotent state/balance transitions so retries are safe no-ops. Do not rely on arrival order—guard transitions with a strict state machine, version/timestamp checks, and/or state verification so late or out-of-order events cannot corrupt or regress state.
- **Paystack signature header check:** Paystack uses `Paystack-Signature` (`t=<unix>,v1=<key_id>:<hex_hmac_sha512>` over `<t>.<raw_body>` keyed with a `whsec_...` webhook signing secret, separate for test and live). The older `X-Paystack-Signature` header (HMAC-SHA512 of raw body keyed with the API secret key, with no timestamp) is **deprecated**—verify `Paystack-Signature` once active for your mode, and keep `X-Paystack-Signature` verification only while still relying on the secret key before rotating to a signing secret.

Open questions:
- Exact timestamp tolerance window (e.g., 300 seconds) and secret overlap duration for PayMesh outbound webhooks (`D-007`).
- Backoff schedule, max attempts, and dead-letter/manual replay behavior for failed outbound deliveries (`D-007`, `D-008`).
- Confirm on the Paystack Dashboard whether `Paystack-Signature` (`whsec_...`) is already active on test and live modes for this account.

### RQ3. Payment states and verification (60 min)
Feeds: state machine, "never trust a redirect or webhook alone" rule.

Sources:
- https://paystack.com/docs/payments/verify-payments/

Done when: I can draw my state machine (INITIALIZED, PENDING, PROCESSING, SUCCESS, FAILED, CANCELLED, EXPIRED) with allowed moves only.

Answer:
- **Never trust a redirect or webhook alone:** Browser redirects can be tampered with, dropped, or never reached, and webhooks can arrive out of order, be duplicated, or not cover every outcome. Always verify authoritatively on the server (`GET /transaction/verify/:reference` for Paystack) and check `data.status`, `data.amount`, and `data.currency` against the stored payment record under a DB lock before granting value or crediting a wallet.
- **Provider status normalization:** Paystack reports transaction outcome in `data.status` (e.g., `success`, `failed`, `abandoned`, `pending`, `processing`, `ongoing`, `queued`, `reversed`), not top-level `status`. Map non-terminal provider states (`pending`, `processing`, `ongoing`, `queued`) to active PayMesh states, `success` to `SUCCESS` (after amount/currency verification), and `failed`/`abandoned` to `FAILED`/`EXPIRED`/`CANCELLED` according to lifecycle rules.
- **Allowed state transitions (strictly one-way into terminal states):**
  - `INITIALIZED` -> `PENDING`, `PROCESSING`, `CANCELLED`, `EXPIRED`
  - `PENDING` -> `PROCESSING`, `SUCCESS`, `FAILED`, `CANCELLED`, `EXPIRED`
  - `PROCESSING` -> `SUCCESS`, `FAILED`
  - `SUCCESS`, `FAILED`, `CANCELLED`, `EXPIRED` -> no outgoing moves (terminal states; late or duplicate callbacks are idempotent no-ops).

Open questions:
- Exact mapping of Paystack `abandoned` and `ongoing` statuses to `PENDING`, `PROCESSING`, `CANCELLED`, or `EXPIRED` (`D-004`).
- How `Payment` vs. `PaymentAttempt` states interact during failover so a failed first attempt does not prematurely mark the parent `Payment` terminal (`D-015`).
- Timeout/poller rules for payments stuck in `PENDING` or `PROCESSING` when neither redirect nor webhook arrives.

### RQ4. Locking and isolation (90 min)
Feeds: wallet update strategy, deadlock avoidance.

Sources:
- https://www.postgresql.org/docs/current/explicit-locking.html
- https://www.postgresql.org/docs/current/transaction-iso.html
- https://laravel-news.com/managing-data-races-with-pessimistic-locking-in-laravel
- Hussein Nasser: ACID, isolation. DDIA: the transactions chapter.

Done when: I can choose row lock, serializable, or optimistic and write why. I can explain how a deadlock happens and how lock ordering stops it.

Answer:
- **Locking & isolation choice:** Use pessimistic row locks (`SELECT ... FOR UPDATE` via `lockForUpdate()` inside `DB::transaction()`) for wallet balance mutations and payment state transitions, backed by DB constraints (such as non-negative balance checks). Row locks serialize conflicting writers directly on the target row without high retry churn under contention, unlike optimistic locking which fails/retries under hot wallet contention, and without needing full-transaction `SERIALIZABLE` retry loops for straightforward per-row balance/state updates (though `SERIALIZABLE` with retry can be evaluated where multi-row range/read-skew invariants apply). Never hold row locks across external HTTP calls.
- **How a deadlock happens:** Two or more transactions hold locks that others need in a cycle—for example, Tx1 locks Wallet A and tries to lock Wallet B while Tx2 locks Wallet B and tries to lock Wallet A. Both wait forever until PostgreSQL's deadlock detector aborts one transaction (`40P01`).
- **How lock ordering stops deadlocks:** Every code path that locks multiple rows acquires locks in the exact same deterministic order (such as ascending `id` order across locked rows or a fixed resource order), breaking the circular-wait condition required for a deadlock.
===
Open questions:
- Exact lock-timeout / statement-timeout settings and retry policy for transient lock contention or `40P01`/`40001` errors (`D-003`).
- Whether any cross-row or read-then-write balance check needs `SERIALIZABLE` or a conditional `UPDATE ... WHERE` guard in addition to `FOR UPDATE` (`D-003`).

---
## Day 2: API, reliability, security

### RQ5. Stripe API conventions (90 min)
Feeds: `.github/instructions/api.instructions.md` (final version).

Sources:
- https://docs.stripe.com/api
- https://docs.stripe.com/api/errors
- https://docs.stripe.com/keys-best-practices

Done when: IDs, errors, pagination, versioning, and test and live keys are final.
Answer:
- **IDs & object envelope:** Use prefixed identifiers (`pay_`, `plk_`, `wd_`, `key_`, `mer_`, `evt_`, `req_`) with `snake_case` JSON keys; every resource carries `id`, `object`, `created` (Unix timestamp), and `livemode` (`true`/`false`), and every response returns `X-Request-Id`.
- **Errors:** Single envelope `{ "error": { "type", "code", "message", "param" } }` with canonical types (`invalid_request_error`, `authentication_error`, `permission_error`, `idempotency_error`, `rate_limit_error`, `api_error`), accurate HTTP codes (`400`/`401`/`403`/`404`/`409`/`422`/`429`/`5xx`), and zero secret/stack-trace leakage.
- **Pagination:** Keyset cursor pagination (`limit` default 20/max 100, `starting_after`, `ending_before`) with deterministic ordering (`created_at DESC, id DESC`) and `{ "object": "list", "data": [], "has_more": false }`.
- **Versioning:** Base path `/v1` with additive-only changes inside the version; breaking changes require a new versioned path and deprecation window.
- **Test & live API keys:** Hard environment separation (test keys never touch live data or live providers), least-privilege scopes/permissions, one-time plaintext reveal, cryptographic hash storage at rest (plus non-secret prefix/last-4), and overlap rotation with instant revocation on compromise.

Open questions:

- Exact key prefix convention (`sk_live_` / `sk_test_` vs. `key_live_` / `key_test_`) and restricted/read-only key scopes (`D-013`).
- Whether `422` validation errors use `invalid_request_error` with field-level `param` mapping in Laravel Form Requests (`D-012`).
- Rate-limit response headers (`Retry-After`, quota headers) for `rate_limit_error`.


### RQ6. Queues and outbox (60 min)

Feeds: outbox table, outbound webhook retry and backoff.

Sources:
- https://microservices.io/patterns/data/transactional-outbox
- https://github.com/brandur/rocket-rides-atomic (see the staged jobs and completer)
- Laravel docs: Queues. Hussein Nasser: message queue and pub/sub.
Done when: I can sketch the outbox table and the retry and backoff for webhooks.

Answer:
- **Transactional outbox over bare Redis dispatch:** Insert an immutable `outbox_events` row (`evt_...`, `merchant_id`, `livemode`, `event_type`, JSONB `payload`, `status`, `attempts`, `next_attempt_at`, `locked_until`, `last_error`) inside the same PostgreSQL transaction as the balance/payment update. A dispatcher claims due rows with `FOR UPDATE SKIP LOCKED` and dispatches Laravel `ShouldQueue` jobs, eliminating dual-write loss if Redis or a worker crashes after commit.
- **Queue execution & fairness (Laravel):** Use Redis queues with `WithoutOverlapping` (keyed by `event_id` / delivery target) and `RateLimitedWithRedis` (per-merchant) so one unresponsive merchant endpoint cannot starve global delivery, plus `ThrottlesExceptions` for upstream instability.
- **Retry & backoff rules:** Keep the same `evt_` ID on every retry for receiver deduplication. Enforce a 10s request timeout; treat `2xx` as success, retry `408`/`429`/`5xx`/network timeouts with exponential backoff + jitter (e.g., 1m -> 5m -> 15m -> 1h -> 3h -> 6h -> 12h -> 24h), and move permanent `4xx` failures (`400`, `401`, `403`, `404`, `410`) to a dead/failed state instead of looping.

Open questions:
- Exact `locked_until` lease duration and reaper cadence for workers that `SIGKILL` mid-HTTP request (`D-008`).
- Whether outbound delivery attempts live in a separate `webhook_delivery_attempts` table for audit/dashboard history (`D-007`).
- Auto-disable threshold for merchant endpoints after consecutive dead deliveries.

### RQ7. Routing and circuit breaker (60 min)

Feeds: health signals, failover rules.

Sources:
- https://www.martinfowler.com/bliki/CircuitBreaker.html

Done when: I have chosen health signals and the three states. I can answer: if Paystack times out, can I retry on Flutterwave without charging twice?

Answer:
- **No direct failover retry on timeout:** A timeout is an ambiguous outcome, not a confirmed failure. Never retry the same charge onto Flutterwave while Paystack is unknown—keep the `PaymentAttempt` in `PROCESSING`/verifying, reconcile via status check + webhooks, and only route a new attempt to Flutterwave if the breaker is already `OPEN` before submission or Paystack explicitly confirms no charge occurred. Never fail over on issuer declines.
- **Health signals (per provider + operation + livemode):** Key breakers separately (e.g., `paystack:charge:live`, `flutterwave:charge:live`). Trip on transport timeouts, `5xx`, sustained `429`s, and tail-latency breaches over a minimum sample window; exclude `4xx` client/validation errors and card declines.
- **Three states:** `CLOSED` (normal tracking) -> `OPEN` (fast-fail + skip provider on threshold breach) -> `HALF-OPEN` (bounded probe concurrency; successes close with gradual ramp, any fault re-opens).

Open questions:
- Exact Redis vs. DB-backed breaker state sync across multiple PHP-FPM/worker nodes during `HALF-OPEN` probing.
- Whether `payment_attempts` enforces a partial unique index on active `PROCESSING` attempts per `payment_id`.
- Per-merchant routing overrides (pinning a merchant to Paystack or Flutterwave for compliance/settlement).

### RQ8. Security (60 min)

Feeds: `RISKS.md`, callback URL rules.

Sources:
- https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
- https://docs.stripe.com/keys-best-practices
Done when: `RISKS.md` has a 5 to 8 line threat list and I have callback URL rules (think about redirects and DNS).

Answer:
- **Callback URL & SSRF rules:** Enforce `https://` in live mode; block private/loopback/link-local/metadata IPv4 & IPv6 ranges (including IPv4-mapped addresses); resolve DNS once, validate every returned IP, and pin the outbound connection/TLS SNI to that IP to defeat DNS rebinding; disable automatic `30x` redirects; cap timeouts and response sizes.
- **API key hygiene (`D-013` alignment):** Keep test/live isolated, reveal once, store only hashes + lookup prefix/last-4, enforce least-privilege scopes and optional per-key IP allowlists (behind trusted proxy config), support grace-period rotation, revoke immediately on compromise, and block secrets with pre-commit scans and log redaction.
- **Threat baseline:** Captured in the 7-item `RISKS.md` list covering SSRF/rebinding, redirects, key compromise, webhook replay, double-charge races, log/error leakage, and supply-chain risk.

Open questions:
- Exact PHP/Laravel HTTP client pinning mechanism (e.g., Guzzle/cURL `CURLOPT_RESOLVE` + IP-validation hook) and whether dual-stack IPv6 egress is available in deployment.
- Whether `D-017` should also explicitly ban merchant-supplied callback URLs on checkout/payment-link creation or restrict them to pre-registered endpoint IDs.
- Minimum IP allowlist audit retention and alerting rules for repeated `403` IP-mismatch attempts.

### RQ9. Old code audit (90 min)

Feeds: `TEARDOWN.md`.

Sources: clean-slate decision (intentionally not reusing old PayMesh repo code).

Done when: every area in `TEARDOWN.md` is marked keep, rewrite, or drop, with a reason.

Answer:
- **Clean-slate decision (`[opinion]`):** I am intentionally not reusing code or doing a line-by-line teardown of my old PayMesh repo so I can design the new version from first principles against Stripe-style API invariants (`D-001`–`D-017`), Paystack/Flutterwave specs, and explicit failure-mode testing.
- **Verdicts in `TEARDOWN.md`:** All areas—including core payment rails, idempotency, row locking, inbound/outbound webhooks, SSRF guards, hashed API keys, team RBAC, admin backoffice, B2B withdrawals with verification tokens, tests, and docs—are marked `rewrite` so every v1 capability is built fresh with consistent invariants and Pest tests.

Open questions:
- Exact v1 permission matrix for team RBAC and audit-log requirements for admin backoffice actions.
- Exact verification-token TTL, replay rules, and approval thresholds for B2B withdrawals.

---
## Day 3: providers, fraud link, decisions

### RQ10. Provider facts (90 min)

Feeds: provider port (`D-016`), status mapping (`D-004`).

Sources:
- Paystack:
  - Verify Payments & Statuses: https://paystack.com/docs/payments/verify-payments/
  - Webhooks (`Paystack-Signature` v2 HMAC-SHA512, 300s replay window): https://paystack.com/docs/payments/webhooks/
- Flutterwave (active second rail — replacing Cray):
  - Definitions (`tx_ref`, Bearer auth, Checkout): https://developer.flutterwave.com/docs/definitions
  - Webhooks (`200 OK`, 60s timeout, 3 retries @ 30m, always re-verify): https://developer.flutterwave.com/docs/webhooks
  - Payouts / Transfers (`NEW`, `PENDING`, `SUCCESSFUL`, `FAILED`): https://developer.flutterwave.com/docs/payout-outflow/introduction

Done when: I have a table for each provider: initialize, verify, webhook, payout, status names, and my mapping to my own states.

#### Paystack (`paystack` adapter)

| Capability | Provider fact | Notes / normalization |
|---|---|---|
| **Initialize** | Server-side initialize with `Authorization: Bearer <secret>`; amount in smallest currency unit (`kobo` for `ngn`). | Create `PaymentAttempt` (`INITIALIZED` → `PENDING`) with our unique `provider_reference`. |
| **Verify** | `GET https://api.paystack.co/transaction/verify/:reference` (`Authorization: Bearer YOUR_SECRET_KEY`). **Critical:** top-level `status` only means the HTTP/API call succeeded; the real outcome is `data.status`. | Always check `data.status`, `data.amount`, and `data.currency` before granting value. |
| **Webhook** | Header `Paystack-Signature` (`t=<unix>,v1=<kid>:<sig>`); HMAC-SHA512 over `<t>.<raw_body>` with `whsec_...` secret; reject `t` outside **±300s**; constant-time compare; return `200 OK` quickly and verify asynchronously. Legacy `x-paystack-signature` is deprecated during migration. | Also publishes static webhook source IPs (`52.31.139.75`, `52.49.173.169`, `52.214.14.220`) — optional defense-in-depth, not a replacement for HMAC. Paystack primarily sends webhooks for successful charges (`charge.success`), not all failures. |
| **Payout** | Transfers API (`transfer.success` / `transfer.reversed` webhooks). | Track payouts separately from charges; never conflate `transfer.reversed` with a charge reversal. |
| **Status names** | `abandoned`, `failed`, `ongoing`, `pending`, `processing`, `queued`, `reversed`, `success`. | `success` is the only status meaning money moved; `reversed` is post-settlement (refund/chargeback). |

**Paystack → PayMesh state mapping (`D-004`):**

| Paystack `data.status` | PayMesh state | Why |
|---|---|---|
| `ongoing`, `pending`, `processing`, `queued` | `PROCESSING` | Still in flight (OTP, bank transfer, direct debit, or bulk queue); do **not** grant value or fail over. |
| `success` | `SUCCESS` | Terminal; only transition after `verify()` confirms `amount` + `currency` + `reference`. |
| `failed` | `FAILED` | Terminal for this `PaymentAttempt`; inspect `gateway_response` (do not reroute issuer declines). |
| `abandoned` | `EXPIRED` (or `CANCELLED`) | Customer never completed checkout (typically ~24h session expiry). |
| `reversed` | Keep `Payment` as `SUCCESS`; emit reversal/refund event | Post-settlement reversal does not regress terminal `SUCCESS` (`D-004`). |

---

#### Flutterwave (`flutterwave` adapter)

| Capability | Provider fact | Notes / normalization |
|---|---|---|
| **Initialize** | Server-side Checkout / Payment link creation with `Authorization: Bearer <secret>`; pass our unique `tx_ref`. | Store `tx_ref` as `provider_reference` on `PaymentAttempt`. |
| **Verify** | Server-side transaction verification endpoint (confirm `status`, `amount`, `currency`, and `tx_ref` match expected values). | Flutterwave docs explicitly require re-querying verify API before giving value after a webhook. |
| **Webhook** | JSON `POST` with `event` and `data` (`id`, `status`, etc.); must return `200 OK` within **60s** (`3xx` treated as failure); retries **3 times at 30-minute intervals** if enabled. **Do not rely on IP whitelisting** — Flutterwave IPs are dynamic. | Verify signature header on raw body before processing, deduplicate by `(provider, provider_event_id)`, and re-verify via API before granting value. |
| **Payout** | `POST` create transfer (`amount`, `currency`, `account_bank`, `account_number`, optional `callback_url`); IP whitelisting required for server-side transfer calls; get-transfer endpoint + resend failed transfer webhook supported. | Transfer statuses: `NEW`, `PENDING`, `SUCCESSFUL`, `FAILED` (`complete_message` explains reason). |
| **Status names** | Payouts: `NEW`, `PENDING`, `SUCCESSFUL`, `FAILED`. Charges: verified via `data.status` (`successful`, `failed`, `pending`, etc. — confirm exact casing per v3/v4 in adapter tests). | Normalize case-insensitively at the adapter boundary (`D-016`). |

**Flutterwave → PayMesh state mapping (`D-004`):**

| Flutterwave status | PayMesh state | Why |
|---|---|---|
| `NEW` (transfer) | `INITIALIZED` | Created, not yet submitted/settled. |
| `PENDING` / `pending` | `PROCESSING` | Currently being processed; fence against failover. |
| `SUCCESSFUL` / `successful` | `SUCCESS` | Terminal; only transition after `verify()` confirms `amount` + `currency` + `tx_ref`. |
| `FAILED` / `failed` | `FAILED` | Terminal for this `PaymentAttempt`; record `complete_message` as failure reason. |

---

Answer:
- **Normalized adapter boundary (`D-016`):** Both Paystack and Flutterwave expose `initialize`, `verify`, `parseWebhook`, and `payout` behind `PaymentProviderPort`, returning a canonical `ProviderResult` DTO so PayMesh core logic never inspects raw provider status strings or top-level `status` booleans.
- **Verify-before-value rule holds for both:** Paystack (`data.status`) and Flutterwave (`tx_ref` + `amount` + `currency`) both require server-side verification before transitioning to `SUCCESS`.
- **Security difference:** Paystack uses static webhook IPs + timestamped `Paystack-Signature` (`HMAC-SHA512`, `±300s`); Flutterwave uses dynamic IPs so signature verification is mandatory and IP allowlisting must not be used for inbound webhooks (whereas IP whitelisting *is* required for outbound Flutterwave Transfer API calls).
- **Cray replaced:** Active rails are strictly **Paystack** and **Flutterwave**.

Open questions:
- Exact Flutterwave API version (`v3` vs. `v4`) and webhook signature header name (`verif-hash` vs. `flutterwave-signature`) to pin in the `flutterwave` adapter.
- Exact Paystack payout status names (`pending`, `success`, `failed`, `reversed`, `otp`) to verify against the Paystack Transfers docs before implementing `payout()`.
- Whether Paystack `abandoned` maps strictly to `EXPIRED` in `D-004` (reserve `CANCELLED` for explicit merchant/user cancellation).

### RQ11. Fraud-link contract (90 min)

Feeds: event shape, response shape, gateway rules.

Sources:
- https://docs.stripe.com/radar/risk-evaluation
- My Mule Detector research (`money-mule-detector`, in progress — thresholds/features TBD pending `W2-T5` / `v0.2.0`)

Done when: I have defined what PayMesh sends, what comes back (level, score, reasons), and what the gateway does for allow, review, and block. I have decided what happens if the detector is down (fail open or closed) and the timeout.

Answer:
- **Request shape `[opinion]`:** Send `schema_version`, `request_id` (`X-Request-Id`), `payment_id` (`pay_`), `merchant_id` (`mer_`), `livemode`, `amount_minor`, `currency`, `channel`, hashed device/IP/counterparty identifiers, and optional rolling graph features before creating a `PaymentAttempt`.
- **Response shape `[verified]` / `[opinion]`:** `decision` (`allow` | `step_up` | `hold`), `risk_level` (`normal` | `elevated` | `highest` | `unknown`, aligned with Stripe Radar's outcome/risk-level framing), `score` (0–99 or null), `reason_codes[]` (e.g., `shared_device`, `new_account_burst`, `fast_pass_through`), and `model_version`.
- **Gateway rules `[opinion]`:** `allow` → proceed to routing; `step_up` → require extra verification/challenge before settlement; `hold` → block execution/payout, log audit trail, and never trigger cross-rail failover.
- **Timeout & outage policy `[opinion]`:** Enforce a strict timeout budget (target 250–500 ms on synchronous payment creation); **fail-closed** (`hold`/`step_up`) by default on withdrawals and high-risk `livemode` flows, with configurable fail-open (`risk_level: "unknown"`) only for explicitly approved low-risk/test paths.

Open questions:
- Finalize exact `score` cutoffs and `reason_codes` taxonomy once `money-mule-detector` completes `W2-T5` / `v0.2.0`.
- Whether fraud evaluation runs strictly inline on `POST /v1/payments` or also shadows/re-scores on `POST /v1/withdrawals`.
- Exact per-merchant/per-`livemode` override flags for fail-open vs. fail-closed.