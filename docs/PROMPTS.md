# Prompts

Copy, fill the brackets, paste. Keep tasks small and name the files, so the agent does not scan the repo.

## Prompt 1: Start a task
```
Task: [paste the issue]
Files to read: [list]
Follow .github/copilot-instructions.md. This is a [substantive / small] task.
Start with Gate 1: the test list only. No code yet.
```

## Prompt 2: Answer the test list
```
Test list edits:
- remove: [..]
- add: [..]
- decisions: [A or B for each "Decision needed"]
Approved. Build tests first, then code. Then run pest, pint, phpstan.
```

## Prompt 3: Completion report
```
Give the Gate 2 completion report: pseudocode walkthrough, tests, not tested, proposals, risks.
```

## Prompt 4: Explain
```
Explain [function or file] in plain words in 30 seconds.
Then give the pseudocode, one line per step, and one concrete example input and output.
```

## Prompt 5: Fix a blocking finding
```
Blocking finding: [(a) wrong result / (b) money or state corruption / (c) security / (d) miss against Done when]
Concrete input: [..]. Expected: [..]. Actual: [..].
Write a failing test first. Then fix. Touch nothing else.
```

## Prompt 6: Commit message and PR text
```
Draft a Conventional Commit message and the PR description for this branch.
Use docs/GIT-WORKFLOW.md and the PR template. Do not run any git command.
```
