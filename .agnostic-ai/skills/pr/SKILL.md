---
description: Review, push and open a PR from the template. Use to ship a branch.
argument-hint: "[issue-number]"
allowed-tools:
  - "read"
  - "write"
  - "edit"
  - "shell(git *)"
  - "shell(gh *)"
  - "shell(composer *)"
  - "shell(agnostic-ai *)"
# Model-invocable on purpose: the issue workflow opens its PR through this skill.
---

# Create Pull Request

## Context

Run first: `git branch --show-current`, `git log main..HEAD --oneline`, `git diff main..HEAD --stat`.

## Instructions

1. **Prepare**: review the complete diff against the PR's base and the working tree. Preserve unrelated work. Add a `CHANGELOG.md` entry only for user-facing changes, per `.agnostic-ai/rules/changelog.md`.

2. **Review, gate and commit**: have `phel-lang-reviewer` review the diff and resolve actionable findings. Commit pending changes per `.agnostic-ai/skills/commit/SKILL.md`. With nothing to commit, run the gate in `.agnostic-ai/rules/build-test-and-development-commands.md` or reuse a passing run on the same change set. Never push with failing checks or unresolved defects.

3. **Push branch**:
   ```bash
   git push -u origin HEAD
   ```

4. **Title**: `<type>(<scope>): <description>`, under 70 characters, type from the branch prefix (`feat/`, `fix/`, `ref/`, `perf/`, `docs/`, `test/`, `chore/`). With an issue number, start from `gh issue view <number> --json title -q .title`.

5. **Body**: read `.github/PULL_REQUEST_TEMPLATE.md` and use its exact headings, emojis included. Say what changed and why, the checks run and any open limit. `Closes #<number>` only when the PR resolves that issue.

6. **Create**: write the body to a temporary file with real newlines, then:
   ```bash
   gh pr create --title "<title>" --assignee @me --label "<label>" --body-file <body-file>
   ```
   Pick one label from `gh label list`: `bug` for `fix/`, `enhancement` for `feat/`, `documentation` for `docs/`, `refactor`, `perf`, `testing` or `dependencies` by content.

7. **Report** the PR URL and the checks run.
