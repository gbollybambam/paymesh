# Teardown

Tags: `[verified]` (add source), `[unverified]`, `[opinion]`.

## Stripe (what it does well, what it leaves out)
-

## Paystack
-

## Flutterwave
-

## Old PayMesh audit
Mark each area: keep, rewrite, or drop. Add the reason and the weakness.

| Area | What I built | Verdict | Why / weakness |
|---|---|---|---|
| Provider adapters and factory (Paystack, Flutterwave) | | | |
| Idempotency key and payload fingerprint | | | |
| Row-locked ledger with balance snapshots | | | |
| Inbound and outbound HMAC webhooks | | | |
| SSRF-safe webhook URLs | | | |
| Hashed API keys with scopes | | | |
| Team role-based access | | | |
| Admin backoffice | | | |
| B2B withdrawals with verification token | | | |
| Tests | | | |
| Docs and commit history | | | |

## What PayMesh does differently
1. Correct under failure:
2. Smart routing:
3. Fraud-aware: