# Targets (locked before any load or correctness benchmark)

Fill this on Day 3. Commit it before running any benchmark or load test. Do not edit it after.
Status: LOCKED (Day 3 baseline). Numbers marked (PRD) come from the original PRD. Confirm or change them.

## Correctness
- Duplicate wallet credits: 0 (PRD)
- Wrong balances after N parallel requests on one wallet: 0. N = 20 (concurrent Pest/HTTP workers against row-locked PostgreSQL)
- Idempotency: same key and payload replays; same key and different payload rejected: 100% of test cases
- Invalid state transitions accepted: 0

## Performance
- API response time excluding provider latency: under 500 ms (PRD)
- p95 under 250 ms at 50 requests per second, on local Docker Compose (Laravel + PostgreSQL + Redis on HP@GBOLLY / Windows laptop, mocked provider latency)
- Webhook delivery: 99.9 % within 5 minutes (PRD says 99.9%, confirm — applies to healthy merchant endpoints; retryable outages follow D-007 backoff)

## Resilience
- Provider down: payment stays safe, failover within 2 seconds (pre-flight circuit-open routing to Flutterwave; zero blind failover on ambiguous Paystack timeouts per D-010)
- Fraud detector down: behavior = fail-closed (`hold` / `step_up`) on withdrawals and high-risk `livemode` flows; configurable fail-open (`risk_level: "unknown"`) only on explicitly approved low-risk/test paths (decided in D-011)

## How I will measure
- Tool: Pest feature/concurrency tests for correctness; k6 against local Docker stack for p95/RPS
- Environment: Local Docker Compose (PHP-FPM/Laravel, PostgreSQL, Redis) with deterministic stub/wiremock adapters for Paystack and Flutterwave (no live external billing during benchmarks)
- Data size: 1,000 seeded merchants, 10,000 wallets/payments, and 50,000 outbox/ledger rows for baseline runs