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
| Cache / queue store | Redis 8 | The service uses `redis:8`; Laravel uses Redis for its configured cache and queue drivers. |
| Session store | PostgreSQL database sessions | As of T4, browser sessions use the `sessions` table so password reset can revoke all sessions immediately. |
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
| `redis` | Redis 8, used by Laravel for cache and queue configuration. | Uses `redis-cli ping`. |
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

# Week 1 — T2: GitHub Actions CI

## Scope and completion criteria

This note records the CI workflow that runs Pint, Larastan, and Pest against PostgreSQL 18, matching `compose.yaml`. The checks use PHP 8.3 and run from `backend/`.

The requested outcome was:

1. Run Pint, Larastan, and Pest on pushes and pull requests.
2. Execute Pest against a real PostgreSQL service container rather than SQLite.
3. Use the same PostgreSQL major version and database identity as Compose.
4. Ensure a deliberately failing Pest test makes the check fail, and the passing suite returns it to green.

## Decisions

| Topic | Decision | Detail |
| --- | --- | --- |
| PHP | PHP 8.3 | Confirmed for CI; matches `backend/composer.json` and the Compose PHP image. |
| PostgreSQL | PostgreSQL 18 | Matches the `postgres:18` image in `compose.yaml`. |
| CI database | `paymesh`, user `paymesh`, port `5432` | Matches Compose; CI uses a non-production test password. |
| Working directory | `backend/` | Composer install and all three quality checks run from the backend directory. |
| Service networking | `127.0.0.1` from the runner | PostgreSQL and Redis service ports are published to the GitHub Actions runner; PHPUnit permits these environment overrides. |

## What was added or changed

- `.github/workflows/ci.yml` defines the push and pull-request workflow, PHP 8.3 setup, PostgreSQL 18 and Redis 8 service containers, Composer install, and Pint/Larastan/Pest steps.
- `backend/phpunit.xml` no longer forces the Compose-only `postgres` and `redis` hostnames, allowing CI environment variables to point to the runner's published service ports.
- `backend/tests/Feature/InfrastructureConnectivityTest.php` asserts that the configured database connection is pgsql and its database, username, and port match Compose.

## Validation performed

All local checks ran in the PHP 8.3 Compose app container against PostgreSQL 18 and Redis 8.

| Command or check | Result |
| --- | --- |
| `docker compose exec -T -e DB_PASSWORD=paymesh -e REDIS_HOST=redis app vendor/bin/pint --test` | Passed: all 21 PHP files clean. |
| `docker compose exec -T -e DB_PASSWORD=paymesh -e REDIS_HOST=redis app vendor/bin/phpstan analyse` | Passed: no Larastan errors. |
| `docker compose exec -T -e DB_PASSWORD=paymesh -e REDIS_HOST=redis app vendor/bin/pest` | Passed: 4 infrastructure tests, 7 assertions. |
| Temporary deliberately failing Pest test | Confirmed the suite exits non-zero with a failed test; the temporary test was removed, and Pest passed afterward. |
| GitHub-hosted Actions run | Not run locally; a hosted run is needed to verify the workflow on GitHub's runner. |

## Pseudocode walkthrough

```text
Start PostgreSQL 18 and Redis 8 service containers and wait for their health checks.
Install PHP 8.3 and required extensions on the GitHub Actions runner.
Install Composer dependencies from backend/.
Run Pint in test mode, Larastan, and Pest from backend/.
If any command fails, fail the CI job; a passing run completes green.
```

# Week 1 — T3: API foundation

## Scope and completion criteria

This note records T3's API foundation: `/v1` routing, request IDs on responses, and the D-012 JSON error envelope. No payment, authentication, or other resource endpoints were added.

T3's requested outcome was:

1. Register `/v1` as the API route prefix.
2. Generate an `X-Request-Id` for every response, including errors.
3. Return API errors in the single D-012 envelope without exposing stack traces, SQL, or filesystem paths.
4. Cover 404, 405, validation 422, authentication 401, permission 403, and unexpected 500 responses with Pest tests.

## Decisions

