# Decisions

Rule: no decision is accepted without at least one `[verified]` claim behind it.
Entry format:

```
## D-000: title
Status: open / proposed / accepted
Context:
Options: A) ... B) ...
Decision:
Why:
Evidence: [verified] claim (source, section)
Consequences:
```

## Open decisions
| # | Decision | Status |
|---|---|---|
| D-001 | Idempotency storage and expiry | accepted |
| D-002 | Payload fingerprint method | accepted |
| D-003 | Locking strategy (row lock, serializable, optimistic) | accepted |
| D-004 | Payment state machine and allowed moves | accepted |
| D-005 | Money type and currency handling | accepted |
| D-006 | Inbound webhook verification and replay window | accepted |
| D-007 | Outbound webhook signing, retry, and backoff | accepted |
| D-008 | Outbox table shape | accepted |
| D-009 | Routing health signals and circuit breaker rules | accepted |
| D-010 | Failover safety (no double charge) | accepted |
| D-011 | Fraud-link contract and fail open or closed | proposed |
| D-012 | ID prefixes, error shape, pagination, versioning | accepted |
| D-013 | API key format, test and live separation | accepted |
| D-014 | Shape of `LedgerPort` and `ReconciliationPort` (empty) | open |
| D-015 | `Payment` vs. `PaymentAttempt` separation & provider reference mapping | accepted |
| D-016 | `PaymentProviderPort` contract & capability/status normalization | accepted |
| D-017 | Outbound webhook SSRF protection & egress policy | open |


## D-001: Idempotency storage and expiry

Status: accepted

Context: Mutating POST endpoints (such as payment creation, payment links, withdrawals, and key creation) can be retried after network drops, timeouts, or double-clicks.

Options:

 A) Store idempotency records in PostgreSQL with a 24-hour minimum retention window, atomic up-front claim (`in_progress` -> `completed`), and a stale-lease recovery guard. 

B) Store idempotency keys in Redis with a 24-hour TTL without DB persistence.

Decision: Option A — store idempotency records in PostgreSQL scoped by `(merchant_id, livemode, method, path, key)` with at least a 24-hour retention window before pruning, claiming atomically at request start (`in_progress`) and saving status + response body upon completion (`completed`).

Why: PostgreSQL avoids split-brain crashes between a separate cache and business tables, handles concurrent in-flight requests cleanly (`409` conflict), and lets business tables outlive the 24-hour key TTL.

Evidence: [verified] Stripe API v1 retains idempotency keys for at least 24 hours and treats reuse after removal as new (https://docs.stripe.com/api/idempotent_requests); [verified] atomic claim + three-state lifecycle (`absent`, `in_flight`/`in_progress`, `completed`) with lease reaping prevents duplicate execution and stuck keys (https://brandur.org/idempotency-keys; https://www.alekseialeinikov.com/en/blog/topics/architecture/idempotency-in-practice-api-retries-2026).

Consequences: Requires a `idempotency_keys` table/migration, a periodic cleanup/pruning job after the 24-hour window, and stale `in_progress` lease handling; business state remains authoritative after key expiry.

## D-002: Payload fingerprint method

Status: accepted

Context: A client may accidentally or erroneously reuse an existing Idempotency-Key with modified request parameters (for example, a different amount, currency, or recipient).

Options: 

A) Store a SHA-256 hex digest of a canonicalized request representation (normalized method, path, and recursively key-sorted JSON parameters) and reject mismatches with `idempotency_error`. 

B) Compare raw request bytes directly without canonicalization or hashing.

Decision: 

Option A — compute a `SHA-256` hash over a canonicalized JSON payload (sorted object keys, normalized structure, bound with method and path) at key claim time and reject subsequent requests with a mismatched fingerprint using `idempotency_error`.

Why: Canonicalization avoids false mismatches from harmless JSON key ordering or formatting differences, while a fixed-length `SHA-256` digest is compact to store/index and reliably detects changed request parameters.

