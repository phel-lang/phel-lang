# Phel downstream agent docs

Agent-agnostic docs for AI assistants building apps **with** Phel.

This tree is source material for `phel agent-install`. In user projects it installs as `.agents/` by default (pass
`--no-docs` to skip), so references inside adapter files intentionally point to `.agents/...`.

Repo-maintenance guidance for phel-lang itself lives in `.agnostic-ai/`, which generates the root `AGENTS.md`, `.codex/` and `.claude/`. Module docs are the scoped `.agnostic-ai/rules/module-*.md` rules.

## Install

```bash
./vendor/bin/phel agent-install --all                  # every platform + .agents/ docs
./vendor/bin/phel agent-install claude                 # single platform + .agents/ docs
./vendor/bin/phel agent-install --auto                 # only agents detected in this project
./vendor/bin/phel agent-install --all --no-docs        # skill files only, skip the docs tree
./vendor/bin/phel agent-install --all --with-examples  # also copy runnable example apps
./vendor/bin/phel agent-install claude --mcp           # also register the phel MCP server
```

Targets: [`skills/INSTALL.md`](skills/INSTALL.md).

## Layout

| Path | Purpose |
|------|---------|
| [`RULES.md`](RULES.md) | Rules, modern-feature reference (typed `defn`, `^:async`, `^:memoize`), CLI cheatsheet. Every installed adapter loads this from `.agents/RULES.md`. |
| [`index.md`](index.md) | Intent → task recipe. |
| [`mcp-tools.md`](mcp-tools.md) | The `phel mcp` tools, when to prefer them, and the shell fallback for each. Every adapter links it. |
| [`tasks/`](tasks/) | One recipe per workflow (`typed-defn`, `http-app`, `cli-tool`, ...). |
| [`skills/`](skills/) | Per-platform adapters. |
| [`examples/`](examples/) | Runnable projects (`todo-app`, `http-json-api`, `cli-wordcount`). |
| [`agent-pack/`](agent-pack/) | agnostic-ai pack: the `phel` MCP server and a `phel-lang` skill, for `agnostic-ai packs apply`. Not copied into `.agents/`. |
| [`VERSION`](VERSION) | phel-lang release this doc targets. |

## Sync

- Hand-written docs (`tasks/`, `skills/`, `RULES.md`, `index.md`): update when public surface changes.
- `examples/` validated by `composer test-agents`; tests must stay green.
- Ground truth: phel-lang's `docs/` + `src/phel/`, which a project has under `vendor/phel-lang/phel-lang/`. This tree only routes.
