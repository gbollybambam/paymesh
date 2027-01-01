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
- `backend/config/sanctum.php` includes the configured dashboard host and additional dashboard origins among stateful domains. `backend/config/cors.php` permits credentialed requests from `DASHBOARD_URL` and comma-separated `DASHBOARD_ADDITIONAL_ORIGINS`, and exposes `X-Request-Id`.
- `backend/app/Http/Requests/Dashboard/` contains request validation; dashboard auth services own the registration transaction, credential checks, reset operation, verification, and session revocation.
- `POST /v1/dashboard/auth/reset-password` uses the new `dashboard-reset-password` limiter: 5/minute for `sha256(mb_strtolower(trim(email))) + IP`. Its 429 response uses the D-012 rate-limit envelope and includes the request ID.

### Persistence, configuration, and notifications

- Migrations create `users`, `merchants`, `password_reset_tokens`, database-backed `sessions`, and a separate PostgreSQL `email_outbox` (payment webhooks continue to use the D-008 `outbox_events` design). The email outbox stores a unique `verify_email:{user_id}` key, `dashboard.verify_email` job type, `user_id`, JSONB `user_public_id` snapshot, attempts and lease fields, dispatch/send/failure timestamps, and the last push error. Its user FK restricts deletion to retain audit rows; a partial `(locked_until, id)` index covers pending claims.
- Registration inserts the pending email-outbox row inside the same transaction as the user and first merchant; no mail or Redis operation runs in that transaction. Duplicate-email registrations do not insert an outbox row. Verification resends and password-reset requests also stage versioned rows in `email_outbox`; they never send notifications directly in the request.
- `php artisan dashboard:drain-staged-jobs` claims at most 25 rows using `FOR UPDATE SKIP LOCKED`, with a five-minute lease, then releases the transaction before dispatching to Redis. It marks successful queue pushes as dispatched; Redis push failures increment `attempts`, clear the lease, preserve a `last_error` truncated to 1000 characters, and set `failed_at` at five attempts. `attempts` tracks Redis push failures only, not SMTP or queue-worker delivery retries. Invalid dashboard outbox rows are failed without incrementing `attempts`; the command continues the batch and exits non-zero on push or payload failures.
- `SendDashboardVerificationEmail` is a unique queued job with a five-minute uniqueness lease, five attempts, and backoff `[10, 30, 60, 120, 300]` seconds. It locks and rechecks the outbox row and current user state before sending, skips missing, disabled, or verified users, and persists `sent_at` after successful notification delivery. The job uses the outbox idempotency key and does not hard-delete rows.
- Password-reset tokens are generated by the password broker inside the staging transaction, encrypted in the outbox payload, and decrypted only by `SendDashboardPasswordResetEmail` to send Laravel's reset notification. The worker scrubs `encrypted_token` after successful delivery or terminal failure and skips missing or disabled users. Password reset assigns the plaintext password through the `User` hashed cast and revokes all database-backed sessions in the same transaction.
- Verification and password-reset resend attempts are blocked while delivery is pending and for 60 seconds after the latest staged attempt. Their idempotency keys are versioned per user.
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

`backend/tests/Feature/DashboardAuthTest.php` contains 42 feature tests after end-of-week hardening:

1. **`allows credentialed dashboard-origin requests and exposes the request id`** — checks credentialed CORS preflight for primary and additional origins, plus request-ID exposure.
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
12. **`returns the same neutral forgot-password response for existing and unknown emails`** — checks anti-enumeration, disabled-account no-op behavior, and outbox staging.
13. **`limits forgot-password requests to three per email`** — checks the per-email limit.
14. **`limits forgot-password requests to five per ip across different emails`** — checks the independent per-IP limit.
15. **`keeps forgot-password usable when login attempts are rate limited`** — checks the login and reset limiters do not block each other.
16. **`resets the password once and revokes all database-backed sessions`** — checks password change, single use, and removal of all user session rows.
17. **`rejects expired password reset tokens`** — checks reset-token expiry.
18. **`verifies an account from a 60-minute signed link without a session and tolerates a repeated verification`** — checks public-ID link behavior and idempotence.
19. **`rejects an expired signed verification link with the D-012 error envelope`** — checks 403 and request ID.
20. **`rejects a verification link with an invalid email hash`** — checks the account remains unverified.
21. **`resends verification only for eligible accounts and is idempotent for verified accounts`** — checks neutral response, outbox staging, and no inline notification.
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
33. **`stages password reset tokens encrypted and scrubs them after delivery`** — checks broker token validity, Redis dispatch, dashboard reset URL, ciphertext removal, and duplicate-job suppression.
34. **`skips password reset delivery when the account is disabled`** — checks current account state blocks delivery and scrubs the token.
35. **`scrubs password reset tokens after terminal delivery failure`** — checks terminal state, ciphertext removal, and truncated error storage.
36. **`blocks password reset resend while delivery is pending`** — checks pending delivery prevents a second staged token.
37. **`enforces the 60-second password reset cooldown`** — checks the cooldown boundary and versioned subsequent key.
38. **`blocks verification resend while pending and applies the 60-second cooldown`** — checks pending/cooldown suppression and versioned keys.
39. **`records poison outbox rows and continues processing the batch`** — checks invalid JSON shape/type and unknown dashboard job types fail without counting Redis push attempts.
40. **`does not claim outbox rows at the queue push attempt ceiling`** — checks the strict attempts ceiling.
41. **`schedules dashboard staged-job draining every minute`** — checks scheduler registration.
42. **`includes additional dashboard origins in CORS and Sanctum stateful domains`** — checks environment-driven origin and host expansion.

No live email service is called; notifications are faked.

## Validation performed

All required application checks ran inside the Docker `app` service.

| Command or check | Result |
| --- | --- |
| `docker compose exec app php vendor/bin/pest` | Passed: 113 tests, 780 assertions, including all 42 dashboard-auth tests. |
| `docker compose exec app php vendor/bin/pint --test app/Console/Commands/DrainDashboardStagedJobs.php app/Services/Dashboard/DashboardAuthService.php app/Jobs/Dashboard/SendDashboardVerificationEmail.php app/Jobs/Dashboard/SendDashboardPasswordResetEmail.php app/Providers/AppServiceProvider.php config/cors.php config/sanctum.php routes/console.php tests/Feature/DashboardAuthTest.php` | Passed: all 9 touched PHP files clean. |
| `docker compose exec app php -d memory_limit=512M vendor/bin/phpstan analyse` | Passed: `[OK] No errors`. |
| `git diff --check` | Passed with no output. |
| PostgreSQL/Redis connectivity and `/up` health feature tests | Passed in the full Pest run. |

## Not tested

- Real SMTP delivery and a complete browser/Next.js session flow across production subdomains were not exercised; tests fake notifications and use Laravel feature requests.
- At-least-once email delivery cannot eliminate the SMTP-accepted/`sent_at`-not-yet-committed crash window; a retry in that window may send a duplicate. This is the chosen trade-off without an idempotent mail provider.
- `dashboard:drain-staged-jobs` is scheduled every minute with overlap prevention. A crash after Redis accepts a dispatch but before PostgreSQL records `dispatched_at` can cause a duplicate dispatch; this accepted at-least-once trade-off cannot be removed without cross-store transaction support. DLQ/failed-job alerting and full Redis/PostgreSQL cross-store reconciliation remain operational follow-ups.
- Production cookie configuration depends on deployment values: set `DASHBOARD_URL` to the actual dashboard origin and `SESSION_DOMAIN` to the shared parent domain when the dashboard and API use different subdomains.
- No live payment provider, MFA, CAPTCHA, breached-password service, or email-change flow is part of T4.

## Deferred rate-limiting hardening

The current Laravel `RateLimiter::for()` definitions are retained for T4; `dashboard-reset-password` is the sole addition in this change. The following broader hardening is deferred and is not implemented here:

1. **Edge/WAF layer:** Evaluate Cloudflare or reverse-proxy rules and ASN/bot challenges; verify `TrustedProxies` so untrusted `X-Forwarded-For` values cannot spoof the client IP.
2. **Algorithm and store:** Compare Redis-backed token bucket, sliding-window, and GCRA approaches against fixed-window boundary bursts and concurrency races.
3. **Multi-dimensional and failure-aware rules:** Consider per-IP velocity caps and progressive backoff/lockouts for repeated 401s.
4. **Abuse telemetry and trade-offs:** Consider logging 429s by route, bucket, and hashed key; weigh per-email forgot-password caps against inbox-noise and denial-of-service risk.

Future verification gate: add tests for spoofed headers when untrusted, distributed email stuffing, and D-012 429 responses with `X-Request-Id`.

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

# Week 1 — T5: Merchants, teams, roles, and invitations

## Scope and completion criteria

This note records T5's multi-merchant tenancy, membership, role authorization, team management, ownership transfer, invitation lifecycle, and denial-logging behavior.

T5's requested outcome was:

1. Use a many-to-many membership model for users and merchants, with a fixed role on each membership.
2. Resolve the active merchant only by its public `mer_...` ID and prevent one merchant member from reading or changing another merchant's data.
3. Return the same D-012 404 response for a missing merchant and a merchant the authenticated user does not belong to, so tenant existence is not leaked.
4. Enforce fixed owner, admin, developer, and viewer permissions through explicit Laravel policies rather than controller role conditionals.
5. Preserve the invariant that a merchant always has at least one owner.
6. Support create, resend, accept, expire, replay, cross-merchant, and email-mismatch cases for invitations.
7. Store only invitation-token hashes on invitation records; create/explicit resend generates a token and stores its encrypted value in the outbox for delivery. Worker retries never rotate tokens.
8. Log authorization and tenant denials centrally with request context and no secret or internal-resource leakage.
9. Prove cross-tenant isolation and concurrency behavior with Pest tests.
10. Harden invitation lifecycle conflicts, owner-transfer authorization, team mutation locking, throttling, and cursor/token validation.

T5 does not enable PostgreSQL Row-Level Security. RLS remains a planned defense-in-depth follow-up in `docs/LATER.md`.

## Decisions

| Topic | Decision | Detail |
| --- | --- | --- |
| Membership | Option A: many-to-many through `merchant_user` | One `(merchant_id, user_id)` pair represents one membership. A database unique constraint prevents duplicate membership rows. |
| Membership role | Fixed PHP-backed `MerchantRole` enum | The stored values are `owner`, `admin`, `developer`, and `viewer`. Application comparisons use strict enum or `true`-flagged list comparisons. |
| Public IDs | Prefixes expose public resources only | Users use `usr_...`, merchants use `mer_...`, and invitations use `inv_...`. Internal bigint IDs are used only for database joins, locks, and session/audit ownership. |
| Merchant resolution | Route public ID plus membership lookup | `/v1/dashboard/merchants/{merchant}` resolves `{merchant}` as `mer_...`. The resolver requires the authenticated actor to belong to that merchant. |
| Tenant isolation | Application-level explicit scoping | Merchant-owned queries use `forMerchant($merchant)` or equivalent merchant ID constraints. Non-members receive 404, never 403, through `TenantAccessNotFound`. |
| Authorization | Explicit Laravel policies | `MerchantPolicy` and `MerchantInvitationPolicy` define literal abilities. `before()` returns `null` so authorization is not bypassed globally or by a magic super-role path. |
| Owner invariant | At least one owner must remain | Removing or demoting the final owner, or leaving as the final owner, is rejected. Ownership transfer demotes the prior owner to `admin` and promotes the target to `owner`. |
| Team mutation locking | Database transactions with row locks | Merchant, membership, and invitation state changes lock the relevant rows. Contested transfers and leaves use the merchant or membership as a serialization point. |
| Invitations | Separate pending and accepted lifecycle | `merchant_invitations` stores normalized email, role, a SHA-256 token hash, inviter, expiry, and acceptance time. A partial unique index permits only one pending invitation per merchant/email. |
| Invitation expiry | Seven days on create and explicit resend | An explicit resend rotates the token hash and resets expiry to now plus seven days. A worker retry does neither. |
| Invite delivery | Encrypted token in JSONB outbox payload | The invitation row stores only the SHA-256 hash. The outbox payload stores `invitation_id` and an encrypted token; the worker decrypts only to send, then removes the ciphertext after success or terminal queue failure. |
| Resend protection | Pending-delivery guard plus 60-second cooldown | Pending delivery returns `invitation_delivery_pending`; after delivery/failure, a resend inside 60 seconds of the latest outbox attempt returns `invitation_resend_cooldown` (`409`). |
| Outbox idempotency | Versioned key per logical attempt | Create/resend stage `dashboard-invitation:{invitation_id}:v{version}`. `SendDashboardInvitationEmail::uniqueId()` returns that same key so retries deduplicate while explicit resends get a new version. |
| Acceptance conflicts | Authorize identity/account, then check lifecycle | Matching-email, non-disabled users reach service lifecycle checks. Accepted/expired invitations return `409`; invalid tokens return the tenant-safe `404`. |
| Ownership transfer | Authorize before transaction; distinguish denial from race | Unauthorized callers, including demoted admins retrying an old transfer, receive `403`. Post-authorization self-transfer, existing-owner target, or concurrent ownership changes return `409`. |
| Dashboard throttling | Named Redis/cache rate limiters | Each endpoint group has a scoped key and its requested limit; throttled responses use the D-012 rate-limit envelope and retain `Retry-After` and `X-Request-Id`. |
| Cursor/token validation | Validate at the request boundary | Invitation tokens are capped at 512 characters. Blank cursors are rejected and `starting_after` / `ending_before` remain mutually exclusive. |
| Mail safety | Never use the `log` mailer for real invitation delivery | The invitation worker refuses `log` mail transport outside testing. Test-only delivery uses Laravel fakes or a custom Symfony test transport. |
| Error handling | D-012 404 for tenant or resource isolation | Unknown merchants and cross-merchant resources use `resource_missing`; role denials use `permission_denied`; state conflicts use stable `invalid_request_error` codes. |
| Central denial logging | Structured `access_control.denied` log event | Logs include request ID, actor internal user ID when authenticated, target merchant public ID when known, route/action, and an ISO 8601 UTC timestamp. No token, password, or secret is logged. |
| Database defense in depth | PostgreSQL RLS deferred | Explicit application scoping is implemented now. RLS is recorded in `docs/LATER.md` for later enabling with forced policies, tenant-context transaction scope, owner/bypass-role review, and pool-state protection. |

These decisions are T5-specific and do not change the separate authentication, payment-domain, or error-envelope decisions already recorded for T1 through T4.

## Role matrix

| Ability | Owner | Admin | Developer | Viewer |
| --- | --- | --- | --- | --- |
| View merchant, payments, and logs | Yes | Yes | Yes | Yes |
| Manage payments | Yes | Yes | No | No |
| Manage API keys | Yes | Yes | Yes | No |
| Manage webhooks | Yes | Yes | Yes | No |
| Manage merchant settings | Yes | Yes | No | No |
| View team and invite members | Yes | Yes | No | No |
| Change or remove team roles | Yes | Yes, except owner roles | No | No |
| Transfer ownership | Yes, only by the current owner | No | No | No |
| Leave the merchant | Yes, if another owner remains | Yes | Yes | Yes |

The policy code also denies owner promotion/demotion to admins and blocks any admin or lower role from removing an owner. Developers and viewers are explicitly denied team-management abilities.

## Route surface

All dashboard merchant routes require `auth:sanctum` and use `/v1/dashboard/...` because Laravel registers the API routes with the `/v1` prefix.