| Topic | Decision | Detail |
| --- | --- | --- |
| Validation status | 422 | Use Laravel's validation status and return `invalid_request_error` with the offending `param`. |
| Request ID | `req_` plus 32 random alphanumeric characters | Set the value in `X-Request-Id`; do not accept or reuse a caller-supplied ID. |
| Error mapping | Stable D-012 types and codes | 404/405/422 use `invalid_request_error`; 401 uses `authentication_error`; 403 uses `permission_error`; 500 uses `api_error`. Non-validation errors set `param` to `null`. |
| Error messages | Generic, safe messages | Do not include exception messages or other internal details in API error bodies. |
| Route scope | `/v1` prefix only | Register the API route file with the `v1` prefix; add no feature endpoints in T3. |

These decisions follow D-012 and the approved T3 contract. They do not change the separate payment-domain decisions in `research/DECISIONS.md`.

## What was added or changed

### `backend/`

- `routes/api.php` is the API route file; Laravel registers it with the `v1` prefix.
- `bootstrap/app.php` prepends the request-ID middleware and selects JSON rendering for `/v1` errors.
- The exception renderer returns `{ "error": { "type", "code", "message", "param" } }` for `/v1` validation, authentication, authorization, 404, 405, and unexpected errors.
- `app/Http/Middleware/RequestId.php` creates a fresh `req_` ID, logs the ID with the request, and adds it to the response header.
- `tests/Feature/ApiErrorEnvelopeTest.php` covers the error contract and request-ID behavior using test-only routes.
- `tests/Pest.php` defines a shared request-ID assertion that checks `^req_[A-Za-z0-9]{32}$`.

No API resource, API-key authentication flow, database schema, or provider integration was added.

## Error behavior

| HTTP status | D-012 type | Code | `param` |
| --- | --- | --- | --- |
| 404 | `invalid_request_error` | `resource_missing` | `null` |
| 405 | `invalid_request_error` | `method_not_allowed` | `null` |
| 422 | `invalid_request_error` | `invalid_request` | First invalid parameter name |
| 401 | `authentication_error` | `authentication_required` | `null` |
| 403 | `permission_error` | `permission_denied` | `null` |
| 500 | `api_error` | `internal_error` | `null` |

Messages are generic. The 500 response does not return the exception message, SQL, stack trace, or filesystem paths. The response header is generated independently of any incoming `X-Request-Id`.

## Test coverage added

`ApiErrorEnvelopeTest.php` contains eight feature tests:

1. **`returns a D-012 error for an unknown v1 route`** — checks the 404 envelope and request ID.
2. **`returns a D-012 error when a v1 route does not allow the method`** — checks the 405 envelope and request ID.
3. **`returns a validation error with the invalid parameter`** — checks 422, `invalid_request_error`, and the invalid field name.
4. **`returns an authentication error for an unauthenticated request`** — checks the 401 error type and envelope.
5. **`returns a permission error for a forbidden request`** — checks the 403 error type and envelope.
6. **`returns a sanitized api error for an unexpected exception`** — checks the 500 `api_error` and absence of exception, SQL, stack, and path details in the response.
7. **`adds a request id to a successful v1 response`** — checks the header on a successful response.
8. **`generates a fresh request id for each response`** — checks that IDs differ between responses and that an incoming ID is not reused.

Every test invokes the shared request-ID assertion.

## Issues encountered and their fixes

1. **Pest was initially unavailable on the Windows host.** The locked Composer dependencies were restored with `composer install`; no dependency manifest was changed.
2. **The Windows-host full Pest run could not reach the Compose PostgreSQL hostname and lacked the PHP Redis extension.** Validation was moved into Compose as requested.
3. **The existing Compose PostgreSQL volume rejected the configured password.** No credentials or existing data were changed. An isolated Compose project with a fresh validation volume was used instead; its containers were stopped after validation and its volume was retained.
4. **PHPStan's default 128 MB limit was insufficient.** The approved command-only `512M` override allowed analysis to complete without changing PHP configuration.
5. **PHPStan initially could not infer Pest's Laravel test-case methods and flagged the generic `TestResponse` helper.** Explicit `TestCase` annotations were added to test closures, and the shared helper was typed to accept the nullable header value.

## Validation performed

All final checks ran inside the isolated Docker Compose app container.

