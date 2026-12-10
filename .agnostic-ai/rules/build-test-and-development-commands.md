---
name: build-test-and-development-commands
description: Pick checks by changed behavior, run them once, reuse passes.
---

# Verification

- Check the changed behavior and its integration boundary. Broaden only for cross-cutting changes, failures or an explicit ask. Commands per scope: `.agnostic-ai/skills/test/SKILL.md`; `resources/agents/` takes `composer test-agents`.
- Run the gate once, after reviewing the whole diff. Reuse passing checks on unchanged code; rerun affected checks after a fix. Full CI gate: `composer test`. It runs every stage even after one fails and ends with a `Stages:` summary: read all of it, then fix every failed stage. Exit code 1 when any stage failed; the summary shows each stage's own code.
- Run expensive checks one at a time. Static analysis covers `src/` only, never `tests/` (ADR 0010).
- If installed (`tools/git-hooks/init.sh`), the pre-commit hook runs `composer test-commit` (quality, unit, core) when PHP or Phel files are staged; commit with `COMPOSER_PROCESS_TIMEOUT=0`. It skips the integration suite: run `composer test-compiler` when a change can affect it. Without the hook, or for a commit with no staged PHP or Phel (fixtures included), run the selected gate yourself.
- Never bypass required hooks or claim unrun checks passed.
