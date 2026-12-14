# PayMesh

A payment gateway API with a merchant dashboard. Merchants integrate once; pluggable payment providers (starting with Paystack, with support for additional providers over time) sit behind a unified gateway layer.

**Status:** Research phase. No application code yet. See `docs/ROADMAP.md`.

## What makes it different
1. **Correct under failure:** Idempotency keys, row locks, a strict payment state machine, and verified/replay-safe webhook processing, proven by tests.
2. **Smart routing:** Pluggable provider adapters with health checks, circuit breakers, and failover across configured providers.
3. **Fraud-aware:** Every payment can be scored before funds move, with auditable risk decisions and reason codes.

Planned future extensions (such as ledger and reconciliation ports) are scoped for later phases. See `docs/LATER.md`.

## Repo map
- `research/`: How every decision was reached (scope, notes, teardown, decisions, risks, targets, memo)
- `docs/`: Git workflow, review guide, prompts, roadmap, later list
- `backend/`: Laravel API (PostgreSQL, Redis, queues)
- `frontend/`: Next.js dashboard and checkout
- `.github/`: Agent rules, PR and issue templates, CI (added in week 1)

## How this repo is built
Research first. Every decision is written down with evidence. Every change is one small task, one branch, one PR.