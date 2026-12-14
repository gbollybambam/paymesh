# Research questions and answers

Tags: `[verified]` (checked against a source, add link and section), `[unverified]` (read or heard, not checked), `[opinion]` (my judgment).
Rule: stop a question when you can write its "Done when" line. Time boxes are a ceiling.

---
## Day 1: money core

### RQ1. Idempotency (90 min)
Feeds: idempotency table design, payload fingerprint.
Sources:
- https://docs.stripe.com/api/idempotent_requests
- https://brandur.org/idempotency-keys
- https://github.com/brandur/rocket-rides-atomic
Done when: I can say what is stored and when, what happens with the same key and a different payload, when keys expire, and what happens with two parallel requests on one key.
Answer:
-
Open questions:
-

### RQ2. Webhooks (90 min)
Feeds: inbound verification, outbound signing, retry rules.
Sources:
- https://docs.stripe.com/webhooks
- https://docs.stripe.com/events/manage-webhook-endpoints
- https://paystack.com/docs/v2/developer-tools/integration/webhooks
Done when: I know how signing works (raw body, HMAC, timestamp), the retry rules, how duplicates and out-of-order events are handled.
Check: which Paystack signature header does my account send? Is the old one deprecated?
Answer:
-
Open questions:
-

### RQ3. Payment states and verification (60 min)
Feeds: state machine, "never trust a redirect or webhook alone" rule.
Sources:
- https://paystack.com/docs/payments/verify-payments/
Done when: I can draw my state machine (INITIALIZED, PENDING, PROCESSING, SUCCESS, FAILED, CANCELLED, EXPIRED) with allowed moves only.
Answer:
-
Open questions:
-

### RQ4. Locking and isolation (90 min)
Feeds: wallet update strategy, deadlock avoidance.
Sources:
- https://www.postgresql.org/docs/current/explicit-locking.html
- https://www.postgresql.org/docs/current/transaction-iso.html
- https://laravel-news.com/managing-data-races-with-pessimistic-locking-in-laravel
- Hussein Nasser: ACID, isolation. DDIA: the transactions chapter.
Done when: I can choose row lock, serializable, or optimistic and write why. I can explain how a deadlock happens and how lock ordering stops it.
Answer:
-
Open questions:
-

---
## Day 2: API, reliability, security

### RQ5. Stripe API conventions (90 min)
Feeds: `.github/instructions/api.instructions.md` (final version).
Sources:
- https://docs.stripe.com/api
- https://docs.stripe.com/api/errors
- https://docs.stripe.com/keys-best-practices
Done when: IDs, errors, pagination, versioning, and test and live keys are final.
Answer:
-
Open questions:
-

### RQ6. Queues and outbox (60 min)
Feeds: outbox table, outbound webhook retry and backoff.
Sources:
- https://microservices.io/patterns/data/transactional-outbox
- https://github.com/brandur/rocket-rides-atomic (see the staged jobs and completer)
- Laravel docs: Queues. Hussein Nasser: message queue and pub/sub.
Done when: I can sketch the outbox table and the retry and backoff for webhooks.
Answer:
-
Open questions:
-

### RQ7. Routing and circuit breaker (60 min)
Feeds: health signals, failover rules.
Sources:
- https://www.martinfowler.com/bliki/CircuitBreaker.html
Done when: I have chosen health signals and the three states. I can answer: if Paystack times out, can I retry on Cray without charging twice?
Answer:
-
Open questions:
-

### RQ8. Security (60 min)
Feeds: `RISKS.md`, callback URL rules.
Sources:
- https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
- https://docs.stripe.com/keys-best-practices
Done when: `RISKS.md` has a 5 to 8 line threat list and I have callback URL rules (think about redirects and DNS).
Answer:
-
Open questions:
-

### RQ9. Old code audit (90 min)
Feeds: `TEARDOWN.md`.
Sources: my old PayMesh repo.
Done when: every area in `TEARDOWN.md` is marked keep, rewrite, or drop, with a reason.
Answer:
-

---
## Day 3: providers, fraud link, decisions

### RQ10. Provider facts (90 min)
Feeds: provider port, status mapping.
Sources:
- Paystack pages from RQ2 and RQ3
- Cray: https://pypi.org/project/crayfi/ (SDK page), my Cray dashboard docs, my old adapter. I did not find public Cray docs. Confirm in the dashboard.
Done when: I have a table for each provider: initialize, verify, webhook, payout, status names, and my mapping to my own states.
Answer:
-
Open questions:
-

### RQ11. Fraud-link contract (90 min)
Feeds: event shape, response shape, gateway rules.
Sources:
- https://docs.stripe.com/radar/risk-evaluation
- My Mule Detector research
Done when: I have defined what PayMesh sends, what comes back (level, score, reasons), and what the gateway does for allow, review, and block. I have decided what happens if the detector is down (fail open or closed) and the timeout.
Answer:
-
Open questions:
-
