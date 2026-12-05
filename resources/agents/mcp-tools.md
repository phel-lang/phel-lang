# Phel MCP tools

`phel mcp` serves Phel as Model Context Protocol tools. When a server named `phel` is connected, call its tools instead
of the shell commands below: they take typed arguments, return structured results, and need no output parsing. When it
is not connected, run the shell command.

`phel mcp` is experimental: tool names and results can change in any release. Register it with
`./vendor/bin/phel agent-install <claude|codex|cursor> --mcp` (see `skills/INSTALL.md`).

| Tool | Use it to | Shell fallback |
|------|-----------|----------------|
| `eval` | run a form in a fresh child process and read its value and output | `./vendor/bin/phel eval '<code>'` |
| `test` | run tests, all or by `paths` and `filter`, and read the failures | `./vendor/bin/phel test [<paths>] [--filter=<name>]` |
| `lint` | check files after every edit | `./vendor/bin/phel lint <paths> --format=json` |
| `explain` | read what a `PHELnnn` code or lint rule means and how to fix it | `./vendor/bin/phel explain <code> --format=json` |
| `doc` | verify a function exists and read its signature before using it | `./vendor/bin/phel doc <search> --format=json` |
| `analyze` | get diagnostics for source text or a file, saved or not | `./vendor/bin/phel analyze <path>` |
| `resolve` | find where a project symbol is defined | `./vendor/bin/phel index src tests -o index.json`, then `symbols` |
| `references` | find every use of a project symbol | `./vendor/bin/phel index src tests -o index.json`, then `references` |
| `complete` | list completions at a line and column | `./vendor/bin/phel doc <prefix> --format=json` |

- `eval` keeps no session: definitions do not carry over between calls. Put the `ns` form, its requires and the
  definitions you need into one `code` string.
- `eval`, `test`, `lint`, `analyze` and `doc` run project code with your rights, as `phel run` does, and are not a
  sandbox. All five run it in a child process, so it cannot write to the protocol stream or stop the server. `explain`,
  `resolve`, `references` and `complete` run no project code.
- `eval` returns what the code printed under `output` and what went to stderr under `stderr`, both cut when long.
  Processes the code starts are stopped when the call ends only while they stay in its process group (with
  ext-posix); one that leaves the group keeps running.
- `resolve` and `references` take the namespace the symbol is used in and the symbol bare (`greet`) or qualified by
  its full namespace (`app.greeter/greet`), not by an alias. `references` also lists uses through an `:as` alias, a
  `:refer` or a `\` namespace (`app\greeter/greet`).
- Long lists are cut: `failed`, `diagnostics`, `matches`, `references` and `completions` hold the first entries, and
  `failedOmitted`, `diagnosticsOmitted` and so on count the rest. A count above 0 means narrow the call (fewer
  `paths`, a longer prefix).
- Positions are 1-based.
- Outside a Composer install, use the project's `phel` (for example `php phel.phar`) in place of `./vendor/bin/phel`.