Evidence: [verified] Stripe idempotent requests reject reusing an idempotency key with different parameters/request data (https://docs.stripe.com/api/idempotent_requests); [verified] canonical parameter hashing with cryptographic digests detects mismatched payloads on idempotency retries (https://brandur.org/idempotency-keys; https://github.com/brandur/rocket-rides-atomic).

Consequences: Requires a deterministic canonicalizer/hasher helper before claiming the idempotency key, plus tests covering identical canonical payloads, re-ordered JSON keys, and changed parameters.

## D-003: Locking strategy (row lock, serializable, optimistic)

Status: accepted

Context: Concurrent requests or callbacks can mutate the same wallet balance or payment state simultaneously, risking lost updates, race conditions, or deadlocks in PostgreSQL.

Options: 

A) Pessimistic row locks (`SELECT ... FOR UPDATE` via `lockForUpdate()`) inside `DB::transaction()` with deterministic lock ordering (lowest ID first) and no external HTTP calls while holding locks, paired with DB constraints. 

B) Optimistic locking via version/timestamp checks without row locks. 

C) Full `SERIALIZABLE` transaction isolation with client/job retry loops on all balance/state writes.

Decision: Option A — use `DB::transaction()` with `lockForUpdate()` for wallet balance mutations and payment state transitions, enforce deterministic lock ordering (lowest `id` first) across multi-row locks, enforce non-negative balance/state constraints in PostgreSQL, and never make external HTTP calls while holding a lock.

Why: Row locks directly serialize conflicting mutations on hot balance/payment rows without high retry storms under contention, while deterministic ordering prevents deadlocks and releasing locks before external calls avoids holding DB locks across network latency.

Evidence: [verified] PostgreSQL row-level locks (`FOR UPDATE`) block concurrent writers on the same row until transaction end and detect deadlocks when circular waits occur (https://www.postgresql.org/docs/current/explicit-locking.html; https://www.postgresql.org/docs/current/transaction-iso.html); [verified] pessimistic locking (`lockForUpdate()`) in Laravel prevents concurrent race conditions on sensitive state/balance updates (https://laravel-news.com/managing-data-races-with-pessimistic-locking-in-laravel).

Consequences: Requires deterministic lock-acquisition order in services, DB check/unique constraints alongside locks, and two-phase DB/HTTP flows so external calls never occur inside a transaction.

## D-004: Payment state machine and allowed moves

Status: accepted

Context: Payments move across asynchronous provider flows (checkout redirects, webhooks, retries, timeouts, and server-side verification) where out-of-order callbacks or spoofed redirects can corrupt state or double-credit wallets.

Options: 

A) Enforce an explicit seven-state machine (`INITIALIZED`, `PENDING`, `PROCESSING`, `SUCCESS`, `FAILED`, `CANCELLED`, `EXPIRED`) with strictly allowed transitions, server-side verification before `SUCCESS`, and terminal states (`SUCCESS`, `FAILED`, `CANCELLED`, `EXPIRED`) having no outgoing moves. 

B) Allow webhooks or redirects to directly set `SUCCESS` or `FAILED` without checking current state or verifying transaction details server-side.

Decision: Option A — use states `INITIALIZED`, `PENDING`, `PROCESSING`, `SUCCESS`, `FAILED`, `CANCELLED`, and `EXPIRED`, allowing only `INITIALIZED -> {PENDING, PROCESSING, CANCELLED, EXPIRED}`, `PENDING -> {PROCESSING, SUCCESS, FAILED, CANCELLED, EXPIRED}`, and `PROCESSING -> {SUCCESS, FAILED}`, with `SUCCESS`, `FAILED`, `CANCELLED`, and `EXPIRED` strictly terminal.

Why: Treating redirects/webhooks as untrusted triggers paired with server-side verification and row-locked state guards prevents double credits, spoofed completions, and backward state corruption when events arrive late or out of order.

Evidence: [verified] Paystack verify payments documentation shows transaction outcome lives in `data.status` (separate from top-level response status) and recommends verifying transactions server-side before granting value to avoid duplicate fulfillment (https://paystack.com/docs/payments/verify-payments/).

Consequences: State transitions must go through a single guarded transition routine under a DB lock, any illegal transition is rejected, and late/duplicate events on terminal payments are handled as safe no-ops rather than state regressions.

## D-005: Money type and currency handling

Status: accepted

Context: Floating-point arithmetic introduces rounding errors in balance updates, fee calculations, and provider amount comparisons across payments, wallets, and withdrawals.

Options: 

A) Store all monetary amounts as integers in the smallest currency unit (`BIGINT` in PostgreSQL, `int` in PHP) paired with a lowercase 3-letter ISO 4217 `currency` column, enforcing strict currency matching on all operations. 