| Method | Route | Policy/action | Behavior |
| --- | --- | --- | --- |
| `GET` | `/v1/dashboard/merchants` | Merchant membership list | Lists only merchants the actor belongs to, ordered with public-ID cursor pagination; uses `dashboard-reads` (60/minute per user). |
| `GET` | `/v1/dashboard/merchants/{merchant}` | `MerchantPolicy::view` | Resolves the active merchant by public ID; non-members receive 404; uses `dashboard-reads`. |
| `GET` | `/v1/dashboard/merchants/{merchant}/team` | `TeamPolicy` / merchant team abilities | Lists merchant members for owner/admin actors only; uses `dashboard-reads`. |
| `DELETE` | `/v1/dashboard/merchants/{merchant}/team/me` | `MerchantPolicy::leave` | Removes the actor unless they are the final owner; uses `dashboard-team-mutations` (20/minute per user/merchant). |
| `PATCH` | `/v1/dashboard/merchants/{merchant}/team/{user}` | `MerchantPolicy::changeMemberRole` | Changes a non-owner member role; owner promotion/demotion is denied; uses `dashboard-team-mutations`. |
| `DELETE` | `/v1/dashboard/merchants/{merchant}/team/{user}` | `MerchantPolicy::removeMember` | Removes a member while preserving the last-owner invariant; uses `dashboard-team-mutations`. |
| `POST` | `/v1/dashboard/merchants/{merchant}/ownership-transfers` | `MerchantPolicy::transferOwnership` | Atomically promotes the target owner and demotes the acting owner to admin; uses `dashboard-ownership-transfer` (5/hour per user/merchant). |
| `POST` | `/v1/dashboard/merchants/{merchant}/invitations` | `MerchantPolicy::inviteMembers` | Creates a pending normalized-email invitation and stages encrypted delivery; uses `dashboard-invitation-create` (10/hour per user/merchant). |
| `POST` | `/v1/dashboard/merchants/{merchant}/invitations/{invitation}/resend` | `MerchantInvitationPolicy::resend` | Explicitly rotates the token and expiry if delivery/cooldown guards permit; uses `dashboard-invitation-resend` (3/15 minutes per user/invitation). |
| `POST` | `/v1/dashboard/merchants/{merchant}/invitations/{invitation}/accept` | `MerchantInvitationPolicy::accept` | Checks identity/account, lifecycle, membership, and token before creating one membership; uses `dashboard-invitation-accept` (10/minute per user/IP). |

Active-merchant resolution starts with `MerchantTenantResolver`, which queries the merchant by public ID and then checks the authenticated user's membership. The resolver returns `TenantAccessNotFound` for unknown and non-member IDs. That exception is rendered as D-012 `404` `resource_missing` and does not reveal whether the public ID exists.

## What was added or changed

### Database schema

`2026_12_29_000001_create_merchant_memberships_and_invitations.php` adds:

- `merchant_user` with internal `merchant_id`, internal `user_id`, string `role`, and timestamps.
- A unique `(merchant_id, user_id)` membership constraint.
- A PostgreSQL role check constraint permitting only `owner`, `admin`, `developer`, and `viewer`.
- `merchant_invitations` with public `inv_...` ID, merchant ID, normalized email, role, nullable unique token hash, inviter user ID, expiry, acceptance time, and timestamps.
- An invitation-role check constraint permitting only `admin`, `developer`, and `viewer`.
- A partial unique index ensuring at most one unaccepted invitation per `(merchant_id, email)`.
- The existing `email_outbox.payload` column is PostgreSQL `JSONB`; T5 queries `payload->invitation_id` for delivery guards, cooldown, and attempt versioning.
- Idempotent owner backfill for existing merchants.
- A migration guard that aborts if any merchant has no owner.
- Removal of the legacy `merchants.user_id` column after successful backfill.

The rollback restores a legacy nullable owner relation, selects one existing owner per merchant, then makes that column non-null and drops the invitation and membership tables.

`BackfillMerchantOwners` inserts each legacy merchant owner with `ON CONFLICT DO NOTHING`, runs twice safely in tests, and verifies every merchant has an owner before the legacy foreign key column is dropped.

### Models and enums

- `App\Enums\MerchantRole` defines the four fixed backed values.
- `User::merchants()` and `Merchant::users()` expose the many-to-many membership relationship and `merchant_user.role` pivot.
- `MerchantInvitation` holds the invitation relations and casts role, expiry, and acceptance timestamps.
- User and merchant public-ID factories use `usr_...` and `mer_...`; invitation public IDs use `inv_...`.

### Policies and services

- `MerchantPolicy` explicitly permits each read, settings, payment, API-key, webhook, team, leave, and ownership ability for the exact roles allowed.
- `MerchantInvitationPolicy` permits resend only through the existing `inviteMembers` ability and permits accept only for a non-disabled matching-email actor. Lifecycle checks remain in the service so accepted/expired invitations can return the locked `409` semantics.
- `MerchantTeamController::transferOwnership()` explicitly authorizes `transferOwnership`; `MerchantTeamService` repeats authorization before its transaction and uses post-authorization state checks for true `409` conflicts.
- `MerchantTeamService` locks the merchant before affected membership rows and checks `assertNotLastOwner()` under that lock for leave and removal.
- `MerchantInvitationService` locks the merchant and invitation for create, resend, and accept operations; create/resend mint tokens, save hashes, and stage encrypted payloads atomically.
- The tenant resolver, policy authorization, and service checks repeat membership verification at the start of mutations and after locks are acquired.

No controller contains manual role comparisons or a magical authorization call.

### Ownership and last-owner behavior

Ownership transfer is a single database transaction:

1. The controller and service authorize the actor before starting the transaction.
2. Lock the merchant row, then lock the current actor and target membership rows.
3. Require the actor to still be `owner`; a state change after authorization returns `409`.
4. Require the target to be an existing member and not the actor or an owner.
5. Demote the current owner to `admin`.
6. Promote the target to `owner`.

A demoted former owner retry is unauthorized and returns `403 permission_denied`. A caller authorized before a concurrent ownership change receives `409 ownership_transfer_conflict` after the service locks and rechecks the memberships. Removing or demoting an owner is rejected when it would leave no owner; leave and removal lock the merchant before checking the invariant. An owner may leave only while another owner remains.

### Invitation behavior

Creating an invitation:

1. Locks the merchant.
2. Reauthorizes the actor.
3. Normalizes and lowercases the email.
4. Rejects existing merchant members and duplicate pending invites.
5. Generates the raw token once, persists only its SHA-256 hash on the invitation, and sets a seven-day expiry.
6. Encrypts the raw token into the JSONB outbox payload alongside `invitation_id`, and inserts the versioned outbox row in the same database transaction.

Resending an invitation:

1. Locks the merchant and invitation and authorizes the resend.
2. Rejects accepted invitations and addresses that became member addresses.
3. Rejects an outbox row that is still pending.
4. Applies the 60-second cooldown from the newest outbox attempt; a blocked resend is a D-012 `409` with code `invitation_resend_cooldown`.
5. Generates a new token, replacing the hash and resetting expiry to seven days.
6. Stages a new outbox version containing the encrypted token.

Accepting an invitation:

1. Locks the merchant and invitation.
2. Authorizes a matching-email, non-disabled authenticated user.
3. Checks accepted state, expiry, and existing membership before comparing the token.
4. Returns `409 invitation_already_accepted` or `409 invitation_expired` for lifecycle conflicts; an invalid token returns tenant-safe `404 resource_missing`.
5. Inserts one `merchant_user` row and marks `accepted_at` in the same transaction. A concurrent violation of the unique `(merchant_id, user_id)` constraint maps to `409 recipient_already_member`.

The invitation worker validates the outbox payload under lock, decrypts the token, releases the transaction, and sends through the Mailable. It never rotates the token or changes `token_hash`; a retry uses the same token. On success it sets `sent_at` and removes `encrypted_token` from the payload. On a transport exception it logs the original exception context and rethrows it for queue retry without changing `locked_until`. The terminal `failed()` callback stores at most 1000 characters of the exception message and removes `encrypted_token` while preserving the drainer lease. `locked_until` is owned by the outbox drainer and is not a worker skip guard.