| Command or check | Result |
| --- | --- |
| `docker compose -p paymesh-t3-validation exec -T app php vendor/bin/pest` | Passed: 12 tests, 52 assertions. |
| `docker compose -p paymesh-t3-validation exec -T app php vendor/bin/pint bootstrap/app.php app/Http/Middleware/RequestId.php routes/api.php tests/Pest.php tests/Feature/ApiErrorEnvelopeTest.php` | Passed: all five changed PHP files formatted. |
| `docker compose -p paymesh-t3-validation exec -T app php vendor/bin/pint --test bootstrap/app.php app/Http/Middleware/RequestId.php routes/api.php tests/Pest.php tests/Feature/ApiErrorEnvelopeTest.php` | Passed: all five changed PHP files clean. |
| `docker compose -p paymesh-t3-validation exec -T app php -d memory_limit=512M vendor/bin/phpstan analyse` | Passed: no errors. |
| `git diff --check` | Passed. |

The isolated app, PostgreSQL, and Redis containers were stopped after the checks. The isolated Compose volume was not deleted.

## Not tested

- API-key validation and real authentication/authorization middleware are not part of T3; the 401/403 tests exercise Laravel exception mapping.
- The response-leak test does not assert exception-log contents.
- Request-ID log emission is implemented but not asserted by a test.

## Pseudocode walkthrough

```text
Register Laravel's API route file with the /v1 prefix.
For each request, generate req_ plus 32 random alphanumeric characters and log the ID.
Dispatch the request and render /v1 exceptions as JSON using the approved D-012 mapping.
Return the response with the generated X-Request-Id header.
For unexpected errors, return only the generic api_error message and null param.
```

# Week 1 — T4: Merchant dashboard authentication

## Scope and completion criteria

This note records T4's merchant dashboard authentication endpoints, their anti-enumeration behavior, cookie-session configuration, token flows, rate limits, persistence, and validation.

T4's requested outcome was:

1. Register a user and their first merchant, then support login and logout.
2. Verify email addresses and allow password reset through short-lived, single-use tokens.
3. Use Sanctum stateful cookie sessions for the Next.js dashboard; do not return JavaScript-stored bearer tokens.
4. Enforce the approved password policy and rate limits without disclosing whether an account exists.
5. Keep `/v1` errors in the D-012 envelope and include `X-Request-Id` on success, errors, and throttled responses.

MFA, CAPTCHA, zxcvbn-ts, email-change, and external breached-password checks remain outside T4.

## Decisions

| Topic | Decision | Detail |
| --- | --- | --- |
| Auth routes | `/v1/dashboard/auth` JSON namespace | Register, login, logout, forgot/reset password, verification resend, and signed verification use this namespace. |
| Account IDs | Bigint internal `id` plus random public IDs | Users use `usr_...`; merchants use `mrc_...`. Database locks and session ownership use internal IDs. |
| Browser auth | Sanctum stateful cookie sessions | Login regenerates the session ID. Logout invalidates the session and regenerates the CSRF token. Credentialed CORS is restricted to `DASHBOARD_URL`; `X-Request-Id` is exposed to the frontend. |
| Session persistence | PostgreSQL database sessions | `SESSION_DRIVER=database`; password reset deletes every session row for the user in the same transaction as the password update. |
| Password hashing | Argon2id with Laravel defaults | Passwords accept 15–128 characters, including spaces and Unicode, without composition rules or truncation. |
| Signup | One transaction for user and first merchant | A duplicate email gets the same HTTP status and JSON body as a new signup and creates no additional user or merchant. Verification mail is sent only after a new account is committed. |
| Login privacy | Identical generic 401 for unknown, disabled, unverified, or wrong-password accounts | Disabled accounts use nullable `users.disabled_at`; the error is `authentication_error` / `authentication_required`. |
| Password reset | Laravel password broker, 60-minute expiry, single use | The email link targets `{DASHBOARD_URL}/reset-password`; a successful reset changes the password and revokes all database-backed sessions. |
| Email verification | Signed link expires after 60 minutes | The link contains the user's public ID and email hash. Verification and resend are idempotent for already-verified accounts. |
| Rate limits | Independent limits with prefixed keys | Login: 5/min per normalized email+IP; register: 5/min per IP; forgot-password: 3/min per email and 5/min per IP; reset-password: 5/min per normalized email+IP; verification resend: 3/min per internal account ID and 5/min per IP. Forgot-password limits are independent from login throttling. Reset-password is the sole T4 addition; the other limiter definitions remain unchanged. |
| Error handling | D-012 envelope for throttles and invalid signatures | Throttles return 429 `rate_limit_error` / `rate_limit_exceeded`; invalid or expired signed verification links return the canonical 403 permission error. |

