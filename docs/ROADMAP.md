# Roadmap (about 13 weeks)

| Week | Work |
|---|---|
| 0.5 | Research and vision doc (`research/`) |
| 1 | Auth, teams, role-based access, API keys (test and live). Add Docker Compose and CI. |
| 2 | Pluggable `PaymentProviderPort`, Paystack and Flutterwave adapters, `Payment` vs. `PaymentAttempt` model, payment states, idempotency |
| 3 | Wallet, row locks, transaction rows, transaction history |
| 4 | Webhooks in and out, queues, outbox, retries, SSRF protection |
| 5 | Payment links and hosted checkout |
| 6 | Withdrawals |
| 7 | Smart routing and failover |
| 8 | Fraud-scoring service link |
| 9 | Admin console and audit logs |
| 10-11 | Dashboard and admin frontend |
| 12 | Load tests, benchmarks, observability. `research/TARGETS.md` must be committed before this week. |
| 13 | README, diagrams, demo video, deploy |

## Share early
- End of week 6: payments, wallet, webhooks, and withdrawals work through the API.
- End of week 9: backend complete.

## If behind, cut in this order
1. Admin console
2. Withdrawals polish
3. Fraud-scoring link, as a stub
4. Frontend pages (keep checkout and dashboard first)

Never cut tests or docs.

## Not in this plan
Double-entry ledger, reconciliation, refunds. See `LATER.md`.