### Tenant denial and logging

All tenant misses use `TenantAccessNotFound`. Central exception rendering produces D-012 `404` / `resource_missing` and sets `X-Request-Id`. The central handler logs:

| Field | Value |
| --- | --- |
| `request_id` | Value from the generated `X-Request-Id` header |
| `actor_user_id` | Authenticated user's internal ID, or `null` |
| `target_merchant_public_id` | Known merchant public ID, or `null` |
| `action` | Route name or action name |
| `timestamp_utc` | ISO 8601 UTC timestamp ending in `Z` |

Policy denials use D-012 `403` / `permission_denied`; state conflicts use D-012 `409` / `invalid_request_error`; they do not expose internal merchant or user IDs in the response body.

## Success response contract

| Endpoint | Success shape |
| --- | --- |
| Merchant list | Stripe-style list: `object: "list"`, `data`, and `has_more`. |
| Active merchant | Merchant resource with public `id`, `object`, `created`, `livemode`, name, and membership role. |
| Team list | Member resource list with public user ID, object, created timestamp, livemode, name, email, and membership role. |
| Leave/remove | HTTP 204 with no body. |
| Role change | HTTP 200 membership/resource response. |
| Ownership transfer | HTTP 200 with public `owner_id` and transfer confirmation. |
| Invite create/resend | HTTP 201/202 invitation resource with public ID, email, role, expiry, and no token or token hash. |
| Invite accept | HTTP 200 membership response with public merchant/user IDs and role. |

Every successful and failed dashboard response keeps `X-Request-Id`, following the API foundation contract.

## T5 hardening and fixes

The following work is the final T5 hardening state; it supersedes the earlier baseline descriptions above where they differ.

### Authorization, ownership, and locking

- Ownership-transfer authorization is explicit in the controller and checked again by the service before its transaction.
- Unauthorized callers, including an admin retrying after losing ownership, receive D-012 `403 permission_denied`; no stale-retry bypass remains.
- Self-transfer, an already-owner target, or a race that changes ownership after authorization returns `409 ownership_transfer_conflict`.
- `leave()` and `removeMember()` lock the merchant before checking the last-owner invariant. An owner may leave only if another owner remains.
- The PostgreSQL membership unique constraint on `(merchant_id, user_id)` remains the final defense against duplicate membership inserts.

### Invitation lifecycle and outbox safety

- `create()` and explicit `resend()` generate the token and persist its SHA-256 hash in `merchant_invitations`; the worker never rotates the hash.
- The raw token is encrypted in `email_outbox.payload` so the worker can decrypt it for the email without putting it in the serialized job. The payload is JSONB, and the JSON-path query is covered by PostgreSQL-backed service tests.
- Each create/resend attempt uses a versioned key (`dashboard-invitation:{invitation_id}:v{version}`), identical to the job's `uniqueId()`. Pending delivery blocks resend; a completed/failed attempt also has a 60-second cooldown.
- Accept checks account/email authorization first, then accepted state, expiry, and existing membership before token comparison. Lifecycle conflicts return `409`; an invalid token returns `404`; a unique membership violation maps to `409 recipient_already_member`.
- A worker ignores future `locked_until` values because they are drainer leases. Mail exceptions are logged with their real class/message and rethrown; the catch path leaves the lease untouched.
- Successful delivery and the terminal `failed()` callback remove `encrypted_token`. The terminal error message is truncated to 1000 characters. Worker retries use the same staged token.

### Throttling and request contracts

| Limiter | Limit and key |
| --- | --- |
| `dashboard-invitation-create` | 10/hour, user ID + merchant |
| `dashboard-invitation-resend` | 3/15 minutes, user ID + invitation |
| `dashboard-invitation-accept` | 10/minute, user ID + IP |
| `dashboard-ownership-transfer` | 5/hour, user ID + merchant |
| `dashboard-team-mutations` | 20/minute, user ID + merchant |
| `dashboard-reads` | 60/minute, user ID |

Every throttle emits the standard D-012 `429 rate_limit_error` / `rate_limit_exceeded` body and retains `Retry-After` plus the generated `X-Request-Id`. Rate-limit tests use the array cache to isolate buckets.

`AcceptMerchantInvitationRequest` caps `token` at 512 characters. `MerchantListRequest` rejects empty or whitespace-only cursor values after Laravel request trimming and prohibits supplying both cursor directions. `PublicIdCursorPaginator` qualifies cursor and ordering columns with the model table, including the joined team-user query.

The T4 staged-job drainer, dashboard auth flows, CORS/Sanctum configuration, and scheduler hardening are documented in the T4 section above; T5 invitation behavior remains unchanged.

## Test coverage added

The baseline T5 implementation added 38 Pest tests across tenant isolation, invitations, concurrency, and migration backfill. The hardening follow-up extends and updates that coverage:

### Tenant isolation and authorization

1. **`returns 404 when a merchant member requests another merchants team`** — proves cross-merchant team access is not disclosed.
2. **`returns the same 404 envelope for unknown and non-member merchant ids`** — proves unknown and forbidden tenant lookups are indistinguishable.
3. **`allows a member to access the active merchant selected by public id`** — proves public-ID resolution succeeds for a member.
4. **`rejects unauthenticated access to merchant and team operations`** — proves no protected route is default-open.
5. **`enforces the complete owner ability matrix`** — proves owner access and owner-only operations.
6. **`enforces the complete admin ability matrix without owner operations`** — proves admins can manage team/API/webhook/payment/settings work but not ownership.
7. **`enforces the complete developer ability matrix`** — proves developers manage API keys/webhooks and read payment/log data but not team or settings.
8. **`enforces the complete viewer ability matrix`** — proves viewers have read-only payment/log access.
9. **`denies merchant abilities to a non-member by default`** — proves membership, not only role, is required.
10. **`prevents an admin from changing an owners role`** — proves vertical escalation to or over owner is blocked.
11. **`returns 403 for a same-merchant vertical privilege escalation`** — proves a viewer cannot create invitations.
12. **`prevents the last owner from leaving the merchant`** — proves the final-owner invariant.
13. **`transfers ownership atomically and demotes the prior owner to admin`** — proves transfer state changes together.
14. **`returns forbidden when a demoted owner retries a transfer`** — proves stale unauthorized callers receive 403 rather than bypassing authorization.
15. **`logs access-control denials with structured request context`** — proves structured fields and UTC timestamp logging.

### Invitations

16. **`stages an invitation with a hashed token and encrypted outbox token`** — proves only a hash is stored on the invitation and the outbox ciphertext corresponds to it.
17. **`rejects duplicate pending invitations with the D-012 conflict envelope`** — proves duplicate normalized email is rejected.
18. **`rejects invitations when the email already belongs to a merchant member`** — proves existing members cannot be invited.
19. **`allows authorized owners and admins to resend an invitation after delivery`** — proves resend authorization and expiry reset.
20. **`rejects resend while a previous invitation delivery is pending`** — proves overlapping resend is blocked.
21. **`rejects resending an accepted invitation`** — proves terminal accepted invitations cannot be resent.
22. **`drains invitation outbox rows to the queue without exposing token data`** — proves dispatch payload remains ID-only.
23. **`sends an invitation using a one-time token and persists only its hash`** — proves mail delivery and durable hash-only state.
24. **`refuses to send invitation tokens through the log mailer outside tests`** — proves production fail-close behavior.
25. **`retries a transient mail failure with the same invitation token`** — proves queue retries do not rotate the hash or token.
26. **`accepts an invitation for an existing user and adds exactly one membership`** — proves existing-user acceptance.
27. **`accepts an invitation for a newly registered user`** — proves invite acceptance works after account creation.
28. **`rejects an invitation when the authenticated email does not match`** — proves cross-account acceptance is blocked.
29. **`rejects an expired invitation`** — proves expiry is enforced.
30. **`rejects replaying an accepted invitation without duplicating membership`** — proves replay is single-use.
31. **`rejects using an invitation id from another merchant`** — proves an invitation cannot cross tenant boundaries.

