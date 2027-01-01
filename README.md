# PayMesh

A payment gateway API with a merchant dashboard. Merchants integrate once; pluggable payment providers (starting with Paystack, with support for additional providers over time) sit behind a unified gateway layer.

**Status:** T4–T6 complete: dashboard authentication, tenant isolation, API keys, and idempotency. See `docs/ROADMAP.md`.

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

## Local development
Use Docker Desktop with WSL2 integration and keep the checkout inside the WSL2 filesystem for faster bind mounts. From the repository root, start the app and its local services with:

```sh
./dev up
```

The command creates `backend/.env` from the committed template, generates a local PostgreSQL password, and generates an app key only on first start. The Laravel app is available at `http://localhost:8081`; Mailpit is at `http://localhost:8026`. Re-running `./dev up` reuses the existing app key and PostgreSQL volume. Stop the stack with `docker compose down` (without `-v` to preserve local database data).

`./dev up` does not generate an API-key pepper. Set `API_KEY_PEPPER_V1` to a local secret in `backend/.env` before creating or validating API keys; `API_KEY_CURRENT_PEPPER_VERSION` defaults to `v1`.

The app container does not start the scheduler or queue worker. To drain staged dashboard email jobs, run both commands in separate terminals from the repository root:

```sh
docker compose exec app php artisan schedule:work
docker compose exec app php artisan queue:work redis
```

Run the backend checks from the repository root:

```sh
docker compose exec app vendor/bin/pest
docker compose exec app vendor/bin/pint --test
docker compose exec app php -d memory_limit=512M vendor/bin/phpstan analyse --memory-limit=512M
```