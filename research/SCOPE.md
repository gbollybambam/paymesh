# Scope

## Build
- Merchant auth, teams, and role-based access
- API keys, test and live
- Payment API, payment state machine, idempotency, independent verification
- Pluggable `PaymentProviderPort` with Paystack and Flutterwave adapters (extensible to additional providers)
- Wallet with row locks, plus one transaction row per balance change
- Signed webhooks in and out, queues, outbox, retries, SSRF protection
- Payment links and hosted checkout
- Withdrawals with reserved funds
- Smart routing with failover
- Fraud link to the Money Mule Ring Detector
- Admin console and audit logs
- Frontend (dashboard, admin, checkout), using the old designs as reference
- Docker, tests, docs, live demo

## Doors only (empty ports, no build)
- `LedgerPort` (double-entry ledger later)
- `ReconciliationPort`

## Skip for now (see docs/LATER.md)
Refunds, recurring payments, multi-currency, split payments, 2FA, disputes.

## Proof I will show
- Concurrency test: parallel requests on one wallet, exact balance
- Idempotency tests: replay, mismatch, parallel same key
- Webhook replay & signature test: duplicate/tampered webhooks never double-credit
- State machine guard test: illegal state transitions (e.g., `FAILED` to `SUCCESS`) are rejected
- Failover test: provider down, payment still safe without double charging
- Benchmark table (targets in `TARGETS.md`)

## The one-sentence pitch (write on Day 3)