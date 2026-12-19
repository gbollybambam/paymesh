# Notes: day 1

Goal: Money core. RQ1 to RQ4.
Questions: RQ1 idempotency, RQ2 webhooks, RQ3 states and verification, RQ4 locking

Tags: `[verified]` (add source and section), `[unverified]`, `[opinion]`.

## Notes

### Mental model shift: building the engine vs. calling an API
- Most payment docs teach merchants how to *consume* a gateway; building PayMesh means engineering the internal invariants that survive network timeouts, duplicate callbacks, crashed workers, and concurrent wallet mutations `[opinion]`.
- The unifying rule across all four research questions: **never split an ACID state transition from an external side effect without a durable state/outbox boundary in between**, and **never let an untrusted or unverified external signal mutate money directly** `[opinion]`.

### RQ1 — Idempotency is a state machine in Postgres, not a Redis cache
- Idempotency keys are not two states (`seen` / `unseen`)—they are **three states**: `absent`, `in_progress` (in-flight), and `completed` `[verified]` (Brandur, *Implementing Stripe-like Idempotency Keys in Postgres*, "Atomic phase implementation").
- Claiming the key **atomically up front** (`INSERT ... ON CONFLICT DO NOTHING` scoped by `(merchant_id, livemode, method, path, key)`) before executing side effects prevents two concurrent retries from racing past an existence check `[verified]` (Brandur, *Implementing Stripe-like Idempotency Keys in Postgres*, "Idempotency key upsert").
- Storing idempotency keys in Redis while committing business state in PostgreSQL creates a dual-write crash window; keeping `idempotency_keys` in PostgreSQL allows atomic claiming and keeps business records (`payments`, `payment_attempts`, wallet rows) permanently decoupled from the 24-hour key retention window `[verified]` (Stripe Docs, *Idempotent requests* — 24h minimum key retention; Brandur, *Implementing Stripe-like Idempotency Keys in Postgres*, "The idempotency key relation").
- Reusing an `Idempotency-Key` with different request parameters must fail fast (`idempotency_error`) by comparing a `SHA-256` digest of canonicalized parameters (sorted keys, normalized structure) rather than raw JSON bytes, avoiding false mismatches from harmless key ordering `[verified]` (Stripe Docs, *Idempotent requests*; Brandur, *Implementing Stripe-like Idempotency Keys in Postgres*, "Initial bookkeeping").
- When an external provider call happens mid-request, database transactions cannot span the network hop; splitting local DB commits into atomic phases around external calls—plus a lease/reaper on stale `in_progress` keys—prevents both permanent lockouts and double charges `[verified]` (Brandur, *Implementing Stripe-like Idempotency Keys in Postgres*, "Foreign state mutations" & "Atomic phases").

### RQ2 — Webhooks: raw bytes, replay windows, and transactional outbox
- Signature verification must run against the **exact raw request bytes** before JSON decoding/re-serialization and use constant-time comparison (`hash_equals`), signing `<timestamp>.<raw_body>` so captured payloads expire outside a 300-second tolerance window `[verified]` (Stripe Docs, *Webhooks* — "Verify webhook signatures"; Paystack Docs, *Webhooks* — "Signature validation").
- Paystack's current signature header is `Paystack-Signature` (`t=<unix>,v1=<key_id>:<hmac_sha512>` keyed with a `whsec_...` signing secret), while timestamp-less `X-Paystack-Signature` is deprecated and should only be kept as a temporary fallback if an account mode has not yet activated a signing secret `[verified]` (Paystack Docs, *Webhooks* — "Signature validation").
- Webhook delivery is **at-least-once**, never ordered: receivers must deduplicate by unique event ID (`(provider, provider_event_id)` inbound; `evt_...` outbound) and rely on state machines/version checks rather than arrival order `[verified]` (Stripe Docs, *Webhooks* — "Handle duplicate events"; Paystack Docs, *Webhooks* — retry schedule).
- Outbound webhooks must be staged in a **transactional outbox** (`outbox_events`) inside the same PostgreSQL transaction as the payment/wallet mutation and claimed by workers with `FOR UPDATE SKIP LOCKED`, eliminating dual-write event loss if Redis or a worker blips right after `DB::commit()` `[verified]` (PostgreSQL Docs, *SELECT — The Locking Clause*; Brandur, *Implementing Stripe-like Idempotency Keys in Postgres*, "Background jobs and staging").

