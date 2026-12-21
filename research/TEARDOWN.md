# Teardown

Tags: `[verified]` (add source), `[unverified]`, `[opinion]`.

## Stripe (what it does well, what it leaves out)
- **Does well `[verified]`:** Clear `PaymentIntent` vs. `Charge` separation, strict idempotency key retention (24h+) with payload mismatch errors, typed error envelopes, cursor pagination, raw-body timestamped webhook signatures (`Stripe-Signature`), and scoped restricted API keys with rotation (https://docs.stripe.com/api/idempotent_requests; https://docs.stripe.com/webhooks; https://docs.stripe.com/keys).
- **Leaves out (for our v1 scope) `[opinion]`:** Single-rail abstraction—PayMesh specifically focuses on multi-provider routing across Paystack and Flutterwave, explicit failure-mode transparency, and pluggable fraud-link hooks tailored to African payment rails.

## Paystack
- **Strengths `[verified]`:** Clean integer minor-unit amounts (`kobo`), explicit server-side `verify()` endpoint returning `data.status`, and v2 timestamped HMAC-SHA512 webhook signing (`Paystack-Signature`) (https://paystack.com/docs/payments/verify-payments/; https://paystack.com/docs/v2/developer-tools/integration/webhooks).
- **Gaps to design around `[opinion]`:** Does not replace our own internal state machine, `PaymentAttempt` tracking, or cross-provider routing/failover logic.

## Flutterwave
- **Strengths `[unverified]`:** Provides an alternative Nigerian/African payment rail behind PayMesh's `PaymentProviderPort` for redundancy when Paystack's circuit breaker is `OPEN` pre-submission.
- **Gaps to design around `[opinion]`:** Payload, webhook signature, and status semantics differ from Paystack and must be normalized strictly at the adapter boundary (`D-016`).

## Old PayMesh audit
Mark each area: keep, rewrite, or drop. Add the reason and the weakness.

| Area | What I built | Verdict | Why / weakness |
|---|---|---|---|
| Provider adapters and factory (Paystack, Flutterwave) | Not reused (clean-slate) | rewrite | Rebuild fresh behind `PaymentProviderPort` (`D-016`) and `PaymentAttempt` (`D-015`) with no cross-provider assumptions `[opinion]`. |
| Idempotency key and payload fingerprint | Not reused (clean-slate) | rewrite | Rebuild from first principles using PostgreSQL atomic claim, canonical SHA-256 fingerprint, and stale-lease recovery (`D-001`, `D-002`) `[opinion]`. |
| Row-locked ledger with balance snapshots | Not reused (clean-slate) | rewrite | Rebuild wallet mutations using `DB::transaction()`, `lockForUpdate()`, deterministic lock ordering, and integer minor units (`D-003`, `D-005`); keep `LedgerPort` boundary (`D-014`) `[opinion]`. |
| Inbound and outbound HMAC webhooks | Not reused (clean-slate) | rewrite | Rebuild with raw-byte verification, 300s replay window, `(provider, provider_event_id)` dedup, transactional outbox, and `PayMesh-Signature` backoff (`D-006`–`D-008`) `[opinion]`. |
| SSRF-safe webhook URLs | Not reused (clean-slate) | rewrite | Rebuild with IPv4/IPv6 private-range blocking, pinned DNS/SNI resolution, and disabled redirects (`D-017`) `[opinion]`. |
| Hashed API keys with scopes | Not reused (clean-slate) | rewrite | Rebuild with `sk_`/`rk_` test/live separation, one-time reveal, least-privilege scopes, optional IP allowlists, grace-period rotation, and instant revocation (`D-013`) `[opinion]`. |
| Team role-based access | Not reused (clean-slate) | rewrite | In v1 scope; rebuild cleanly with explicit role/permission checks, `livemode` scoping, and audit logging `[opinion]`. |
| Admin backoffice | Not reused (clean-slate) | rewrite | In v1 scope; rebuild cleanly with scoped operator auth, read/action audit trails, and no raw secret exposure `[opinion]`. |
| B2B withdrawals with verification token | Not reused (clean-slate) | rewrite | In v1 scope; rebuild cleanly with idempotency, row locks, single-use/expiring verification tokens, and outbox/state guards `[opinion]`. |
| Tests | Not reused (clean-slate) | rewrite | Write fresh Pest feature/concurrency tests directly against `RISKS.md` proving tests (replays, locks, SSRF, timeouts, mode bleed) `[opinion]`. |
| Docs and commit history | Not reused (clean-slate) | rewrite | Maintain clean trunk-based Conventional Commits, accepted ADRs (`research/DECISIONS.md`), and locked agent rules from day one `[opinion]`. |

## What PayMesh does differently
1. **Correct under failure:** Every mutating write uses DB-backed idempotency + canonical fingerprinting, deterministic row locking, guarded state transitions, transactional outbox events, and `PROCESSING` reconciliation so crashes, retries, and webhooks never double-charge or drop events.
2. **Smart routing:** Separates `Payment` from `PaymentAttempt` with per-`(provider, operation, livemode)` circuit breakers for Paystack and Flutterwave—blocking blind failover on ambiguous timeouts and routing to Flutterwave only when safe.
3. **Fraud-aware:** Leaves a clean, explicit fraud-link contract (`D-011`) with bounded timeouts and clear fail-open/fail-closed policy per `livemode` so risk scoring integrates without destabilizing checkout.