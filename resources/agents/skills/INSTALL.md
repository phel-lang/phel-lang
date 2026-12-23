# Install agent skills

```bash
./vendor/bin/phel agent-install <platform>           # single platform
./vendor/bin/phel agent-install --all                # every platform
./vendor/bin/phel agent-install --auto               # only platforms already used in the project
./vendor/bin/phel agent-install --all --no-docs      # skill files only, skip the .agents/ docs tree
./vendor/bin/phel agent-install --all --with-examples # also copy runnable example apps
./vendor/bin/phel agent-install claude --mcp         # also register the phel MCP server (claude, codex, cursor)
./vendor/bin/phel agent-install --dry-run claude     # preview
./vendor/bin/phel agent-install --force claude       # overwrite without backup
./vendor/bin/phel agent-install --check              # report install + version drift; exit 1 if stale
./vendor/bin/phel agent-install --uninstall claude   # remove (restores .pre-phel.bak if present)
./vendor/bin/phel agent-install --uninstall --all    # full removal (skills + .agents/ docs)
```

With `phel.phar`, run `php phel.phar agent-install` and the same options.

A **skill file** of your own, one you edited, or a link in its place moves to `<path>.pre-phel.bak` first, or to `.pre-phel.bak.1` when that name is taken; `--force` skips that backup.

The `.agents/` docs tree is copied by default; pass `--no-docs` for skill files only. Example apps are excluded by default; add `--with-examples` to include `.agents/examples/`.

## Re-running is incremental

The docs tree syncs file by file. A re-run writes only what is new or has changed upstream, and leaves alone anything you edited since the last install, so `agent-install` after `composer update phel-lang/phel-lang` pulls new docs without touching your notes. Locally modified files are listed at the end of the run; `--force` overwrites those too, after a backup with a name of the same kind.

`.agents/.phel-agent-manifest.json` records the docs version and each file an install wrote, so it is there under `--no-docs` too. It is what makes the incremental sync and `--check` possible, and it is why `--uninstall` removes only the files we wrote, and only while they are unchanged. Without it `--uninstall` leaves `.agents/` alone, since another tool can own it.

## Destinations

| Platform | Source template | Installed path | Detection signal |
|----------|------------------|-----------------|------------------|
| Claude Code | `skills/claude/phel-lang/SKILL.md` | `.claude/skills/phel-lang/SKILL.md` | `.claude/` |
| Cursor | `skills/cursor/phel.mdc` | `.cursor/rules/phel.mdc` | `.cursor/` |
| Codex (or AGENTS.md) | `skills/codex/AGENTS.md` | `AGENTS.md` | `AGENTS.md`, `.codex/` |
| Gemini CLI | `skills/gemini/GEMINI.md` | `GEMINI.md` | `GEMINI.md`, `.gemini/` |
| GitHub Copilot | `skills/copilot/copilot-instructions.md` | `.github/copilot-instructions.md` | `.github/copilot-instructions.md` |
| Aider | `skills/aider/CONVENTIONS.md` | `CONVENTIONS.md` | `CONVENTIONS.md`, `.aider.conf.yml` |

`--auto` uses the detection signals to install only for the agents you already use.

## MCP server (`--mcp`)

`--mcp` also registers `phel mcp`, an experimental server that gives agents typed tools for eval, tests, lint, docs and
navigation (list and shell fallbacks: [`../mcp-tools.md`](../mcp-tools.md)). It is opt-in: `eval`, `test`, `lint`, `analyze`
and `doc` run project code, and a tool such as `claude -p` starts a project server without asking.