B) Store amounts as floating-point numbers (`FLOAT`/`DOUBLE`) or implicit major-unit decimals without currency pairing.

Decision: Option A — represent every monetary amount as an integer in the smallest currency unit (for example, kobo for `ngn`) stored in PostgreSQL `BIGINT` columns and PHP `int` types, paired with a lowercase ISO 4217 `currency` string (`ngn` default for v1), rejecting floats and cross-currency arithmetic.

Why: Integer minor units guarantee exact arithmetic with zero floating-point drift, match Stripe's and Paystack's wire formats (both accept/return minor units like kobo/cents), and prevent accidental cross-currency bugs.

Evidence: [verified] Stripe API represents all monetary amounts as positive/negative integers in the smallest currency unit paired with a three-letter lowercase ISO currency code (https://docs.stripe.com/api/charges/object; https://docs.stripe.com/currencies#zero-decimal); [verified] Paystack initialize and verify endpoints pass and return `amount` as an integer in subunits/kobo alongside ISO `currency` (https://paystack.com/docs/payments/verify-payments/).

Consequences: Frontend displays must divide by `10^exponent` only at the UI boundary; backend requests, database columns, provider adapters, and tests strictly enforce `int` minor units and matching `currency` codes.

## D-006: Inbound webhook verification and replay window

Status: accepted

Context: Inbound webhooks from external payment providers arrive over the public internet and can be forged, tampered with, replayed after capture, or delivered multiple times due to provider retries.

Options: 

A) Verify each provider's cryptographic signature over the exact raw request body using constant-time comparison (`hash_equals`), enforce a 300-second timestamp replay window where supported (such as `Paystack-Signature` `t=...,v1=...`), deduplicate in PostgreSQL via unique `(provider, provider_event_id)`, return `200` quickly after durable receipt, and confirm payment state via server-side `verify()`. 

B) Parse JSON first, skip timestamp tolerance checks, and trust the webhook payload directly to credit wallets.

Decision: Option A — validate provider signatures against exact raw request bytes with `hash_equals`, enforce a 300-second (5-minute) timestamp tolerance window on timestamped headers (`Paystack-Signature`), persist inbound events with a unique `(provider, provider_event_id)` constraint before returning `200`, and trigger server-side verification before transitioning payment state or crediting wallets.

Why: Re-serializing parsed JSON breaks HMAC verification, missing timestamp checks allow captured webhook replays, and durable event deduplication plus server-side verification prevents duplicate credits when providers retry or send out-of-order callbacks.

Evidence: [verified] Stripe webhook signatures sign `<timestamp>.<raw_payload>` with HMAC-SHA256, require exact raw request body bytes, and enforce a default 5-minute (300s) timestamp tolerance against replay attacks (https://docs.stripe.com/webhooks); [verified] Paystack v2 `Paystack-Signature` signs `<t>.<raw_body>` with HMAC-SHA512 (`whsec_...` secret), recommends rejecting timestamps outside a 300-second window, and deprecates the timestamp-less `X-Paystack-Signature` header (https://paystack.com/docs/v2/developer-tools/integration/webhooks).

Consequences: Each `PaymentProvider` adapter must expose a `verifyWebhook(Request $request)` method reading raw `php://input` bytes; invalid signatures or expired timestamps return `401`/`403` without side effects, while duplicate verified events return `200` as idempotent no-ops.

## D-007: Outbound webhook signing, retry, and backoff

Status: accepted

Context: Merchants rely on PayMesh webhooks to fulfill orders after payments or withdrawals settle, but merchant endpoints can fail transiently, time out, or receive duplicate deliveries during retries.

Options: 

A) Deliver at-least-once from a durable outbox, sign `<t>.<raw_body>` with HMAC-SHA256 in `PayMesh-Signature: t=<unix>,v1=<hmac>` (supporting dual secrets during rotation), require a `2xx` within 10s, and retry retryable failures (`5xx`, `429`, `408`, timeouts) with exponential backoff + jitter while preserving the original `evt_` ID. 

B) Fire-and-forget HTTP POSTs directly from request handlers with no signing, retries, or delivery tracking.

