# Week 1 — T1: Laravel and local development stack

## Scope and completion criteria

This note records the work completed for T1, the decisions made while setting it up, the final local configuration, the startup and restart behavior, the verification performed, and issues found and corrected.

T1's requested outcome was:

1. A fresh checkout can start the local application with one command.
2. The Laravel application can reach PostgreSQL and Redis.
3. Pest, Pint, and Larastan can each be run with one command.
4. A safe-to-commit `backend/.env.example` is present.
5. A repeated start/re-run works, not only the first clean start.

## Decisions

| Topic | Decision | Detail |
| --- | --- | --- |
| Framework | Laravel 13 | The Composer requirement is `^13.17`; the lock file resolved Laravel `v13.48.0`. |
| PHP | PHP 8.3 | The PHP-FPM image is `php:8.3-fpm-bookworm`; Composer requires `^8.3`. |
| Local orchestration | Custom Docker Compose stack | Use Nginx, PHP-FPM, PostgreSQL, Redis, and Mailpit rather than Laravel Sail. |
| Database | PostgreSQL 18 | The service uses `postgres:18` and persists data in the named `postgres-data` volume. |
| Cache / queue / session store | Redis 8 | The service uses `redis:8`; Laravel uses Redis for its configured cache, queue, and session drivers. |
| Email testing | Mailpit | SMTP is available to containers at `mailpit:1025`; the web interface is bound to `127.0.0.1:8026`. |
| PHP static analysis | Larastan level 8 | `backend/phpstan.neon` sets level 8 and analyzes `app`, `routes`, and `tests`. |
| Startup interface | `./dev up` | Run from the repository root in Git Bash or WSL2. |
| App HTTP port | `127.0.0.1:8081` | The existing Docker project was already using port 8080, so PayMesh uses 8081 and binds only to loopback. |
| Mailpit HTTP port | `127.0.0.1:8026` | The existing Docker project was already using port 8025, so PayMesh uses 8026 and binds only to loopback. |
| PostgreSQL password | Generate a per-checkout random password | A 32-byte random value is hex-encoded and written to ignored `backend/.env`. The same value is supplied to the PostgreSQL container through Compose interpolation. No generated password is committed or recorded here. |
| Laravel application key | Generate on first start | `backend/.env` retains the generated key on subsequent runs. |
| Windows filesystem guidance | Keep the checkout in the WSL2 filesystem | Docker Desktop with WSL2 integration is recommended to avoid slow Windows-filesystem bind mounts. The validation below was performed from a Windows Desktop checkout, not from inside the WSL2 filesystem. |

These are the selections made for T1. They do not change the separate payment-domain decisions recorded in `research/DECISIONS.md`.

## What was added or changed

### Repository root

- `compose.yaml` defines the local services, health checks, dependency ordering, host ports, and named volumes.
- `dev` is a Bash entry point. It accepts only the `up` argument and provides the documented one-command start.
- `README.md` documents the local-development command, URLs, WSL2 recommendation, rerun behavior, and backend check commands.

### `backend/`

- `composer.json` and `composer.lock` define and lock Laravel and the requested developer tools.
- `.env.example` contains local, non-secret defaults. `APP_KEY` and `DB_PASSWORD` are intentionally blank in the template; startup fills them in the ignored local `.env`.
- `.gitignore` excludes `.env`; `.dockerignore` keeps local environment files, dependencies, and runtime cache/log directories out of the image build context.
- `Dockerfile` builds PHP-FPM, installs the PHP extensions and Composer dependencies, and creates Laravel's required runtime directories.
- `docker/nginx.conf` configures Nginx to serve `public/` and forward PHP requests to the `app` PHP-FPM service.
- `phpunit.xml` configures tests to use the Compose PostgreSQL and Redis services.
- `phpstan.neon` configures Larastan level 8.
- `tests/Feature/InfrastructureConnectivityTest.php` contains the PostgreSQL, Redis, and health-endpoint smoke tests.
- Laravel's application, bootstrap, configuration, public entry point, routes, and runtime storage skeleton were scaffolded under `backend/`.

The locked versions at validation time were Laravel `v13.48.0`, Pest `v4.7.8`, Pint `v1.33.0`, and Larastan `v3.16.0`.

### GitHub Actions CI

- `.github/workflows/ci.yml` runs CI on pushes and pull requests.
- The quality job uses PHP 8.3 and PostgreSQL 18 with database `paymesh`, user `paymesh`, and port `5432`, matching `compose.yaml`.
- Redis 8 is also available as a service container for Laravel cache tests.
- Composer dependencies are installed from `backend/`.
- CI runs Pint with `--test`, Larastan level 8, and the complete Pest suite, all with `backend/` as the working directory.
- `phpunit.xml` allows shell environment values to override its Compose host defaults, so GitHub Actions can reach the published service containers through `127.0.0.1`.
- `InfrastructureConnectivityTest.php` also asserts that Laravel's active database configuration uses pgsql, database `paymesh`, username `paymesh`, and port `5432`.