### Concurrency and migration

32. **`serializes concurrent ownership transfers without creating multiple owners`** — proves one target wins and stale work conflicts.
33. **`serializes concurrent owner leaves so one owner remains`** — proves concurrent leave cannot remove the final owner.
34. **`serializes concurrent owner removals so one owner remains`** — proves concurrent removal keeps a valid owner.
35. **`consumes an invitation once under concurrent acceptance`** — proves replay is prevented under real PostgreSQL locking.
36. **`backfills legacy ownership idempotently before the old column is removed`** — proves rerunning backfill creates one owner row.
37. **`refuses to complete ownership migration when a merchant has no owner`** — proves migration fails instead of creating an ownerless state.
38. **`enforces unique public ids and merchant membership pairs`** — proves public-ID and membership uniqueness constraints.

### Hardening tests

- **`returns a conflict when an owner transfers ownership to themself`** — checks the self-transfer 409.
- **`returns a conflict when the ownership target already owns the merchant`** — checks the already-owner 409.
- **`allows an owner to leave when another owner remains`** — documents the permitted non-last-owner leave case.
- **`rejects whitespace-only merchant team cursors`** — checks blank `starting_after` and `ending_before`, plus mutual exclusion.
- **`paginates merchant team users through qualified joined ids`** — exercises a cursor on the joined team query.
- **`sends an invitation even when the drainer lease is in the future`** — proves the worker does not use `locked_until` as a skip guard.
- **`leaves the drainer lease unchanged after a mail failure`** — verifies the failure catch does not alter the drainer lease.
- **`preserves a truncated delivery error when the job finally fails`** — verifies 1000-character `last_error` and ciphertext removal.
- **`rejects resend during the 60-second cooldown and permits it at expiry`** — tests the cooldown boundary and conflict code.
- **`returns a 404 envelope for an invalid invitation token`** — checks invalid-token semantics.
- **`returns a membership conflict before comparing an invitation token`** — checks membership-before-token ordering.
- **`rejects invitation tokens longer than 512 characters`** — checks the request limit.
- **`rejects invitation acceptance for a disabled account`** — checks the account-status policy guard.
- **`maps a concurrent merchant membership insert to a conflict`** — exercises the unique-violation mapping.
- **`enforces the unique merchant membership constraint`** — verifies the database constraint directly.
- Six `DashboardRateLimitTest` cases cover each limiter's request limit, key scope, D-012 response, `Retry-After`, and `X-Request-Id`.

No live email provider is used in T5 tests. Mail fakes and a custom Symfony test transport provide delivery behavior.

## Validation performed

All required application checks ran inside the Docker `app` service.

| Command or check | Result |
| --- | --- |
| `docker compose exec app php vendor/bin/pest` | Passed: 103 tests, 711 assertions across the complete suite. |
| `docker compose exec app php vendor/bin/pint --test app/Jobs/Dashboard/SendDashboardInvitationEmail.php tests/Feature/MerchantInvitationTest.php tests/Feature/MerchantTenantIsolationTest.php` | Passed: all 3 touched PHP files are formatted. |
| `docker compose exec app php -d memory_limit=512M vendor/bin/phpstan analyse` | Passed: `[OK] No errors`. |
| `git diff --check` | Passed with no output. |
| PostgreSQL concurrency tests | Passed for transfer, leave, remove-owner, and invitation-acceptance races. |

## Issues encountered and their fixes

1. **The tenant resource test initially expected an unwrapped merchant JSON shape.** The test was changed to assert Laravel API Resource's `data` wrapper.
2. **The invitation create test initially expected an unwrapped invitation JSON shape.** The test was changed to assert `data.object`, `data.email`, and `data.role`.
3. **An expired-invite test delivered mail before setting the expiry.** The expiry was moved to after delivery so the test exercised an already-delivered, then expired invitation.
4. **A transient-mail test initially used Laravel `Mail::fake()`, which bypassed the custom transport.** The fake was removed and the custom fail-once Symfony transport was configured.
5. **Concurrency waiting logic could read stale PostgreSQL lock-waiter counts.** The test holder now clears the PostgreSQL snapshot and waits until both workers reach lock waiting or one worker exits.
6. **Filtered Laravel collections retained array gaps after filtering conflict codes.** Concurrency assertions now call `values()` before comparing the resulting code array.
7. **PHPStan could not infer dynamic database row properties, pivot types, and resource casts.** Typed row shapes, model PHPDoc properties, database assertions, and explicit casts were added.
8. **PHPStan inferred the custom mail transport text body as a resource or non-string value.** The test transport now casts `getTextBody()` to a string before storing the captured message.
9. **Pest backfill tests used an incorrect global `RuntimeException` import.** The test now relies on the intended `RuntimeException` namespace used by the implementation.
10. **A stale ownership retry could pass an authorization bypass.** The retry bypass was removed; authorization now produces 403, while post-authorization ownership races retain the 409 conflict.
11. **Worker retries previously minted and persisted a replacement invitation token.** Token generation moved to create/explicit resend, with the raw value encrypted in the outbox so retries send the same token.
12. **The worker treated a future drainer lease as a delivery skip condition and cleared the lease after mail errors.** The skip guard and catch-path lease mutation were removed; `locked_until` remains drainer-owned.
13. **The custom 429 renderer discarded limiter headers.** The D-012 throttle response now preserves the exception headers, including `Retry-After`, while `RequestId` adds `X-Request-Id`.
14. **The cursor validator used an unsupported `prohibited_with` rule name.** It now uses the installed Laravel validator's `prohibits` rule, and required cursor fields reject whitespace after request trimming.
15. **Terminal queue failures could leave the encrypted token in the outbox.** The `failed()` callback now removes `encrypted_token` in the same transaction that records the terminal failure and truncated error.

## Not tested

- PostgreSQL RLS is documented but not enabled or exercised.
- Real SMTP delivery is not exercised; only fakes and a custom Symfony transport are used.
- Rate-limit behavior is tested with isolated array-cache state; a production Redis load/concurrency test was not performed.
- The unique-violation mapping is tested with a deterministic PostgreSQL conflict injection; a separate process racing an unrelated membership writer was not exercised.
- Browser-level redirection or frontend invite-link UX is not part of T5.
- API-key, webhook, payment, and full settings authorization are implemented in policy matrix paths but are not attached to separate T5 resource controllers because those resource surfaces are not part of this task.
- A real load test of cross-merchant traffic was not performed.
- Deployment alerting for repeated invitation delivery failure, stale outbox rows, and denial-log volume remains operational follow-up.

## Pseudocode walkthrough

```text
Authenticate the dashboard request through Sanctum.
Resolve the route merchant public ID to the internal merchant row.
Require the authenticated user to have a merchant_user membership.
If the merchant or membership is missing, throw TenantAccessNotFound and render 404 resource_missing.
Run explicit policy authorization; unauthorized callers receive 403 and a structured denial log.
For ownership transfer, lock the merchant and memberships, recheck state, then transfer or return the correct 409 conflict.
For leave/removal, lock the merchant before checking that at least one owner will remain.
For invite create/resend, generate a token, save its hash, encrypt it into a versioned outbox payload, and enforce pending/cooldown guards.
For invite acceptance, authorize identity/account, check accepted/expired/member state, verify the token, insert membership, and mark accepted atomically.
The worker decrypts and sends the staged token outside its transaction; retries reuse it and success/terminal failure scrub its ciphertext.
Apply the route-specific user/merchant/invitation/IP throttles and preserve D-012, Retry-After, and X-Request-Id responses.
```

# Week 1 — T6: API keys and `/v1` key authentication

## Scope and completion criteria

This note records the T6 key-management and authentication work, its approved contracts, persistence and recovery behavior, tests, validation, and remaining confirmations. T6 builds on the T5 merchant membership and `manageApiKeys` policy; it does not change T1-T5 behavior.

