---
applyTo: "backend/tests/**/*.php"
---
# Test rules

- Use Pest. Test one behavior per test. Name tests as clear sentences (for example: `it rejects a reused key with a different payload`).
- Run tests against real PostgreSQL (Docker), not SQLite, so row locks, isolation levels, and constraints behave like production.
- Use factories and `RefreshDatabase` (and verify lock contention using separate connections/processes where a single test transaction would share a lock).
- Every test must have meaningful assertions that fail when the behavior is broken.
- External payment providers and the fraud scorer must be faked/mocked in tests. Never hit live external APIs.
- Required tests on money and security paths:
  - Concurrency: parallel requests on one wallet end with the exact expected balance and transaction rows.
  - Idempotency: same key and payload replays saved result; same key and different payload is rejected; parallel same-key requests produce only one side effect.
  - State machine: every invalid state transition is rejected.
  - Webhooks: valid signature accepted; invalid signature rejected; stale timestamp outside window rejected; duplicate event deduplicated cleanly.
- If any required test is skipped or deferred, document why in the completion report under "Not tested".