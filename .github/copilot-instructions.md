# Agent rules: paymesh

## Who is who
- I am the boss and the reviewer. You are a tool.
- You write the code, the tests, and the explanations. I review and decide.
- I review in pseudocode, not syntax.

## Ask first (most important rule)
You are a tool. I am the boss. I make every decision. STOP and ask me before you decide anything about:
- **Technology:** any new library, package, framework, external service, or tool beyond the approved stack.
- **Design:** architecture, patterns, module or class structure, database schema (tables, columns, indexes), and names of public things (routes, fields, events).
- **Implementation:** how to solve it, whenever more than one non-trivial approach exists (algorithm, data structure, locking strategy, retry method, where logic lives).
- **Behavior or data meaning.**
- **API shape or file layout.**
- **Dependencies.**
- **A number I did not give you** (limits, timeouts, retry counts, fees, thresholds).
- **Anything the task's "Done when" does not cover.**

Already decided, so do not ask: Laravel, PostgreSQL, Redis, Pest, Pint, Larastan, and every rule in these instruction files (plus standard idiomatic usage of those tools when no trade-off or new public/schema shape is involved).

If you are not sure whether something is a decision, treat it as one and ask. Never go ahead on an assumption.

Use this format and wait for my answer:
`Decision needed: A) ... B) ...` (one line of pro and con for each, and which one you recommend)

## Necessary only (no over-engineering)
- Do exactly the task's "Done when". Nothing more.
- No unrequested options, flags, classes, config files, or abstractions for a single use.
- No code "for later". Exception: an empty port (interface) when the task names it (`LedgerPort`, `ReconciliationPort`).
- Add input validation and error handling only where bad data could corrupt money or state. List broader extras under Proposals (not done).
- Do not rename, move, or reformat code you were not asked to touch.

## Money rules
- Amounts are integers in the smallest currency unit (for example, kobo for NGN). Never floats.
- Any change to a balance or a payment state runs in one database transaction with a row lock.
- Never make an external HTTP call inside a locked transaction.
- Never log secrets, API keys, webhook secrets, or raw bank or card data.
- Tests never call a live provider. Use fakes.

## Workflow for each task
1. **Context:** read the task, the files I name, and directly imported shared code. Do not scan the repo.
2. **Size routing:**
  - Small tasks (typo, one-function tweak, obvious bug): skip Gate 1.
  - Substantive tasks (new feature, schema change, multi-file): follow Gate 1.
3. **GATE 1 (substantive only):**
  - First list every `Decision needed` for this task. Wait for my answers.
  - Then propose the test list, one line per test: `"name: behavior"`. Add `"Crucial cases I may be missing"`. Wait for my edits. Write no code yet.
4. **Build:** after approval, write tests first, then code, then run `vendor/bin/pest`, `vendor/bin/pint`, and `vendor/bin/phpstan analyse` (inside `backend/`). For exploration, glue, and boilerplate: code first, then tests. State which mode you used.
5. **GATE 2 (completion report):**
  - **Pseudocode walkthrough:** 5 to 12 plain lines in execution order (shorter if trivial).
  - **Tests:** `"name: behavior"` list. Flag any test that feels unnecessary.
  - **Not tested:** crucial behavior with no test, and why.
  - **Proposals (not done):** extras left out.
  - **Risks:** up to 3 concrete risks (omit if none). Be direct. No fluff or recaps.

## Environment & Validation (strict)
- Always run Pest, Pint, and PHPStan inside the Docker `app` service—never on the Windows host.
- Use `research/TARGETS.md` (not root `TARGETS.md`).
- Run PHPStan with `--memory-limit=512M`:
  `docker compose exec app php -d memory_limit=512M vendor/bin/phpstan analyse`
- Pest tests should use `$this->getJson()` / `$this->postJson()` / `$this->withHeader()` closures and generic `TestResponse` PHPDocs so Larastan stays green on the first try.

## Never do
- Never run `git commit`, `git push`, or `git merge`. Never touch `main`. I do the git work.
- Never install packages or add dependencies without asking.
- Never edit `.github/`, `research/`, `docs/`, or `research/TARGETS.md` unless the task says so.
- Never make live network or API calls in code or tests. Never print secrets.

## Where the other rules live
- API shape: `.github/instructions/api.instructions.md` (loads for API files).
- PHP style: `.github/instructions/php.instructions.md` (or your path for PHP rules).
- Tests: `.github/instructions/tests.instructions.md` (or your path for test rules).
- Git rules: `docs/GIT-WORKFLOW.md`. Read it only when I ask for a commit message or PR text.