T6's requested outcome was:

1. Let authorized merchant owners, admins, and developers create, list, revoke, and rotate API keys.
2. Reveal a new key only in its successful create or rotate response; never return it from later reads, list, or revoke.
3. Store only an HMAC-SHA256 digest, its pepper version, and non-secret lookup data for authentication.
4. Enforce strict test/live separation and fail-closed route-scope checks on `/v1` key-authenticated requests.
5. Support cursor-paginated key lists with stable ordering and D-012 errors.
6. Make key create and rotate idempotent, including safe replay of the encrypted one-time-secret response.
7. Rate-limit failed key authentication, key-management mutations, and key/list traffic with D-012 responses.
8. Audit rejected credentials without logging raw keys or key hashes.

## Decisions

| Topic | Decision | Detail |
| --- | --- | --- |
| Secret-key prefixes | Mode-explicit prefixes | Full keys use `sk_test_` / `sk_live_`; restricted keys use `rk_test_` / `rk_live_`. Key records use public `key_...` IDs. |
| Secret generation and storage | One-time plaintext reveal; HMAC at rest | Generate 32 random bytes, encode as base64url, and prepend the mode/type prefix. Persist only the HMAC-SHA256 digest, pepper version, lookup prefix, and last four characters. |
| Pepper rotation | Version every stored digest | New keys use the configured current pepper version. Authentication looks up the candidate's recorded version. Keep old version secrets configured while keys using them remain valid. |
| Full versus restricted scopes | Full keys have `*`; restricted scopes are explicit | Full secret-key requests omit `scopes` and receive `['*']`. Restricted keys require at least one supported scope; currently supported values are `payments:read` and `payments:write`. Restricted keys cannot request `*`. |
| Test/live separation | Strict match, fail closed | Resolve livemode from a route resource carrying a `livemode` attribute or from request input. Missing/invalid context is rejected; a mode mismatch is forbidden. |
| Live-key policy | Owners can create live keys immediately | T6 adds no KYC/approval gate. A future live-key policy hook is recorded in `docs/LATER.md`. |
| Rotation | 24-hour overlap by default, immediate revocation on compromise | Normal rotation sets the old key's expiry to now plus 24 hours, except it preserves an earlier expiry. Immediate rotation revokes the old key. Revoked or expired keys cannot be rotated. |
| Idempotency | PostgreSQL record scoped to merchant, mode, method, and path | Store a digest of the `Idempotency-Key`, canonical payload hash, status, claim/lease data, response status, and encrypted response. Retention is 24 hours; in-progress lease is 30 seconds. |
| Idempotency atomicity | Keep key operation and saved response atomic | The selected behavior keeps key mint/rotation and encrypted response persistence in the same database transaction. This prevents committing a key while losing its only plaintext secret. |
| Active idempotency conflict reads | Do not lock active rows just to return a conflict | A competing request reads an unexpired claim without waiting for the owner's operation lock, then returns `409 idempotency_key_in_progress`. Stale/partial recovery still takes a short row lock and rechecks the record. |
| Dashboard throttling | Separate mutation and read/traffic buckets | Create/rotate/revoke use merchant + actor identity. The key-list route uses `api-key-traffic`, whose dashboard fallback is keyed by merchant + actor. |
| IP allowlists | Deferred | Future enforcement must resolve client IP only through explicitly trusted proxy CIDRs; arbitrary forwarded headers are not trusted. Recorded in `docs/LATER.md`. |
| Per-merchant active-key cap | Not implemented | No threshold or cap behavior was specified. Do not invent a limit; defer until product defines the count and how revoked, expired, and rotating keys count. |

These are T6 decisions and do not alter D-012 or D-013 in `research/DECISIONS.md`.

## Route surface and authorization

Laravel mounts `backend/routes/api.php` at `/v1`. The key-management routes are inside the existing Sanctum-authenticated dashboard group:

| Method | Route | Behavior | Limiter |
| --- | --- | --- | --- |
| `POST` | `/v1/dashboard/merchants/{merchant}/api-keys` | Create a full or restricted key; requires `Idempotency-Key`; successful response is `201` and includes the new secret once. | `dashboard-api-key-mutations` |
| `GET` | `/v1/dashboard/merchants/{merchant}/api-keys` | Return key resources without secrets, with `limit`, `starting_after`, `ending_before`, and `has_more`. | `api-key-traffic`, using its dashboard merchant/actor fallback |
| `DELETE` | `/v1/dashboard/merchants/{merchant}/api-keys/{api_key}` | Revoke immediately; response omits the secret. Repeating revocation is safe. | `dashboard-api-key-mutations` |
| `POST` | `/v1/dashboard/merchants/{merchant}/api-keys/{api_key}/rotate` | Rotate with overlap by default or immediate cutover; requires `Idempotency-Key`; successful response reveals the replacement secret once. | `dashboard-api-key-mutations` |

`ApiKeyController` resolves the active merchant through `MerchantTenantResolver`, checks `manageApiKeys`, and delegates lifecycle work to `ApiKeyService`. Creation, rotation, and revocation also authorize under the service's merchant lock. T5's role matrix grants API-key management to owners, admins, and developers; viewers are denied.

The list route's limiter name is shared with key-authenticated `/v1` traffic. Its configured fallback distinguishes dashboard traffic by merchant and actor, while authenticated-key traffic is distinguished by merchant and key public ID. No existing dashboard limiter behavior was changed.

## Persistence

`2027_01_01_000001_create_api_keys_and_idempotency_tables.php` creates two PostgreSQL tables.

### `api_keys`

- Internal bigint primary key and unique public `key_...` ID.
- Merchant foreign key cascades on merchant deletion. `created_by` references `users` with `restrictOnDelete()`.
- Key name, type (`secret` or `restricted`), boolean `livemode`, scopes JSONB, and timestamps.
- Non-secret lookup fields: prefix and four-character suffix.
- `secret_hash` stores the 64-character HMAC-SHA256 hex digest; `pepper_version` identifies the configured HMAC key.
- Optional `last_used_at`, `expires_at`, and `revoked_at`.
- A check constraint restricts `key_type` to `secret` and `restricted`.
- Lookup index on `(lookup_prefix, last_four)` and stable-list index on `(merchant_id, livemode, created_at, id)`.

There is no active-key-count constraint. Secret values and hashes are not included in the API-key resource; only create and rotate construct a resource with the just-generated plaintext secret.

### `api_idempotency_records`

- Merchant and livemode, HTTP method and path, SHA-256 digest of the idempotency key, and canonical request-payload hash.
- Status, claim token, lease expiry, response status, encrypted response body, 24-hour expiry, and timestamps.
- Unique scope index on `(merchant_id, livemode, method, path, key_digest)` prevents duplicate records for one idempotency scope.
- A check constraint permits only `in_progress` and `completed`.

The record stores the encrypted serialized response, not plaintext response content. This allows an authorized replay to return the same create/rotate secret without persisting it in `api_keys`.

## Key creation, lookup, and lifecycle

### Creation and one-time reveal

`CreateApiKeyRequest` validates name, boolean livemode, key type, optional/required scopes by type, and the idempotency header. Scope lists are sorted before hashing so equivalent scope order produces the same canonical payload. Secret keys receive `['*']`; restricted keys must supply an allowlisted scope.

`ApiKeyService::create()` locks the merchant, authorizes `manageApiKeys`, generates the prefixed secret, stores its HMAC and lookup metadata, and returns both the model and plaintext to the controller. The controller serializes the plaintext only in the successful create response. List, revoke, and subsequent resource reads do not carry a secret.

### Secret lookup and pepper versions

`findBySecret()` parses only a recognized static mode/type prefix, then queries by that prefix and the final four characters. It iterates every candidate in stable internal-ID order and verifies HMAC values with `hash_equals`; a prefix/suffix collision does not stop candidate checking at the first mismatch.