Decision: Option A — sign outbound payloads with `PayMesh-Signature: t=<unix>,v1=<hmac>` (HMAC-SHA256 over `<t>.<raw_body>` using a `whsec_...` secret, emitting multiple `v1` signatures during secret rotation), enforce a 10-second response timeout, require any `2xx` for success, and retry `5xx`/`429`/`408`/network failures using exponential backoff with jitter (e.g., 1m, 5m, 15m, 1h, 3h, 6h, 12h, 24h) while keeping the same `evt_` event ID across attempts.

Why: Timestamped raw-body signatures prevent spoofing and replay attacks, dual `v1` headers allow zero-downtime secret rotation, and bounded exponential backoff with stable `evt_` IDs guarantees reliable delivery without overwhelming struggling merchant servers.

Evidence: [verified] Stripe signs outbound webhooks via `Stripe-Signature: t=<unix>,v1=<hmac>` over `<t>.<raw_payload>`, emits multiple `v1` values during secret rotation, requires a quick `2xx` response, and retries failed deliveries with exponential backoff while keeping the same event ID (`evt_`) for receiver idempotency (https://docs.stripe.com/webhooks; https://docs.stripe.com/events/manage-webhook-endpoints).

Consequences: Requires encrypted storage for merchant webhook secrets (current + previous during rotation), an outbound delivery worker respecting SSRF guards (`D-017`), attempt logging, and automatic endpoint disabling/alerting after exhausting max retries.

## D-008: Outbox table shape

Status: accepted

Context: Publishing merchant webhook events directly to a queue or HTTP endpoint after committing a payment or wallet change creates a dual-write failure window where a crash or broker outage drops events permanently.

Options: 

A) Persist immutable `outbox_events` rows inside the same PostgreSQL transaction as the payment/wallet mutation, storing Stripe-shaped event metadata (`id` as `evt_`, `merchant_id`, `livemode`, `event_type`, `aggregate_type`, `aggregate_id`, JSONB `payload`), delivery state (`status`, `attempts`, `next_attempt_at`, `locked_until`, `last_error`), and timestamps, dispatched via `FOR UPDATE SKIP LOCKED`. 

B) Push webhook jobs directly to Redis after `DB::commit()` with no durable database outbox table.

Decision: Option A — create a PostgreSQL `outbox_events` table written inside the same `DB::transaction()` as state/balance mutations, storing `evt_` event ID, `merchant_id`, `livemode`, `event_type`, `aggregate_type`, `aggregate_id`, immutable JSONB `payload` (`id`, `object`, `type`, `created`, `livemode`, `data.object`), `status` (`pending`, `processing`, `delivered`, `failed`), `attempts`, `next_attempt_at`, `locked_until`, `last_error`, `created_at`, and `delivered_at`, polled with `FOR UPDATE SKIP LOCKED`.

Why: Writing the outbox row in the same database transaction guarantees atomic durability (no lost events on crash or Redis failure), storing the immutable `evt_` payload preserves exact retry semantics, and `FOR UPDATE SKIP LOCKED` enables safe concurrent worker polling without lock contention.

Evidence: [verified] Transactional outbox writes event records in the same database transaction as business state changes to eliminate dual-write data loss (https://microservices.io/patterns/data/transactional-outbox.html; https://brandur.org/idempotency-keys); [verified] PostgreSQL `SELECT ... FOR UPDATE SKIP LOCKED` allows concurrent workers to claim distinct pending queue/outbox rows without blocking each other (https://www.postgresql.org/docs/current/sql-select.html#SQL-FOR-UPDATE-SHARE).

Consequences: Requires an `outbox_events` migration with composite index `(status, next_attempt_at)`, a periodic dispatcher/worker command, and separation between immutable `evt_` payloads and outbound delivery attempts (`D-007`).

## D-009: Routing health signals and circuit breaker rules

Status: accepted

Context: PayMesh routes payments across Paystack and Flutterwave, and a degraded provider can cause cascading timeouts, worker exhaustion, or slow checkouts if traffic keeps hitting it.

Options: 

A) Maintain separate three-state circuit breakers (`CLOSED`, `OPEN`, `HALF-OPEN`) keyed by `(provider, operation, livemode)` (e.g., `paystack:charge:live`, `flutterwave:charge:live`), tripping on transport timeouts, `5xx`, sustained `429`s, and tail-latency breaches over a minimum sample window while ignoring `4xx` validation errors and card declines. 