## Runtime configuration

### Startup script behavior

`./dev up` runs from the repository root and performs these operations in order:

1. It rejects any invocation other than exactly `./dev up`.
2. If `backend/.env` does not exist, it copies `backend/.env.example` to that path.
3. It builds the Compose `app` image.
4. If `DB_PASSWORD` is empty, it generates 32 cryptographically random bytes, writes their hexadecimal representation into `backend/.env`, and does not print the password.
5. If `APP_KEY` is absent or not a `base64:` key, it runs `php artisan key:generate --force` to set the key in `backend/.env`.
6. It reads the local database password into the `POSTGRES_PASSWORD` environment variable for Compose interpolation.
7. It runs `docker compose up --detach --wait`, which starts the services and waits for their health checks.

The local `.env` is ignored by Git. It contains per-checkout secrets and must not be copied into a commit or this note. Re-running the command preserves the existing `APP_KEY`, `DB_PASSWORD`, and named PostgreSQL data volume.

### Services and connectivity

| Compose service | Purpose and configuration | Health/readiness behavior |
| --- | --- | --- |
| `app` | PHP 8.3-FPM running Laravel from `/var/www/html`; uses `backend/.env`; the backend working tree is mounted into the container. `vendor`, Laravel storage, and bootstrap cache use named volumes. | Waits for healthy PostgreSQL and Redis. Its health check boots Laravel, runs `select 1` against PostgreSQL, and pings Redis. |
| `web` | Nginx stable Alpine image; serves `backend/public` and forwards PHP to `app:9000`. Host mapping is `127.0.0.1:8081:80`. | Waits for healthy `app`; checks `http://127.0.0.1/up` inside the container. |
| `postgres` | PostgreSQL 18; database and user are both `paymesh`; the password comes from `POSTGRES_PASSWORD`. Data is stored in the `postgres-data` named volume mounted at `/var/lib/postgresql`. | Uses `pg_isready -U paymesh -d paymesh`. |
| `redis` | Redis 8, used by Laravel for cache, queue, and session configuration. | Uses `redis-cli ping`. |
| `mailpit` | Mail-capture SMTP server; SMTP is exposed to other Compose services on port 1025, and its web interface is host-bound at `127.0.0.1:8026:8025`. | The Mailpit image reports health status, and `docker compose up --wait` waits for it. |

PostgreSQL and Redis are available to Laravel by the Compose hostnames `postgres` and `redis`; neither service is published on a host port. The application is at `http://localhost:8081`, and the Mailpit interface is at `http://localhost:8026`.

### PHP image and Composer commands

The PHP image installs `bcmath`, `curl`, `mbstring`, `pdo_pgsql`, and `xml`, plus the PHP Redis extension. It installs `unzip` because Composer's package extraction required it in the image. Before Composer runs, the Dockerfile creates `storage/framework/cache/data`, `storage/framework/sessions`, `storage/framework/views`, `storage/logs`, and `bootstrap/cache`, then assigns Laravel's storage and bootstrap cache directories to `www-data`.

`backend/composer.json` also provides these Composer script aliases:

- `composer test` runs `vendor/bin/pest`.
- `composer format` runs `vendor/bin/pint`.
- `composer analyse` runs `vendor/bin/phpstan analyse`.

The repository README documents direct commands from the root, for example `docker compose exec app vendor/bin/pest`. During this validation, `-T` was added to `docker compose exec` so the commands ran cleanly without a pseudo-terminal; Pint used `--test` for its final non-mutating check, and PHPStan used `--no-progress`.

## Test coverage added

`InfrastructureConnectivityTest.php` has three feature tests:

1. **`connects to PostgreSQL`** — executes `select 1` through Laravel's database facade and expects integer `1`.
2. **`reads back values stored in Redis`** — creates a UUID-based cache key, writes `redis-ready` to the Redis cache store, reads it back, asserts the value, and deletes the key in a `finally` block.
3. **`serves the Laravel health endpoint`** — sends a Laravel test request to `/up` and asserts an OK response.

The Redis test is deliberately a write/read/delete round trip against the configured Redis service. The database and Redis service connectivity are also part of the `app` container health check.

## Issues encountered and their fixes