### RQ3 — Never trust a redirect or webhook alone
- Browser redirects (`callback_url`) can be spoofed, dropped, or closed early, and webhooks are asynchronous notifications—neither is sufficient proof on its own to credit a merchant wallet `[verified]` (Paystack Docs, *Verify a payment* — "Verify a payment" & "Check the amount").
- Authoritative fulfillment requires server-side verification (`GET /transaction/verify/:reference`) checking `data.status === "success"`, `data.amount === expected_amount` (in minor units), and `data.currency === expected_currency` under a DB lock before granting value `[verified]` (Paystack Docs, *Verify a payment* — "Transaction statuses" & "Check the amount").
- Modeling **`Payment`** (merchant-facing `pay_` intent) separately from **`PaymentAttempt`** (provider-specific call with `(provider, provider_reference)`) keeps the parent `Payment` state machine strictly one-way (`INITIALIZED -> PENDING -> PROCESSING -> {SUCCESS, FAILED}` plus `CANCELLED`/`EXPIRED` from pre-processing states), preventing illegal regressions (`FAILED -> PROCESSING`) when failover retries a second provider `[verified]` (Stripe Docs, *PaymentIntents*; Paystack Docs, *Verify a payment*).

### RQ4 — Pessimistic row locks + deterministic lock ordering over blind retries
- Pessimistic row locks (`SELECT ... FOR UPDATE` via `lockForUpdate()`) fit hot wallet balance updates and payment state transitions better than optimistic locking because concurrent writers serialize cleanly on the locked row instead of causing high retry churn under contention `[verified]` (PostgreSQL Docs, *Explicit Locking* — "Row-level locks").
- Holding row locks across external HTTP calls (provider APIs, fraud scoring, merchant webhooks) starves database connection pools and invites lock timeouts; all external I/O must execute outside locked transactions `[opinion]`.
- Deadlocks (`SQLSTATE 40P01`) arise from circular lock acquisition (Tx1 locks Row A then waits for Row B; Tx2 locks Row B then waits for Row A); acquiring multi-row locks in a strict deterministic order (ascending primary key `id`) breaks circular wait `[verified]` (PostgreSQL Docs, *Explicit Locking* — "Deadlocks").

## What I Still Don't Understand / Open Questions
- **Stale `in_progress` idempotency recovery vs. active failover:** If a worker dies right after dispatching a charge to Paystack (leaving the idempotency key `in_progress` and the `PaymentAttempt` `PROCESSING`), what exact lease timeout triggers recovery, and how should the recovery worker call `verify()` before deciding whether to complete or fail the attempt (`D-001`, `D-010`)?
- **Canonical JSON edge cases for payload fingerprinting:** How should empty arrays vs. empty objects (`[]` vs. `{}`), `null` fields, and numeric types be normalized in PHP before `SHA-256` hashing so harmless client serialization quirks don't trigger false `idempotency_error`s (`D-002`)?
- **Lock timeout and deadlock/serialization retry budget in Laravel:** What PostgreSQL `lock_timeout` (e.g., `2s`–`5s`) and application retry backoff should wrap `DB::transaction()` so transient contention degrades gracefully into a `409`/`503` instead of piling up PHP-FPM workers (`D-003`)?
- **Missing webhook + abandoned checkout reconciliation cadence:** When a customer closes checkout without paying (`abandoned` on Paystack), how aggressively should a background verifier poll `PENDING` vs. `PROCESSING` attempts before transitioning an attempt to `EXPIRED` or `FAILED` without prematurely expiring a slow bank transfer (`D-004`)?=====