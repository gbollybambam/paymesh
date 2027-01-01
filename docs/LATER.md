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

- [security] Per-key API IP allowlists. Why not now: T6 enforces key mode and scopes first; future enforcement must trust only configured proxy CIDRs and never accept arbitrary forwarded client-IP headers. (2027-01-01)
- [policy] Add KYC/approval gating as a live-key creation policy hook. Why not now: T6 permits merchant owners to create live keys immediately; later policy can gate that ability without changing key storage or auth. (2027-01-01)
- [security] PostgreSQL row-level security for merchant-owned tables. Why not now: T5 uses explicit application scopes first; any later RLS must use `FORCE ROW LEVEL SECURITY`, pair `USING` with `WITH CHECK`, account for table owners and `BYPASSRLS` roles, and set tenant context with transaction-scoped `SET LOCAL` so pooled connections cannot bleed tenant state. (2026-12-29)
- [providers] Additional provider adapters (e.g., Monnify, Squad, Stripe) behind `PaymentProviderPort`. Why not now: Paystack and Flutterwave validate the port contract and routing logic for v1. (2026-12-14)
- [webhooks] Merchant webhook event subscriptions and dashboard manual replay. Why not now: outbox + automatic retries cover v1 delivery guarantees. (2026-12-14)