If a candidate's `pepper_version` has no corresponding configured secret, the service logs `api_key.pepper_version_missing` with the public key ID and version, then continues to later candidates. It does not log the supplied secret or stored hash. New-key issuance still fails explicitly if the configured current pepper is missing.

### Revocation and rotation

- Revocation locks the merchant and key, sets `revoked_at`, and is safe when repeated.
- Normal rotation locks the merchant and old key, verifies it is active, and sets its expiration to 24 hours from now unless an existing expiration is sooner. It creates a replacement with the same name, type, mode, and scopes.
- Immediate rotation marks the old key revoked before creating the replacement within the transaction.
- Expired or revoked keys are rejected for rotation. Their state is not revived or extended.
- `recordUse()` uses `Cache::add()` with a one-minute TTL. Only a request that acquires that cache key updates `last_used_at`, avoiding a database write on every authenticated request.

## `/v1` authentication and scope enforcement

`api.key` is the middleware alias for `AuthenticateApiKey`; `api.scope` aliases `EnsureApiKeyScope`. The middleware:

1. Checks the failed-auth IP limiter before lookup.
2. Reads the Bearer token and resolves all lookup candidates using the configured pepper version and constant-time HMAC comparison.
3. Rejects invalid, revoked, or expired credentials and logs safe usage metadata.
4. Resolves the request livemode from a route model with a `livemode` attribute, otherwise from request input.
5. Fails closed if mode context is absent/invalid, and rejects a key/request mode mismatch.
6. Sets `api_key`, `api_key_livemode`, and `api_key_merchant` request attributes, throttles `last_used_at` writes, and passes control to the route.

`EnsureApiKeyScope` requires at least one declared route scope and denies missing key attributes, empty scopes, or a key without the required scope. `*` grants a full key's route access; restricted creation rejects it.

No production payment/resource endpoints were present to attach these aliases to during T6. Middleware and scope enforcement are exercised through test-only `/v1/__test/...` routes; future `/v1` resource routes must attach the key, scope, and traffic middleware explicitly.

## Cursor pagination and errors

API-key lists order by `created_at DESC, id DESC`; internal ID is the deterministic tie-breaker. Public `key_...` IDs are used as cursors. `starting_after` walks toward older entries; `ending_before` walks toward newer entries and reverses the selected page back to response order. Both cursor parameters are mutually exclusive. The limit defaults to 20 and is bounded from 1 to 100.

Unknown cursors raise `InvalidApiCursor` and render the D-012 `400 invalid_request_error` envelope with `code: invalid_cursor` and the corresponding cursor parameter. The `ending_before` test covers `has_more: true` when more newer results remain beyond the returned page.

`RequestId` is prepended in `bootstrap/app.php`. It assigns a request ID attribute, logs the ID, and adds `X-Request-Id` to responses, including API-key errors and replay responses. Throttled responses retain `Retry-After` and use the D-012 `429 rate_limit_error` envelope.

## Idempotency behavior and latest recovery hardening

Create and rotate require `Idempotency-Key`. The service scopes a key by merchant, livemode, method, and path; it stores only the SHA-256 digest of the supplied idempotency key. A canonical payload hash rejects reuse with a different payload as `409 idempotency_key_mismatch`.

The lifecycle is:

1. Insert or find an `in_progress` claim with a random claim token, a 30-second lease, and 24-hour retention.
2. For the owning request, lock the idempotency record and verify token and payload.
3. Execute key create/rotation and persist the encrypted serialized response plus status as `completed` in the same transaction.
4. For a completed matching request, decrypt and validate the saved JSON, return the recorded status/body, and set `Idempotent-Replayed: true`.
5. For a live matching claim, return `409 idempotency_key_in_progress`; different payloads return the mismatch conflict.
6. Recover stale claims only after re-locking and rechecking the record. If a valid response body and status were partially saved, promote them to completed only when the lease is no longer active.

The latest T6 follow-up reordered `recoverClaim()`: after claim-token, expiry, and payload checks, it returns an already-completed record first, then rejects an active lease, and only then promotes a partial response. This prevents an active worker's partial fields from being replayed prematurely. The focused test first proves that a live lease remains `in_progress`, then expires the lease and proves recovery replays the saved response.

The operation and saved response remain atomic by the selected decision. Moving the callback outside the transaction without durable outcome/reconciliation support could commit a key and lose its one-time plaintext response, then allow a stale retry to mint another key. The active-claim read path is non-locking so a concurrent requester can receive its 409 without waiting on the owner's transaction.

Empty or non-JSON decrypted response bodies fail closed through the sanitized API error path; they are not treated as a successful response or silently replaced by a new operation.

## Rate limits and audit metadata

| Limiter | Limit and identity | Applied to |
| --- | --- | --- |
| `api-key-auth-failures` | 5/minute per client IP | Invalid, revoked, or expired credentials and livemode mismatches |
| `dashboard-api-key-mutations` | 10/hour per merchant + actor | Create, rotate, and revoke |
| `api-key-traffic` | 60/minute per merchant + authenticated key; dashboard fallback 60/minute per merchant + actor | Key-authenticated API traffic and dashboard key listing |

Authentication failure logs include key public ID when known, merchant public ID when known, livemode, request ID, route/action, UTC timestamp, and a reason. Raw keys and hashes are excluded. Missing/invalid livemode context currently raises a validation error before `recordFailure()` and does not create a dedicated `api_key.authentication_failed` event or increment the failed-auth bucket; the general request-ID middleware still logs the request ID.

### Named limiter cache keys in feature tests

The merchant-team `GET /v1/dashboard/merchants/{merchant}/team` route uses `throttle:dashboard-reads`. Its named limit is configured with the logical key `dashboard-reads:{userId}`, but Laravel's named throttle middleware hashes the limiter name concatenated with that key before storing it. The actual rate-limit bucket is therefore `md5('dashboard-reads' . 'dashboard-reads:{userId}')`; clearing only the unhashed logical key leaves the bucket untouched.

CI and `phpunit.xml` configure `CACHE_STORE=redis`, and no separate `cache.limiter` store is configured, so the rate limiter uses Redis. Flushing or selecting the array cache does not clear that Redis bucket. `MerchantTenantIsolationTest` now clears the actual hashed bucket through the `RateLimiter` instance before making its access-denial request. This is test-only isolation; it does not change the production limiter or the 60-requests-per-minute assertion in `DashboardRateLimitTest`.

## Test coverage added

`backend/tests/Feature/ApiKeyTest.php` contains 31 API-key feature tests. PostgreSQL is used through the Docker `app` service, and the concurrency cases use separate processes/connections where needed.

### Creation, permissions, and replay

1. **`creates a full key and reveals its secret only in the create response`** — checks prefix, hash-at-rest, one-time response field, and secret-free later reads.
2. **`requires explicit scopes when creating a restricted key`** — rejects absent scopes and accepts a supported read scope.
3. **`accepts supported restricted scopes and rejects unsupported scopes and wildcard`** — accepts `payments:write`, rejects unknown values and `*` for restricted keys.
4. **`allows owners to create live keys without a KYC gate`** — documents the approved no-gate T6 policy.
5. **`applies the existing API key management roles`** — allows owner/admin/developer and denies viewer.
6. **`replays a create request without minting another key or storing plaintext`** — confirms encrypted persistence, replay marker, stable resource/secret, and fresh request ID.
7. **`rejects empty and non-JSON saved idempotency responses`** — checks fail-closed handling for corrupt decrypted replay bodies.
8. **`recovers a partial idempotency response with a saved status and body`** — verifies active-lease 409 without promotion, then stale-lease recovery and replay.
9. **`rejects an idempotency key reused with a different payload`** — returns `idempotency_key_mismatch` without a second key.
10. **`replays a rotation request without creating another replacement key`** — checks encrypted replay of the replacement secret and no duplicate rotation.
11. **`rejects an in-progress idempotency key and recovers a stale claim`** — rejects a current claim and permits stale-lease recovery.
12. **`creates one key when matching requests race on the same idempotency key`** — separate workers produce one key under concurrent same-key requests.
13. **`returns an in-progress conflict while a matching idempotent operation is running`** — a held operation returns 409 to a concurrent request and creates one key.

