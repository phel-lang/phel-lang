# AI coding agents

`resources/agents/` ships docs, task recipes, and skill files so AI coding tools (Claude Code, Cursor, Codex, Gemini, Copilot, Aider) build Phel apps without scraping the website on cold start.

## Install

```bash
composer require phel-lang/phel-lang
./vendor/bin/phel agent-install --all                  # every platform + .agents/ docs
./vendor/bin/phel agent-install claude                 # single platform + .agents/ docs
./vendor/bin/phel agent-install --auto                 # only agents detected in this project
./vendor/bin/phel agent-install claude --no-docs       # skip the .agents/ docs tree
./vendor/bin/phel agent-install --all --with-examples  # also copy runnable example apps
./vendor/bin/phel agent-install claude --mcp           # also register the phel MCP server
```

Platforms: `claude`, `cursor`, `codex`, `gemini`, `copilot`, `aider`. `--auto` installs only for agents already present (`.claude/`, `.cursor/`, `AGENTS.md`, ...).

| Flag | Effect |
|------|--------|
| (default) | Copies `.agents/` docs (rules, task recipes, quick-syntax) |
| `--no-docs` | Skip the `.agents/` docs tree; only the record of the install is in it |
| `--with-examples` | Also copy `.agents/examples/` (excluded by default) |
| `--force` | Skip the skill file's `<path>.pre-phel.bak` backup, and overwrite locally modified docs (each backed up first) |
| `--dry-run` | Preview without writing |
| `--check` | Report install state and docs version drift; exit 1 when stale |
| `--uninstall` | Remove the skill file(s) and docs an install wrote, and restore the backup. What changed since stays and is named, like an `AGENTS.md` that Phel did not write. The docs stay while another installed platform needs them |
| `--mcp` | Also register the experimental [`phel mcp`](cli-reference.md#phel-mcp) server: `.mcp.json` (claude), `.codex/config.toml` (codex), `.cursor/mcp.json` (cursor). Only the `phel` entry changes; `--uninstall` removes it. Other tools: the agnostic-ai pack in `resources/agents/agent-pack/` ([details](../resources/agents/skills/INSTALL.md#mcp-server---mcp)) |

Re-run any time to pull the latest docs. The `.agents/` tree syncs incrementally: only new and upstream-changed files are written, and a file you edited since the last install is left alone and reported (`--force` overwrites it after a backup). `.agents/.phel-agent-manifest.json` records the docs version and each file an install wrote, so `--uninstall` removes only those. Without that record it leaves the whole folder alone, since another tool can own it. An install replaces a linked `AGENTS.md` instead of writing through it. The link goes to `AGENTS.md.pre-phel.bak` first, like a file of yours, and `--uninstall` puts that one back. A later backup gets a number, and `--uninstall` names each one that stays.

## Destinations

| Platform | File written |
|----------|---------------|
| Claude Code | `.claude/skills/phel-lang/SKILL.md` |
| Cursor | `.cursor/rules/phel.mdc` |
| Codex / generic `AGENTS.md` | `AGENTS.md` |
| Gemini CLI | `GEMINI.md` |
| GitHub Copilot | `.github/copilot-instructions.md` |
| Aider | `CONVENTIONS.md` |

Each installed file routes the agent to `.agents/index.md` for task recipes: scaffolding, HTTP apps, CLI tools, tests, REPL, debugging, core library, PHP interop.

## Examples

`resources/agents/examples/` ships three projects (installed only with `--with-examples`):

- `todo-app/`: HTTP CRUD on `phel.router`, atom store, tests
- `http-json-api/`: three JSON endpoints
- `cli-wordcount/`: stdin + argv, PHP shim binary

`composer test-agents` runs every example's tests against current source; breaking a public API surfaces as a red build on PR.

## Sync

`resources/agents/VERSION` tracks the targeted phel-lang release.

## Repository maintenance adapters

The repo also contains AI tool config for maintaining phel-lang itself. Keep it separate from the downstream `resources/agents/` package:

| Path | Audience |
|------|----------|
| `.agnostic-ai/` | Source for the repository's agent config: rules, skills, agents, hooks. Setup: [CONTRIBUTING.md](../.github/CONTRIBUTING.md#ai-tooling). |
| `.agnostic-ai/rules/module-*.md` | Per-module docs for `src/php/<Module>/`: public API, dependencies, constraints. Scoped to the module directory. |
| `AGENTS.md`, nested `AGENTS.md` under `src/` and `tests/`, `.codex/`, `.claude/`, `CLAUDE.md` | Generated from `.agnostic-ai/` by `agnostic-ai sync`; never edit them. Instructions (`CLAUDE.md`, `AGENTS.md`, `.claude/rules/`) are committed for cloud agents, the rest is gitignored. |
| `resources/agents/` | Assets shipped to users building their own Phel projects. |

## Feedback

Cold-start metrics and transcripts of agents building real apps surface gaps fastest. Open an issue with a failing transcript.
