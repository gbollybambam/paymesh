# Decisions

Rule: no decision is accepted without at least one `[verified]` claim behind it.
Entry format:

```
## D-000: title
Status: open / proposed / accepted
Context:
Options: A) ... B) ...
Decision:
Why:
Evidence: [verified] claim (source, section)
Consequences:
```

## Open decisions
| # | Decision | Status |
|---|---|---|
| D-001 | Idempotency storage and expiry | open |
| D-002 | Payload fingerprint method | open |
| D-003 | Locking strategy (row lock, serializable, optimistic) | open |
| D-004 | Payment state machine and allowed moves | open |
| D-005 | Money type and currency handling | open |
| D-006 | Inbound webhook verification and replay window | open |
| D-007 | Outbound webhook signing, retry, and backoff | open |
| D-008 | Outbox table shape | open |
| D-009 | Routing health signals and circuit breaker rules | open |
| D-010 | Failover safety (no double charge) | open |
| D-011 | Fraud-link contract and fail open or closed | open |
| D-012 | ID prefixes, error shape, pagination, versioning | open |
| D-013 | API key format, test and live separation | open |
| D-014 | Shape of `LedgerPort` and `ReconciliationPort` (empty) | open |
| D-015 | `Payment` vs. `PaymentAttempt` separation & provider reference mapping | open |
| D-016 | `PaymentProviderPort` contract & capability/status normalization | open |
| D-017 | Outbound webhook SSRF protection & egress policy | open |
