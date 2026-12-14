# Git workflow

Model: trunk-based. `main` always works. All work goes through short-lived branches and pull requests.
Turn on branch protection for `main` in GitHub: require a pull request and green CI.

## Branches
- One branch per task. Name: `<type>/<short-description>`, lowercase with hyphens (example: `feat/idempotency-keys`).
- Allowed types: `feat`, `fix`, `test`, `docs`, `chore`, `refactor`.
- Keep branches short-lived (days, not weeks). Start each branch from the latest `main`.

## Commits (Conventional Commits)
Format: `<type>(<scope>): <subject>`
- **Subject:** imperative, lowercase, no period, 72 characters or fewer (example: `add idempotency key table`, not `added idempotency key table`).
- **Scope:** optional. Use the module name: `auth`, `keys`, `payments`, `wallet`, `webhooks`, `routing`, `fraud`, `ci`, `api`.
- **Body (optional):** explain why, not what. Wrap at 72 characters.
- **Footer:** `Closes #<number>` when completing an issue.
- **Types:** `feat` (new behavior), `fix` (bug fix), `test` (tests only), `docs`, `chore` (tooling or config), `refactor` (no behavior change).
- **Breaking change:** add `!` after the type or scope (example: `feat(api)!: rename amount_minor to amount`).
- Small intermediate commits on a branch are fine. Keep tests passing.

## Pull requests
- Open one PR per task, when the branch is ready for review.
- Use Conventional Commits format for the PR title. Fill out the PR template.
- Make sure CI and local checks (`pest`, `pint`, `phpstan`) are green before merging. Never force-push to or commit directly to `main`.
- Squash-merge into `main` using the PR title, so `main` has one clean commit per task. Then delete the merged branch.

## Who does what
- You run all git commands. The agent never runs `git commit`, `git push`, or `git merge`, and never touches `main`.
- The agent can draft a commit message or PR description when you ask.

## Releases
- Tag milestones with semantic versions: `v0.1.0` for the foundation, `v0.2.0` for payments, and so on.
- Keep `CHANGELOG.md` from the first tag, in the Keep a Changelog format.

## Secrets and data
- Never commit `.env`, API keys, provider secrets, webhook secrets, or real customer data. Keep secrets in environment variables. Commit only `.env.example`.