These are the confirmed T4 behaviors. They do not change the separate payment-domain decisions in `research/DECISIONS.md`.

## What was added or changed

### Routes and request handling

- `backend/routes/api.php` registers:
  - `POST /v1/dashboard/auth/register`
  - `POST /v1/dashboard/auth/login`
  - `POST /v1/dashboard/auth/logout`
  - `POST /v1/dashboard/auth/forgot-password`
  - `POST /v1/dashboard/auth/reset-password`
  - `POST /v1/dashboard/auth/email/verification-notification`
  - `GET /v1/dashboard/auth/email/verify/{id}/{hash}`
- `backend/bootstrap/app.php` enables Sanctum's stateful API middleware and maps throttles and invalid signatures through the D-012 renderer. The global request-ID middleware continues to add `X-Request-Id`.
- `backend/config/sanctum.php` includes the configured dashboard host among stateful domains. `backend/config/cors.php` permits credentialed requests only from the dashboard origin and exposes `X-Request-Id`.
- `backend/app/Http/Requests/Dashboard/` contains request validation; dashboard auth services own the registration transaction, credential checks, reset operation, verification, and session revocation.
- `POST /v1/dashboard/auth/reset-password` uses the new `dashboard-reset-password` limiter: 5/minute for `sha256(mb_strtolower(trim(email))) + IP`. Its 429 response uses the D-012 rate-limit envelope and includes the request ID.

### Persistence, configuration, and notifications

- Migrations create `users`, `merchants`, `password_reset_tokens`, database-backed `sessions`, and a separate PostgreSQL `email_outbox` (payment webhooks continue to use the D-008 `outbox_events` design). The email outbox stores a unique `verify_email:{user_id}` key, `dashboard.verify_email` job type, `user_id`, JSONB `user_public_id` snapshot, attempts and lease fields, dispatch/send/failure timestamps, and the last push error. Its user FK restricts deletion to retain audit rows; a partial `(locked_until, id)` index covers pending claims.
- Registration inserts the pending email-outbox row inside the same transaction as the user and first merchant; no mail or Redis operation runs in that transaction. Duplicate-email registrations do not insert an outbox row.
- `php artisan dashboard:drain-staged-jobs` claims at most 25 rows using `FOR UPDATE SKIP LOCKED`, with a five-minute lease, then releases the transaction before dispatching to Redis. It marks successful queue pushes as dispatched; failed pushes increment attempts, clear the lease, preserve `last_error`, and set `failed_at` at five attempts. It continues the batch and exits non-zero if any push fails.
- `SendDashboardVerificationEmail` is a unique queued job with a five-minute uniqueness lease, five attempts, and backoff `[10, 30, 60, 120, 300]` seconds. It skips missing, disabled, or verified users and persists `sent_at` after successful notification delivery. The job uses the outbox idempotency key and does not hard-delete rows.
- `User` and `Merchant` models expose their relationship and casts; factories support database-backed feature tests.
- `DashboardVerifyEmail` builds a signed URL using the public user ID. It is now sent by the queued job rather than inline during registration. Password-reset emails use the configured dashboard URL.
- `backend/config/hashing.php` selects Argon2id. `backend/config/auth.php` sets 60-minute reset and verification expiry; the custom request limiters own forgot-password throttling.
- `backend/.env.example` and the local ignored `backend/.env` select the database session driver. `backend/config/app.php` reads `DASHBOARD_URL`, defaulting to `APP_URL` when unset.
- `laravel/sanctum` v4.5.0 is locked in Composer.
- `backend/phpunit.xml` uses PostgreSQL and database sessions. General feature tests use the existing fast bcrypt test cost; the long-Unicode-password test explicitly exercises Argon2id.

