# Notes: day 3

Goal: Providers, fraud link, decisions. RQ10, RQ11, then write-up.
Questions: RQ10 provider facts, RQ11 fraud contract, then DECISIONS, RISKS, TARGETS, MEMO

Tags: `[verified]` (add source and section), `[unverified]`, `[opinion]`.

## Notes
- **RQ10 — Provider facts & normalization (`D-016`):**
  - Active rails are **Paystack** and **Flutterwave** (Cray replaced).
  - **Paystack:** Server-side verify (`GET /transaction/verify/:reference`) requires checking `data.status`, `data.amount`, and `data.currency` rather than top-level `status`; transaction statuses include `abandoned`, `failed`, `ongoing`, `pending`, `processing`, `queued`, `reversed`, and `success` `[verified]` (Paystack docs, Verify Payments — `https://paystack.com/docs/payments/verify-payments/`). Webhooks sign `<t>.<raw_body>` via `Paystack-Signature` (`HMAC-SHA512` with `whsec_...` secret, 300s replay window, constant-time compare, `200 OK` ack) `[verified]` (Paystack docs, Webhooks — `https://paystack.com/docs/payments/webhooks/`).
  - **Flutterwave:** Uses dynamic webhook IPs (do not rely on webhook IP allowlisting); webhooks require `200 OK` within 60s (retries 3x at 30-minute intervals when enabled) and server-side verification of `status`, `amount`, `currency`, and `tx_ref` before granting value `[verified]` (Flutterwave docs, Webhooks — `https://developer.flutterwave.com/docs/webhooks`). Exact API version (`v3` vs `v4`) and signature header handling (`verif-hash` vs `flutterwave-signature`) are pinned per adapter contract tests `[unverified]`.
  - **Canonical mapping (`D-004`, `D-016`):** Both adapters normalize provider statuses into `INITIALIZED`, `PROCESSING`, `SUCCESS`, `FAILED`, `EXPIRED`/`CANCELLED` at the adapter boundary; post-settlement reversals do not regress terminal `SUCCESS` `[opinion]`.
- **RQ11 — Fraud-link contract (`D-011`):**
  - Decouples PayMesh from the in-progress `money-mule-detector` service behind a versioned JSON risk contract (`schema_version`, `request_id`, `payment_id`, `merchant_id`, `livemode`, `amount_minor`, `currency`, `channel`, hashed identifiers) returning `decision` (`allow` | `step_up` | `hold`), `risk_level`, `score`, `reason_codes`, and `model_version` `[opinion]`.
  - Gateway actions: `allow` → proceed to routing; `step_up` → require extra verification/challenge; `hold` → block execution/payout and never fail over across rails `[opinion]`.
  - Outage policy: hard timeout budget (250–500 ms synchronous checkout target) with **fail-closed** default on withdrawals/high-risk `livemode` paths and optional fail-open only on explicitly approved low-risk/test paths `[opinion]`.
- **Day 3 write-up & ADR status:**
  - `D-016` is drafted/accepted from RQ10; `D-011` is drafted/proposed pending `money-mule-detector` threshold lock-in (`W2-T5` / `v0.2.0`); `D-014` (`LedgerPort` / `ReconciliationPort`) and `D-017` (SSRF egress) remain queued to close alongside `RISKS.md`, targets, and the Day 3 memo `[opinion]`.

## What I Still Don't Understand / Open Questions
- Exact Flutterwave API version (`v3` vs `v4`) and signature verification details to pin in contract tests for `D-016`.
- Exact Paystack transfer/payout status mapping and whether `abandoned` always maps to `EXPIRED` vs `CANCELLED`.
- Final `score` thresholds and `reason_codes` taxonomy from `money-mule-detector` after its sealed evaluation.
- Finalizing `D-011` (fail-open/closed overrides), `D-014` (port shapes), and `D-017` (SSRF pinning) in `DECISIONS.md` and `RISKS.md`.