### Lifecycle and cursor pagination

14. **`rotates a key with a 24-hour overlap and rejects expired or revoked keys`** — checks expiry, immediate state, and inactive-key rejection.
15. **`revokes a key immediately and keeps repeated revocation safe`** — verifies idempotent revocation and subsequent auth rejection.
16. **`lists keys with stable internal ID tie-breaking and public ID cursors`** — covers stable ordering and both cursor directions.
17. **`sets has_more for ending_before pages with additional newer keys`** — verifies the backward-page `has_more` case.
18. **`returns a D-012 invalid cursor error for an unknown API key cursor`** — checks `invalid_cursor`, parameter, and request ID.
19. **`rejects conflicting API key cursors and invalid list limits`** — checks mutually exclusive cursors and the limit ceiling.

### Authentication and scopes

20. **`authenticates all matching prefix candidates with the configured pepper`** — exercises prefix/last-four collisions and verifies the matching candidate.
21. **`skips an API key candidate whose pepper version is not configured`** — verifies safe error logging, continuation, and successful later candidate matching.
22. **`verifies existing keys with their recorded pepper version`** — authenticates a key using a non-current configured version.
23. **`rejects mode mismatches and unresolved livemode context`** — checks strict separation and fail-closed missing context.
24. **`resolves livemode from the request body on collection routes`** — exercises request-body mode resolution.
25. **`fails closed when the key does not have the route scope`** — allows a declared scope and rejects missing scope.
26. **`audits invalid expired and revoked keys without logging credentials or hashes`** — verifies safe audit fields for invalid/inactive secrets.

### Throttling and usage writes

27. **`limits failed API key authentication by IP and returns retry and request IDs`** — checks D-012 `429`, `Retry-After`, and `X-Request-Id`.
28. **`limits dashboard API key mutations per merchant and actor`** — checks mutation identity, limit, and isolation.
29. **`limits dashboard key lists per merchant and actor`** — checks list throttling and merchant separation.
30. **`limits API key-authenticated traffic per key and merchant`** — checks per-key traffic isolation.
31. **`does not update last_used_at on every concurrent key-authenticated request`** — verifies the one-minute cache gate.

No live payment provider or external API is called by these tests.

## Files changed for T6

### API-key implementation

- `backend/database/migrations/2027_01_01_000001_create_api_keys_and_idempotency_tables.php` — key and idempotency persistence, indexes, foreign keys, and checks.
- `backend/app/Models/ApiKey.php` — relations, scopes, and casts including boolean `livemode`.
- `backend/config/api_keys.php` and `backend/.env.example` — current pepper version and environment-provided pepper values; actual pepper secrets are not documented here.
- `backend/app/Services/ApiKeys/ApiKeyService.php` — mint, lookup, constant-time verification, lifecycle transactions, cursor ordering, and last-use throttling.
- `backend/app/Services/ApiKeys/IdempotencyService.php` — claim/replay lifecycle, conflict handling, encryption, partial-response recovery, and JSON validation.
- `backend/app/Http/Controllers/Dashboard/ApiKeyController.php` — endpoint orchestration and one-time secret response.
- `backend/app/Http/Requests/Dashboard/ApiKeyListRequest.php`, `CreateApiKeyRequest.php`, and `RotateApiKeyRequest.php` — input and scope validation.
- `backend/app/Http/Resources/Dashboard/ApiKeyResource.php` — secret-free resource shape with optional secret only for create/rotate.
- `backend/app/Http/Middleware/AuthenticateApiKey.php` and `EnsureApiKeyScope.php` — Bearer auth, mode/lifecycle checks, audit metadata, and fail-closed scope enforcement.
- `backend/app/Exceptions/InvalidApiCursor.php` — D-012 invalid-cursor mapping.
- `backend/routes/api.php`, `backend/bootstrap/app.php`, and `backend/app/Providers/AppServiceProvider.php` — routes, middleware aliases, exception/rate-limit integration.

### Tests and deferrals

- `backend/tests/Feature/ApiKeyTest.php` — lifecycle, idempotency, collision, mode/scope, audit, pagination, rate, and concurrency cases.
- `backend/tests/Support/run_api_key_idempotency_action.php` — separate-process concurrency worker.
- `docs/LATER.md` — defers trusted-proxy-aware API-key IP allowlists and adds a future live-key KYC/approval policy hook.

## Validation and current state

All PHP checks were run inside the Docker `app` service.

| Command or check | Result |
| --- | --- |
| `docker compose exec app php vendor/bin/pest` | Passed after the `recoverClaim()` ordering and named-limiter test-isolation follow-ups: 151 tests, 1,164 assertions. |
| `docker compose exec app php vendor/bin/pest tests/Feature/ApiKeyTest.php` | Passed after the latest follow-up: 31 tests, 346 assertions. |
| `docker compose exec app php -d memory_limit=512M vendor/bin/phpstan analyse` | Passed after the latest follow-up: `[OK] No errors`. |
| `docker compose exec app php vendor/bin/pint --test app/Services/ApiKeys/IdempotencyService.php tests/Feature/ApiKeyTest.php` | Passed after the latest follow-up: both touched PHP files are formatted. |
| `git diff --check` | Passed after the latest follow-up with no output. |

The full Pest suite was rerun after the active-lease recovery-order and named-limiter isolation fixes. PHPStan, Pint, and the focused API-key suite results above predate only the later test-isolation and documentation changes.

## Remaining confirmations and not tested

- **Transaction duration:** The selected A decision keeps the key operation and encrypted response in one transaction to avoid an orphaned key, lost one-time secret, or duplicate mint after a crash. A future change that moves operations outside this transaction needs an approved durable outcome/reconciliation design.
- **Missing-livemode telemetry:** Missing mode context is a validation failure but is not separately logged/rate-counted by `AuthenticateApiKey`. Decide whether this context error needs a dedicated audit event or should remain distinct from credential failures.
- **Per-merchant active-key cap:** No cap is currently enforced. Define a product limit and whether expired, revoked, and grace-period keys count before adding one; deferring avoids an invented threshold.
- **Production resource routes:** T6 installs the middleware aliases but there were no production payment/resource routes to protect yet. Test-only routes verify authentication, mode, and scopes; future `/v1` business routes still need explicit middleware.
- **IP allowlists:** Not implemented; trusted proxy CIDR configuration and forwarded-header handling remain deferred in `docs/LATER.md`.
- **Live-key KYC/approval gating:** Not implemented by design; owners can issue live keys until a future policy hook is specified.
- No live provider/API integration, deployment migration against production data, or load test was performed.

## Pseudocode walkthrough

```text
Dashboard actor authenticates with Sanctum and resolves a merchant by public ID.
Authorize manageApiKeys for the actor and merchant.
For create/rotate, claim the merchant/mode/method/path/idempotency-key scope and compare canonical payload hashes.
Replay a completed matching response; reject a mismatched payload or active claim with the appropriate 409.
For create/rotate, lock the idempotency row, mint/rotate the key in the same transaction, encrypt the response, and mark the claim completed.
For revoke, lock the merchant and key, mark the key revoked, and return a resource without the secret.
For authentication, parse the mode/type prefix, query prefix + last four, and hash_equals every candidate using its recorded pepper.
Log missing pepper mappings safely and continue candidate lookup; reject invalid, expired, revoked, missing-mode, or mode-mismatched credentials.
Require explicit route scopes and throttle the request; update last_used_at only after the cache interval elapses.
List resources in deterministic created_at/id order with public key cursors and D-012 errors for invalid cursors.
Return D-012 error envelopes and preserve Retry-After and X-Request-Id on throttled, failed, and replayed responses.
```
