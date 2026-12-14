# Review guide

## Pick a tier before you review
- **T1:** anything that moves money or changes a payment or withdrawal state. Also idempotency, auth, API keys, signature checks.
- **T2:** endpoints, provider adapters, jobs, queries.
- **T3:** UI, docs, config, tooling.

## Gate 1: the test list (substantive tasks)
Read the agent's test list. Add the crucial cases it missed. Only then let it write code.

## Gate 2: the walkthrough (after tests and code pass)
Read the pseudocode walkthrough first, then check the code against it:
- **T1 tasks:** check every walkthrough step against the code. Be able to redraw the flow on paper.
- **T2 tasks:** check the walkthrough, inputs and outputs, and tests. Skim the internals.
- **T3 tasks:** run it yourself and verify it works end to end.

Then check the tests:
- Does each assertion test something that can actually fail?
- Is there a test for every observable requirement in "Done when"?
- Are the "Not tested" gaps acceptable?

## Is it over-engineered? (4 questions)
1. Does "Done when" need this? If not, remove it.
2. Is there an abstraction, flag, or config with only one use? If yes, remove it.
3. Would the code be shorter with the same behavior? If yes, shorten it.
4. Is it an unrequested extra the agent should have proposed instead? Remove it and put it in `docs/LATER.md`.

## Is it under-engineered? (3 questions)
1. Can it silently produce a wrong balance, a duplicate credit, or a wrong amount unit? Add a test.
2. Are bad inputs rejected with a clear error where "Done when" requires it?
3. Can it run from a clean checkout using the documented commands?

## Stop rules (prevent endless review loops)
- Cap review at 2 rounds per task. After round 2, merge, or cut and shrink the task.
- Only these are blocking findings:
  - (a) a wrong result for a concrete input
  - (b) money or state corruption (double credit, lost update, invalid transition)
  - (c) a secret or security problem
  - (d) a miss against "Done when"
- Put everything else in `docs/LATER.md`. Do not let it block the merge.
- If a function cannot be explained in 30 seconds, run Prompt 4 (Explain) from `docs/PROMPTS.md`. If it is still unclear, the task was too big.

## After the merge
Write 2 to 3 lines in your own words on the PR. Share the task report if needed.