1. **Composer could not extract packages in the PHP image.** The image did not include `zip` or `unzip`. `unzip` was added to the Dockerfile; the locked Composer install then completed.
2. **Composer package discovery encountered a misplaced strict-types declaration.** The scaffold's `bootstrap/providers.php` declaration was corrected so package discovery could complete.
3. **PostgreSQL 18 did not use the older data-directory mount that had initially been configured.** The persistent volume mount was changed to `/var/lib/postgresql`, which matches the PostgreSQL 18 image layout.
4. **PostgreSQL warned about trust authentication.** Trust authentication was not retained. The selected behavior is password authentication with a generated per-checkout password in the ignored local `.env`.
5. **The first Laravel `/up` request returned HTTP 500 because `storage/framework/views` was absent.** The Dockerfile now explicitly creates Laravel's cache, session, view, log, and bootstrap cache directories before Composer runs.
6. **The first build was slow.** This was a cold build: Docker had to fetch image metadata/layers, install the PHP system packages and extensions, extract the locked Composer dependencies, and export the completed image. The subsequent build reused cached layers and completed much faster.
7. **The first Pint check reported 11 style issues in generated Laravel files.** Pint was run to apply its standard formatting to the scaffold. A later Pint check found one remaining style issue in the feature test's type annotation; Pint corrected that too.
8. **The first Larastan check could not infer `$this->get()` as a Laravel test case method.** An explicit `TestCase` type annotation was added to the health-endpoint test closure. Larastan level 8 then reported no errors.

## Validation performed

### Clean first-start simulation

The generated local `backend/.env` and the PayMesh test-created named volumes were removed before the final clean-start retry. The other Docker project on the machine was left untouched. Running `./dev up` then rebuilt the changed PHP image, initialized the local environment, created the PayMesh volumes, and brought all PayMesh services to healthy status.

This exercises the first-run initialization path from a clean local environment. It was not a literal `git clone` into a second directory.

### Restart/re-run behavior

`./dev up` was run a second time. Compose reused the image build cache and recreated the `app` container. PostgreSQL, Redis, Mailpit, the app, and Nginx all reported healthy. The local `APP_KEY` and `DB_PASSWORD` values were compared before and after the second run; both were unchanged. The actual values were not printed.

### Final check results

| Command or check | Result |
| --- | --- |
| `./dev up` from the repository root after removing the generated `.env` and PayMesh test volumes | Passed; the first-run startup path completed and all services became healthy. |
| Second `./dev up` plus comparison of `APP_KEY` and `DB_PASSWORD` before/after | Passed; both values were preserved and all services became healthy. |
| `docker compose exec -T app vendor/bin/pest` | Passed: 3 tests, 3 assertions. |
| `docker compose exec -T app vendor/bin/pint --test` | Passed: all 21 PHP files clean. |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress` | Passed: Larastan level 8 reported no errors. |
| `curl.exe --fail --silent --show-error http://127.0.0.1:8081/up` | Passed: returned the Laravel “Application up” health page. |
| Earlier `composer validate`, PHP syntax lint, and `docker compose config --quiet` checks | Passed before the final Dockerfile storage-directory adjustment; the final Docker image build and live Compose startup subsequently succeeded with that adjustment. |
| PHP 8.3 Docker validation of `vendor/bin/pest` | Passed: 4 infrastructure tests passed. |
| PHP 8.3 Docker validation of `vendor/bin/pint --test` | Passed: all 21 PHP files clean. |
| PHP 8.3 Docker validation of `vendor/bin/phpstan analyse` | Passed: Larastan level 8 reported no errors. |
| Temporary deliberately failing Pest test | Passed as a red-check validation: the test suite failed because `true` was expected to be `false`; the temporary test was removed afterward. |

## Repository state and remaining verification

- No Git commit or push was made.
- `backend/.env.example` exists, contains blank secret fields, and is not ignored. It is intended to be included in the repository; it had not yet been committed at the time this note was written.
- The generated `backend/.env` contains local secrets and is ignored. Do not commit it.
- The earlier worktree modification to `research/DECISIONS.md` was pre-existing and was preserved; it was not changed for T1.
- The implementation was exercised from `C:\Users\HP\Desktop\paymesh`, not from a checkout under the WSL2 Linux filesystem. WSL2 performance guidance is documented but WSL2-specific behavior was not measured.
- The `dev` script is present as an untracked file in this Windows checkout, where `core.filemode=false`. Its executable mode in a committed clone was not verified. The Git-managed mode should be checked when the file is staged for the eventual commit; the intended Unix mode for direct `./dev up` execution is executable (`100755`).
- No live payment provider was called. T1 only adds local infrastructure and connectivity smoke tests.

## Pseudocode walkthrough

```text
START from the repository root with exactly: ./dev up
Find the repository root from the location of the dev script.
If backend/.env is missing, copy backend/.env.example to backend/.env.
Build the Compose app image, including PHP extensions, runtime directories, and locked Composer dependencies.
If DB_PASSWORD is blank, generate 32 random bytes, hex-encode them, and save the value only in backend/.env.
If APP_KEY is blank or not a base64 key, run Laravel's key generator and save the key in backend/.env.
Export DB_PASSWORD for Compose so PostgreSQL receives the same password as Laravel.
Run docker compose up --detach --wait; PostgreSQL and Redis must pass health checks before app is healthy.
The app health check boots Laravel, queries PostgreSQL, and pings Redis; Nginx then checks Laravel's /up endpoint.
When all health checks pass, use the app at localhost:8081 and Mailpit at localhost:8026; reruns retain local credentials and PostgreSQL data.
```