B) Use one global breaker across providers or trip breakers on issuer declines and validation failures.

Decision: Option A — scope circuit breakers per `(provider, operation, livemode)` with `CLOSED` -> `OPEN` -> `HALF-OPEN` transitions driven by transport timeouts, `5xx`, rate-limit spikes, and latency thresholds, excluding `4xx` client errors and issuer declines.

Why: Isolating provider/operation/mode prevents one rail's outage from taking down healthy traffic, and excluding declines/validation errors stops false outages.

Evidence: [verified] Martin Fowler's circuit breaker pattern models `Closed`, `Open`, and `Half-Open` states to fail fast on faults and probe recovery (https://martinfowler.com/bliki/CircuitBreaker.html).

Consequences: Requires a shared breaker-state store (Redis/DB) with atomic updates across workers, bounded `HALF-OPEN` probe concurrency, and operational override/reset hooks.

## D-010: Failover safety (no double charge)

Status: accepted

Context: When Paystack times out on an in-flight charge, the outcome is ambiguous—the customer may already have been debited before the HTTP client gave up.

Options: 

A) Never retry the same timed-out `PaymentAttempt` onto Flutterwave; fence the attempt in `PROCESSING`/verifying, reconcile via status check and webhooks, and only route a new attempt to Flutterwave when Paystack's breaker is already `OPEN` pre-submission or Paystack explicitly confirms no charge occurred (never failing over on issuer declines). 

B) Immediately retry the same charge on Flutterwave after any Paystack timeout or decline.

Decision: Option A — prohibit blind failover retries on ambiguous timeouts; require `PROCESSING` fencing plus `verify()`/webhook reconciliation, and restrict Flutterwave failover to pre-flight `OPEN`-breaker routing or confirmed uncharged failures.

Why: Retrying an ambiguous timeout across rails risks duplicate debits, while rerouting issuer declines wastes auth limits and triggers network fees.

Evidence: [verified] Martin Fowler's circuit breaker guards external calls against cascading failures without prescribing blind duplicate execution (https://martinfowler.com/bliki/CircuitBreaker.html); [verified] Paystack requires server-side `verify()` inspection of `data.status` before granting value or treating an attempt as settled (https://paystack.com/docs/payments/verify-payments/).

Consequences: Smart routing must consult breaker state before creating an attempt, reconciler jobs must resolve stuck `PROCESSING` rows, and tests must cover timeout-no-failover and decline-no-reroute scenarios.

## D-011: Fraud-link contract and fail open or closed

Status: proposed

Context: PayMesh integrates an external fraud-risk service (`money-mule-detector`, still finalizing ML thresholds) to score payments and payouts without coupling core payment state machines to model internals.

Options: 

A) Use a versioned JSON risk contract (`allow`, `step_up`, `hold`, `risk_level`, `score`, `reason_codes`, `model_version`) with a tight timeout budget and explicit per-`livemode` fallback (fail-closed on withdrawals/high-risk live flows; optional fail-open only on explicitly flagged low-risk/test paths). 

B) Hardcode ML feature queries in Laravel and fail-open unconditionally on timeouts.

Decision: Option A — decouple PayMesh behind a versioned fraud-link contract with bounded timeouts and fail-closed default on withdrawals/high-risk `livemode` mutations until `money-mule-detector` lock-in completes.

Why: Prevents checkout stalls during detector degradation, keeps money-mule signals auditable, and avoids silent high-risk payouts when risk scoring is unavailable.

Evidence: [verified] Stripe Radar models risk evaluations with explicit outcomes/risk levels (including unknown/unavailable evaluation states) and action rules (`allow`, `review`/step-up, `block`) (https://docs.stripe.com/radar/transaction-risk-prevention); [opinion] PayMesh `money-mule-detector` contract pending `W2-T5` / `v0.2.0`.

Consequences: Add a `FraudEvaluatorPort` abstraction, record `risk_level` and `model_version` on payment/withdrawal audit trails, and backfill final score thresholds after `money-mule-detector` ships.

## D-012: ID prefixes, error shape, pagination, versioning

Status: accepted

Context: PayMesh needs a consistent, unambiguous API contract across resources, errors, list endpoints, and versioned routes so merchants and integrations do not guess shapes or leak internals.

Options: 

A) Use Stripe-style prefixed IDs (`pay_`, `plk_`, `wd_`, `key_`, `mer_`, `evt_`), `snake_case` JSON with `id`/`object`/`created`/`livemode`, a single `{ error: { type, code, message, param } }` envelope, mutually exclusive cursor pagination (`limit`, `starting_after`, `ending_before` with `{ object: "list", data: [], has_more }`), and `/v1` additive-only versioning with `X-Request-Id`. 