| Platform | File | Entry |
|----------|------|-------|
| `claude` | `.mcp.json` | `"mcpServers": {"phel": {"command": "php", "args": ["vendor/bin/phel", "mcp"]}}` |
| `codex` | `.codex/config.toml` | `[mcp_servers.phel]` with `command = "php"` and `args = ["vendor/bin/phel", "mcp"]` |
| `cursor` | `.cursor/mcp.json` | `"type": "stdio"` (Cursor's docs list it as required), `"command": "php"`, `"args": ["${workspaceFolder}/vendor/bin/phel", "mcp", "--project-dir", "${workspaceFolder}"]` |

- The entry runs `php` with the script, so it needs `php` on the `PATH` the tool sees. That form works on every OS:
  Composer's `vendor/bin/phel` is a PHP proxy Windows cannot start by itself (Windows support is best effort).
- With a `phel.phar` in the project root and no `vendor/bin/phel`, the script is `phel.phar`. With neither, it is the
  `phel` you started, relative to the project when it lives inside it; an absolute path gets a warning, since it works
  on your machine only.
- Where the script resolves from:
  - Cursor expands `${workspaceFolder}`, the folder holding `.cursor/mcp.json`, in `command` and `args`
    ([docs](https://cursor.com/docs/context/mcp)), so its entry works wherever Cursor starts the server.
  - Claude Code: its docs do not state the folder a stdio server starts in. The relative path resolves from that
    folder, observed to be the one Claude Code was started in. A variable does not help: `CLAUDE_PROJECT_DIR` is set
    only inside the server, so `${CLAUDE_PROJECT_DIR:-.}` in `.mcp.json` expands to `.`
    ([docs](https://code.claude.com/docs/en/mcp)). The entry stays relative: start Claude Code from the project root.
  - Codex starts the server in the folder Codex runs in when `cwd` is not set, and its docs name no project-root
    variable. The entry stays relative: start Codex from the project root.
- The files are yours: the command adds or updates only the `phel` entry and leaves the rest as written. If any file
  cannot be edited safely (invalid JSON, comments, a `phel` server written as an inline TOML table), it changes
  nothing, names the manual step on stderr and exits 2. That also holds for a later `--uninstall`: fix or delete the
  file first.
- `--dry-run` prints the change and writes nothing. `--uninstall` removes the entry, and deletes the file only when
  `--mcp` created it and nothing else is in it; removing an entry `--mcp` added gives the file back as it was, except
  that the whitespace inside an emptied `"mcpServers": {}` and a missing final newline in TOML are not restored. A
  `phel` entry you had before the install stays (with the command `--mcp` wrote into it) unless you also pass `--mcp`,
  and so does a file that a link puts outside the project.
  `--check` reports a missing or outdated entry that `--mcp` installed, and names a file that no longer parses so you
  can fix it by hand.
- Claude Code asks once, in an interactive `claude` session, before it starts a server from `.mcp.json`; `claude mcp
  list` shows it as `Pending approval` until then. Codex reads `.codex/config.toml` only in a trusted project.
- Gemini CLI and Copilot get no entry: register `php vendor/bin/phel mcp` in their settings, or use the pack below. Aider
  gets none: agent-install knows no MCP config for it.

### Other tools: the agnostic-ai pack

`vendor/phel-lang/phel-lang/resources/agents/agent-pack/` is an [agnostic-ai](https://agnostic-ai.org) pack with the same `phel` server
(command candidates `php vendor/bin/phel mcp`, then `php phel.phar mcp`) and the Claude `phel-lang` skill. With agnostic-ai
0.102.0 or later it reaches the tools `--mcp` does not write, such as Copilot CLI (`.github/mcp.json`, which [its docs](https://docs.github.com/en/copilot/how-tos/copilot-cli/customize-copilot/add-mcp-servers) name as the committed project file) and Gemini CLI
(skill only). Name them with `--targets`:

```bash
agnostic-ai packs apply ./vendor/phel-lang/phel-lang/resources/agents/agent-pack --targets copilot,gemini --dry-run   # preview
agnostic-ai packs apply ./vendor/phel-lang/phel-lang/resources/agents/agent-pack --targets copilot,gemini
agnostic-ai packs apply ./vendor/phel-lang/phel-lang/resources/agents/agent-pack --remove                             # undo
```

For claude and codex the pack writes the same entry `--mcp` does, so either one recognizes the other's entry as
current. For cursor it cannot: a pack candidate passes `${workspaceFolder}` through but applies its args to every
tool, and agnostic-ai 0.102.0 ignores a per-tool `x-cursor` override of `args`. So the pack writes the plain
`php vendor/bin/phel mcp` there, and the order matters:

- Pack first: when `.agnostic-ai/applied/` records that agnostic-ai wrote the plain entry, `--mcp` keeps it and
  `--check` reports `mcp ok (pack entry: needs Cursor opened at the project root)`. `--force` replaces it with the
  rooted entry, and `packs apply` then reports a conflict. A plain entry with no such record reads as outdated.
- `--mcp` first: `packs apply` stops with exit 1 (`server "phel" already exists with different settings`), and
  `packs apply --remove` leaves that entry alone. Use `agent-install cursor --uninstall` to remove it.

Do not apply the pack to claude after `agent-install claude`: agnostic-ai stops (exit 1) on the existing
`.claude/skills/phel-lang` folder, because its copy carries a generated-file header.

A project with an `agnostic-ai.yaml` adds it with `agnostic-ai packs add ./vendor/phel-lang/phel-lang/resources/agents/agent-pack`
and runs `agnostic-ai sync`.

## Recommended setup

1. `./vendor/bin/phel agent-install --auto` installs skills for agents the project already touches, plus the `.agents/` reference tree (default).
2. Commit `.agents/` and the per-platform files so teammates' agents share the same context.
3. After upgrading phel-lang, run `agent-install --check`; if it exits 1, re-run `agent-install --all --force` to refresh content and version stamp.

## Manual fallback

Copy source → installed path. Adapters fall back to `vendor/phel-lang/phel-lang/resources/agents/` when the user project lacks its own `.agents/` tree.
