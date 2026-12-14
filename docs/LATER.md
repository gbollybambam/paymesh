# Later

Anything good that is not needed now goes here. It never blocks a merge.
Format: `- [area] idea. Why not now. (date)`

## Planned doors (empty ports now)
- [ledger] Double-entry ledger behind `LedgerPort`. Plug an external ledger first, build our own later. Why not now: complex, balance updates are enough for v1.
- [reconciliation] Reconciliation behind `ReconciliationPort`. Compare our records with provider records. Why not now: out of scope for v1.

## From the original PRD (V2 and V3)
- [payments] Refunds, with reversal entries
- [payments] Recurring payments and saved payment methods
- [payments] Multiple currencies and FX
- [payments] Split payments and marketplace sub-accounts
- [security] 2FA for merchants
- [ops] Disputes and chargebacks

## Ideas found during work
- [providers] Additional provider adapters (e.g., Monnify, Squad, Stripe) behind `PaymentProviderPort`. Why not now: Paystack and Flutterwave validate the port contract and routing logic for v1. (2026-12-14)
- [webhooks] Merchant webhook event subscriptions and dashboard manual replay. Why not now: outbox + automatic retries cover v1 delivery guarantees. (2026-12-14)