B) Use unprefixed numeric IDs, offset pagination, ad-hoc error payloads per controller, and unversioned routes.

Decision: Option A — standardize on `/v1` additive-only versioning, prefixed IDs, `snake_case` JSON, the canonical error envelope (`type`, `code`, `message`, `param`), mutually exclusive cursor pagination (`starting_after` / `ending_before`, `limit` 1–100), and `X-Request-Id` on responses.

Why: Prefixed IDs prevent cross-resource confusion, cursor pagination avoids drift/duplicates under live writes, and a single error/request-ID contract simplifies merchant debugging and observability.

Evidence: [verified] Stripe API list endpoints use mutually exclusive `limit` (1–100), `starting_after`, and `ending_before` cursors in reverse chronological order with `data` and `has_more` (https://docs.stripe.com/api/pagination); [verified] Stripe errors map HTTP status classes to typed error envelopes (`type`, `code`, `message`, `param`) (https://docs.stripe.com/api/errors).

Consequences: Laravel API Resources, Form Requests, exception handlers, and cursor query builders must enforce the envelope and ordering rules consistently across `/v1`.

## D-013: API key format, test and live separation

Status: accepted

Context: Merchants authenticate server-to-server requests with API keys that can move funds if leaked, over-scoped, mixed across environments, or rotated without downtime.

Options: 

A) Issue mode-explicit server keys (for example `sk_test_` / `sk_live_` for full/merchant secret keys and `rk_test_` / `rk_live_` for restricted keys, paired with `key_` record IDs), reveal plaintext once, store only a cryptographic hash plus lookup prefix/last-4, enforce least-privilege scopes and optional IP allowlists, support grace-period rotation with instant revocation on compromise, and enforce strict test/live isolation. 

B) Store plaintext or reversible keys, allow one key across test and live modes, and rotate only by immediate cutover with no scopes or IP controls.

Decision: Option A — enforce strict test/live isolation, one-time reveal, hash-at-rest storage with non-secret lookup prefix/last-4, least-privilege scopes, optional per-key IP allowlists (verified through trusted proxy config), timed overlap/grace-period rotation, and immediate revocation on compromise.

Why: Scopes and optional IP restrictions shrink blast radius if a key leaks, overlap rotation prevents deploy-time outages, and instant revocation plus audit logs contain active compromise.

Evidence: [verified] Stripe separates sandbox and live keys, recommends restricted API keys (RAKs) for least-privilege access, supports optional IP restrictions, and documents key rotation with a temporary expiration window plus immediate deletion on compromise (https://docs.stripe.com/keys; https://docs.stripe.com/keys/restricted-api-keys; https://docs.stripe.com/keys-best-practices; https://support.stripe.com/questions/protecting-against-compromised-api-keys).

Consequences: Auth middleware must verify key hash, mode match (`livemode`), `expires_at` / `revoked_at`, required route scopes, and optional IP allowlists, while recording usage audit metadata and never logging raw secrets.

## D-015: `Payment` vs. `PaymentAttempt` separation & provider reference mapping

Status: accepted

Context: A single merchant payment may involve multiple execution attempts across Paystack and Flutterwave (due to smart routing, retries, or failover), and each provider assigns its own transaction reference and status lifecycle.

Options: 

A) Model `payments` (merchant intent, total amount, currency, canonical state, customer/metadata) separately from `payment_attempts` (one row per provider call with `provider`, `attempt_number`, `provider_reference`, `provider_transaction_id`, attempt status, failure code/reason, and raw response metadata), enforcing at most one active attempt per payment. 

B) Store a single `provider` and `provider_reference` column directly on the `payments` table and overwrite it on retries or failover.

