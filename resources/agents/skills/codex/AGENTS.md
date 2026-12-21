# AGENTS.md: Phel project

Phel is a Lisp dialect that compiles to PHP. Follows the AGENTS.md convention; honored by Codex, Aider, and generic LLM tools.

## Load order

1. `.agents/RULES.md` — hard rules, modern features, CLI cheatsheet
2. `.agents/tasks/common-gotchas.md` — read BEFORE writing code
3. `.agents/index.md` — task map; pick `.agents/tasks/<intent>.md`
4. `.agents/quick-syntax.md` — one-screen syntax cheatsheet
5. `vendor/phel-lang/phel-lang/src/phel/` and `vendor/phel-lang/phel-lang/docs/` only when a recipe points there

## Before suggesting code

- No `vendor/bin/phel`? Run `php phel.phar` where the project has that file, else the `phel` on your PATH. `vendor/phel-lang/` is missing then too: use `phel doc <fn>` instead of its source, and `phel agent-install --auto` when there is no `.agents/`.
- Verify fn names with `./vendor/bin/phel doc <fn> --format=json` or in `vendor/phel-lang/phel-lang/src/phel/core/`. Never invent.
- Check loop after every edit: `./vendor/bin/phel lint <file> --format=json`, then `./vendor/bin/phel explain <PHELnnn>` for an unknown code, then `./vendor/bin/phel doc <fn> --format=json` for an unverified fn. Details in `.agents/RULES.md`.
- `phel` MCP server connected? Call its tools (`lint`, `explain`, `doc`, `eval`, `test`, ...) instead of these shell commands. Tools and fallbacks: `.agents/mcp-tools.md`.
- Hot or public `defn`: add `:tag` to params + return. See `.agents/tasks/typed-defn.md`.
- Opt-in defn metadata: `^:async`, `^:memoize`, `^{:memoize-lru N}`.
- `phel profile <path>` locates hot fns before tagging.
- Namespace separator: prefer `.` (`app.main`); `\` still parses but is deprecated.

## Working examples

`.agents/examples/{todo-app, http-json-api, cli-wordcount}/` — copy, adapt, run.