## Success response contract

| Endpoint | Success response |
| --- | --- |
| Register | HTTP 200; `{"message":"If the email can be registered, check your inbox for next steps."}` for both new and duplicate email. |
| Login / logout | HTTP 200; `{"authenticated":true}` / `{"authenticated":false}`. |
| Forgot password | HTTP 200; `{"message":"If the account exists, password reset instructions will be sent."}` for existing and unknown email. |
| Reset password | HTTP 200; `{"message":"Your password has been reset."}`. |
| Verification resend | HTTP 200; `{"message":"If the account requires verification, instructions will be sent."}` for eligible, verified, or unknown email. |
| Verification link | HTTP 200; `{"message":"Email address verified."}`; repeating a valid link is safe. |

Validation errors and authentication failures use the established D-012 error envelope. All these responses, including 429 throttles, carry `X-Request-Id`.

## Test coverage added

`backend/tests/Feature/DashboardAuthTest.php` contains 32 feature tests:

1. **`allows credentialed dashboard-origin requests and exposes the request id`** — checks credentialed CORS preflight and request-ID exposure.
2. **`registers a merchant and user together and stages verification without inline mail`** — checks the first merchant, public IDs, deterministic outbox key/payload, and absence of inline mail or queue dispatch.
3. **`returns the same neutral response for duplicate registration without creating another merchant`** — checks response equality and no duplicate user, merchant, or outbox row.
4. **`rejects passwords outside the length policy without creating an account`** — checks the 15-character minimum and D-012 validation error.
5. **`accepts a 128-character unicode password longer than 72 bytes`** — checks the maximum accepted length and Argon2id hash.
6. **`rejects registration passwords longer than 128 characters without truncating them`** — checks rejection of 129 characters.
7. **`limits registration to five attempts per ip with the D-012 rate limit error`** — checks 429, the rate-limit envelope, and `X-Request-Id`.
8. **`logs in a verified user with an authenticated cookie session`** — checks authentication and session-ID regeneration.
9. **`uses the same generic login error for unknown, disabled, unverified, and wrong-password accounts`** — checks identical 401 status and body.
10. **`limits login to five attempts per normalized email and ip`** — checks normalization and the 5/min limit.
11. **`logs out by invalidating the session and regenerating the csrf token`** — checks logout and CSRF-token rotation.
12. **`returns the same neutral forgot-password response for existing and unknown emails`** — checks anti-enumeration and the dashboard reset URL.
13. **`limits forgot-password requests to three per email`** — checks the per-email limit.
14. **`limits forgot-password requests to five per ip across different emails`** — checks the independent per-IP limit.
15. **`keeps forgot-password usable when login attempts are rate limited`** — checks the login and reset limiters do not block each other.
16. **`resets the password once and revokes all database-backed sessions`** — checks password change, single use, and removal of all user session rows.
17. **`rejects expired password reset tokens`** — checks reset-token expiry.
18. **`verifies an account from a 60-minute signed link without a session and tolerates a repeated verification`** — checks public-ID link behavior and idempotence.
19. **`rejects an expired signed verification link with the D-012 error envelope`** — checks 403 and request ID.
20. **`rejects a verification link with an invalid email hash`** — checks the account remains unverified.
21. **`resends verification only for eligible accounts and is idempotent for verified accounts`** — checks neutral response and notification behavior.
22. **`limits verification resend to three requests per account`** — checks the internal-account limit.
23. **`limits verification resend to five requests per ip across different emails`** — checks the independent per-IP limit.
24. **`rolls back signup records when staging the verification email fails`** — checks user, merchant, and outbox writes share one transaction.
25. **`dispatches pending verification outbox rows to redis before marking them dispatched`** — checks the queued job's key/payload/connection and successful dispatch state.
26. **`does not dispatch an outbox row again after the first successful push`** — checks drainer reruns do not duplicate queue pushes.
27. **`does not claim a row locked by another drainer and recovers it after release`** — checks PostgreSQL `SKIP LOCKED` behavior across connections.
28. **`increments outbox attempts on queue push failures and marks the fifth failure terminal`** — checks attempt count, lease cleanup, error storage, terminal state, and non-zero command status.
29. **`reclaims an expired outbox lease`** — checks recovery after a runner stops before dispatch.
30. **`sends an eligible verification email once and marks the outbox row sent`** — checks the durable sent marker suppresses a repeated job after success.
31. **`skips verification jobs for missing, disabled, or already-verified users`** — checks state guards avoid mail.
32. **`rate limits reset-password by normalized email and ip with the D-012 response headers`** — checks the sixth request gets the D-012 429 and the request ID is exposed to the dashboard origin.