Decision: Option A — separate `payments` (merchant-facing `pay_` intent and canonical state) from `payment_attempts` (provider-specific execution records with unique `(provider, provider_reference)` and a PostgreSQL partial unique index allowing at most one active attempt per `payment_id`).

Why: Overwriting provider references on `payments` destroys audit history, breaks late webhook attribution for earlier attempts, and forces illegal state regressions during failover; separating attempts mirrors Stripe's PaymentIntent-vs-Charge model and guarantees unambiguous webhook/verify routing.

Evidence: [verified] Stripe separates the overarching `PaymentIntent` lifecycle from individual underlying `Charge` execution attempts so retries and payment failures preserve attempt history without resetting the parent intent (https://docs.stripe.com/payments/payment-intents; https://docs.stripe.com/api/payment_intents/object); [verified] PostgreSQL partial unique indexes (`CREATE UNIQUE INDEX ... WHERE status IN (...)`) enforce single-active-child invariants at the database level (https://www.postgresql.org/docs/current/indexes-partial.html).

Consequences: Inbound webhooks and `verify()` calls resolve the `PaymentAttempt` first via `(provider, provider_reference)` and then transition both the attempt and parent `Payment` under a row lock; smart routing (`D-010`) cannot spawn a second attempt while an active or succeeded attempt exists, and failover is blocked while an attempt remains `PROCESSING` awaiting `verify()` or webhook reconciliation.


## D-016: `PaymentProvider` contract & capability/status normalization

Status: accepted

Context: PayMesh integrates both Paystack and Flutterwave, which differ in API paths, status strings, webhook signing schemes (Paystack `Paystack-Signature` HMAC-SHA512 over `<t>.<raw_body>` with ±300s tolerance vs. Flutterwave v4 `flutterwave-signature` base64 HMAC-SHA256 over raw body or v3 `verif-hash`), and payout payloads.

Options: 

A) Define a single `PaymentProvider` interface (`initialize`, `verify`, `parseWebhook`, `payout`) returning a normalized `ProviderResult` DTO with canonical `D-004` states, failure class (`retryable`, `decline`, `ambiguous`, `terminal`), integer minor-unit amount, currency, and provider reference—isolating all raw provider quirks inside adapters. 

B) Let controllers and services branch on provider-specific status strings, headers, and response shapes directly.

Decision: Option A — enforce `PaymentProvider` as the sole boundary for Paystack and Flutterwave adapters, normalizing statuses to `D-004` (`INITIALIZED`, `PROCESSING`, `SUCCESS`, `FAILED`, `EXPIRED`/`CANCELLED`) case-insensitively and always requiring server-side `verify()` confirmation of `amount`, `currency`, and reference before transitioning to `SUCCESS`.

Why: Core payment orchestration, routing (`D-009`/`D-010`), and reconciliation remain decoupled from provider API versions and status drift, while preventing bugs such as mistaking Paystack's top-level HTTP `status` for `data.status` or mixing Flutterwave v3/v4 webhook verification schemes.

Evidence: [verified] Paystack verify returns transaction state in `data.status` (distinct from top-level `status`) and signs webhooks via `Paystack-Signature` HMAC-SHA512 with a 300s window (https://paystack.com/docs/payments/verify-payments/; https://paystack.com/docs/payments/webhooks/); [verified] Flutterwave requires server-side verification after webhooks and uses `flutterwave-signature` (base64 HMAC-SHA256 on v4) or `verif-hash` (v3) (https://developer.flutterwave.com/v4/docs/webhooks; https://hookdeck.com/webhooks/platforms/guide-to-flutterwave-webhooks-features-and-best-practices).

Consequences: Each adapter must implement `verifyWebhookSignature` over exact raw bytes, map statuses strictly to `D-004` without regressing terminal `SUCCESS` on post-settlement reversals, and pass contract tests covering both Paystack and Flutterwave (pinning the active Flutterwave API version before implementation).


## D-014: Shape of `LedgerPort` and `ReconciliationPort`
Status: open
Context:
Options: A) ... B) ...
Decision:
Why:
Evidence:
Consequences:

## D-017: Outbound webhook SSRF protection & egress policy
Status: open
Context:
Options: A) ... B) ...
Decision:
Why:
Evidence:
Consequences: