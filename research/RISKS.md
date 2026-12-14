# Risks

For each risk: how it fails, how I prevent it, and the test that proves it.
Tags: `[verified]` (add source), `[unverified]`, `[opinion]`.

Seeds to check (not conclusions):
- Double credit from a replayed or duplicate webhook
- Lost update when two requests change one wallet
- Forged or replayed webhook
- SSRF through a merchant callback URL
- API key or webhook secret leaked in logs or responses
- Provider outage or timeout
- Failover that charges a customer twice
- Fraud detector down or slow
- Invalid state moves (for example FAILED to SUCCESS)
- Ambiguous timeout leaving a payment stuck in PROCESSING
- Test vs. live mode bleed

| Risk | How it fails | Prevention | Proving test |
|---|---|---|---|
| | | | |