No live email service is called; notifications are faked.

## Validation performed

All required application checks ran inside the Docker `app` service.

| Command or check | Result |
| --- | --- |
| `docker compose exec app vendor/bin/pest` | Passed: 44 tests, 280 assertions, including all 32 T4 tests. |
| Pint on all eight touched PHP files via the Docker `app` service | Passed. |
| `docker compose exec app php -d memory_limit=512M vendor/bin/phpstan analyse` | Passed: no errors. |
| `git diff --check` | Passed. |
| PostgreSQL/Redis connectivity and `/up` health feature tests | Passed. |

## Not tested

- Real SMTP delivery and a complete browser/Next.js session flow across production subdomains were not exercised; tests fake notifications and use Laravel feature requests.
- At-least-once email delivery cannot eliminate the SMTP-accepted/`sent_at`-not-yet-committed crash window; a retry in that window may send a duplicate. This is the chosen trade-off without an idempotent mail provider.
- No scheduler was added for the drainer command; deployment must invoke it periodically. DLQ/failed-job alerting and full Redis/PostgreSQL cross-store reconciliation remain operational follow-ups.
- Production cookie configuration depends on deployment values: set `DASHBOARD_URL` to the actual dashboard origin and `SESSION_DOMAIN` to the shared parent domain when the dashboard and API use different subdomains.
- No live payment provider, MFA, CAPTCHA, breached-password service, or email-change flow is part of T4.

## Deferred rate-limiting hardening

The current Laravel `RateLimiter::for()` definitions are retained for T4; `dashboard-reset-password` is the sole addition in this change. The following broader hardening is deferred and is not implemented here:

1. **Edge/WAF layer:** Evaluate Cloudflare or reverse-proxy rules and ASN/bot challenges; verify `TrustedProxies` so untrusted `X-Forwarded-For` values cannot spoof the client IP.
2. **Algorithm and store:** Compare Redis-backed token bucket, sliding-window, and GCRA approaches against fixed-window boundary bursts and concurrency races.
3. **Multi-dimensional and failure-aware rules:** Consider per-IP velocity caps, progressive backoff/lockouts for repeated 401s, and unified `mb_strtolower` normalization across all limiters and FormRequests.
4. **Abuse telemetry and trade-offs:** Consider logging 429s by route, bucket, and hashed key; weigh per-email forgot-password caps against inbox-noise and denial-of-service risk.

Future verification gate: add tests for spoofed headers when untrusted, distributed email stuffing, normalization parity, and D-012 429 responses with `X-Request-Id`.

## Pseudocode walkthrough

```text
Validate and normalize the JSON request; apply the route's independent rate-limit keys.
On registration, return the neutral response for a duplicate or transactionally create the user, first merchant, and pending email-outbox row.
The drainer claims a batch with a five-minute lease using FOR UPDATE SKIP LOCKED, then commits before pushing jobs to Redis.
On a queue-push failure, release the lease, persist the error and attempt count, and mark terminal failure after five attempts.
The queued verification job rechecks the outbox and user, skips ineligible accounts, sends eligible mail, and records sent_at.
On login, check credentials, disabled_at, and email verification; return one generic 401 on any failure.
On successful login, authenticate through the web session guard and regenerate the session ID.
On logout, clear the authentication state, invalidate the session, and regenerate its CSRF token.
For password reset, consume the 60-minute token, update the password, and delete every session row for the user.
For verification, check signature and email hash, then mark the account verified only if it is not already verified.
Apply reset-password's five-per-minute normalized-email+IP limiter; render D-012 errors and attach X-Request-Id, including throttles.
```
