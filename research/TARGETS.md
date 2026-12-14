# Targets (locked before any load or correctness benchmark)

Fill this on Day 3. Commit it before running any benchmark or load test. Do not edit it after.
Status: DRAFT. Numbers marked (PRD) come from the original PRD. Confirm or change them.

## Correctness
- Duplicate wallet credits: 0 (PRD)
- Wrong balances after N parallel requests on one wallet: 0. N = ___
- Idempotency: same key and payload replays; same key and different payload rejected: 100% of test cases
- Invalid state transitions accepted: 0

## Performance
- API response time excluding provider latency: under 500 ms (PRD)
- p95 under ___ ms at ___ requests per second, on ___ hardware
- Webhook delivery: ___ % within ___ minutes (PRD says 99.9%, confirm)

## Resilience
- Provider down: payment stays safe, failover within ___ seconds
- Fraud detector down: behavior = ___ (decided in D-011)

## How I will measure
- Tool:
- Environment:
- Data size:
