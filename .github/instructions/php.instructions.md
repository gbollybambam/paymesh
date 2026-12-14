---
applyTo: "backend/**/*.php"
---
# PHP and Laravel rules

- `declare(strict_types=1);` in every file. Follow Pint. Keep Larastan clean at the level in `phpstan.neon`.
- Controllers are thin: authenticate/authorize, validate via Form Requests, delegate to services under `app/Services`, and return API Resources.
- Models hold relations, casts, and attribute accessors/mutators only. No business rules or side effects in models.
- Money is `int` in the smallest currency unit. Never use `float` for money.
- Balance and state changes:
  - Wrap state/balance mutations in `DB::transaction()` with `lockForUpdate()`.
  - Always acquire locks in a deterministic order (for example, lowest `id` first across multiple rows) to prevent deadlocks.
  - Never make external HTTP calls (payment providers, fraud detector, outbound webhooks) while holding a DB transaction or row lock. Complete DB lock/outbox step, release the lock, call external services, then re-enter a short transaction with lock to record the result.
- Provider adapters implement `PaymentProvider` (align name in `ROADMAP.md` and `DECISIONS.md`). Application code depends on the interface and never instantiates a concrete provider class directly.
- Queue jobs must be idempotent (safe to run twice for the same event/job payload) and safe to retry after partial failure.
- Read configuration via `config(...)`. Use `env(...)` only inside `config/*.php` files.
- Ports (`LedgerPort`, `ReconciliationPort`) remain empty interfaces until a dedicated task implements them.