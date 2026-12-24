# CLI Reference & DX Guide

Every `phel` command, the common workflows, and the dev loop. `phel <command>
--help` gives full options and a usage example; `phel completion bash|zsh|fish`
enables tab-completion (setup in the [README](../README.md)).

> Tutorials live on [phel-lang.org](https://phel-lang.org/documentation/tooling/cli-commands/);
> this is the quick reference kept next to the code.

## Commands

| Command | Purpose |
|---|---|
| `agent-install` | Install agent skill files (Claude, Cursor, Codex, Gemini, Copilot, Aider) into the current project |
| `analyze` | Run semantic analysis on Phel source files or directories and emit JSON diagnostics |
| `api-daemon` | Long-running JSON-RPC daemon exposing the Api semantic-analysis facade over stdio (for tooling) |
| `balance` | Report unbalanced `()`, `[]`, `{}` in Phel files; append the missing closers with `--fix` |
| `bench` | Run the `defbench` benchmarks (all of them, or the files/namespaces you pass) |
| `build` `b` | Build the current project: compile every namespace to PHP in the output dir |
| `cache:clear` | Clear the temp and cache directories, and empty the OPcache file cache |
| `compile` | Compile a Phel snippet/file/stdin and print the emitted PHP — does not evaluate |
| `config` | Show the effective Phel configuration and where it comes from |
| `doc` | Display the docs for any/all Phel functions |
| `doctor` | Check system requirements (PHP, extensions, OPcache cold-start, cache size) for the Phel CLI |
| `eval` `e` | Evaluate a Phel expression (or stdin) and print the result |
| `explain` | Explain a Phel error code or lint rule: what it means, a minimal example, the fix. No argument lists every code. `--format=json` for tools |
| `export` | Export all definitions tagged `{:export true}` as PHP classes |
| `format` `fmt` | Format the given files (defaults to the configured format dirs) |
| `index` | Build a project-level symbol index across source directories |
| `init` | Initialize a new Phel project (config, main namespace, test, .gitignore) |
| `lint` | Run the semantic linter on Phel files or directories (no rewrite) |
| `lsp` | Start the Phel Language Server (LSP v3.17 over stdio) |
| `mcp` | Experimental: serve Phel to coding agents as [Model Context Protocol](#phel-mcp) tools over stdio |
| `mutate` | Mutation testing: mutate every `defn` under the given paths and list the mutants the test suite does not catch (`--min-msi` gates) |
| `nrepl` | Start an nREPL server for editor tooling (bencode over TCP) |
| `ns` `loaded-ns` | List all loaded namespaces, or inspect one |
| `profile` | Profile a script: per-fn call counts/timings + compile-phase costs |
| `repl` | Start an interactive REPL |
| `run` `r` | Run a Phel file or namespace (auto-detects the entry point) |
| `self-update` | Replace `phel.phar` with its newest release ([below](#phel-self-update)) |
| `test` `t` | Run the test suite (all tests, or the files/namespaces you pass) |
| `watch` | Watch Phel files and reload changed namespaces on change |

`phel <file> [args]` runs a file like `phel run <file> [args]`. The path needs a
dot or a slash, so a command always wins over a file of the same name. An
executable file that starts with this line runs by itself, with its arguments in
`*argv*`:

```phel
#!/usr/bin/env phel
(ns greet)
(println "Hello," (first *argv*))
```

Symfony adds `help`, `list` and `completion`. Gacela registers a few more
through `Console/Infrastructure/Command/FrameworkCommands`: `cache:warm`,
`debug:container`, `debug:dependencies`, `debug:modules`, `list:modules` and
`validate:config`. They inspect the module wiring rather than
your Phel code, and `phel list` shows them alongside the commands above. The
table above is the command surface the
[stability policy](stability.md#command-line-interface) covers; these are not
part of it.

`phel api-daemon` reads one JSON request per line on stdin and writes one JSON
response per line. Its methods are listed under
[Output shapes](#api-daemon). `version` takes no params and returns the running
Phel version, so an editor can check it is compatible:

```sh
echo '{"id":1,"method":"version"}' | phel api-daemon
# {"id":1,"result":"v0.54.0"}
```

`phel config` prints the values a command of the same shell runs with:
`phel-config.php` and `phel-config-local.php`, then `PHEL_CACHE_DIR`,
`PHEL_DIR`, `PHEL_OPTIMIZATION_LEVEL`, `PHEL_WARN_DEPRECATIONS` and the
`--warn-deprecations` flag on top. `phel config --format=json` prints one
object with every key `PhelConfig` defines, in the same order, so
`PHEL_OPTIMIZATION_LEVEL=2 phel config --format=json` reports
`"optimization-level": 2`. Keys are only added, never renamed or removed. The
validation in the text output checks the config files, not the env vars.

Diagnostics from `lint`, `analyze` and the `api-daemon` `analyzeSource` method
use 1-based lines and columns, and `endCol` is one past the last character.
`lint` and `analyze` print `uri` as an absolute path; `api-daemon` returns the
`uri` the request sent. `lint --format=github` prints `file=` relative to the
working directory, the form GitHub annotations expect. `phel lsp` sends the
0-based positions the protocol defines. `balance`, the `column` of the `mutate` JSON
report and deprecation notices, `(at file:line:column)`, use 1-based columns
too.

In a machine mode stdout carries only the machine output, so a tool can parse
all of it: `analyze`, `api-daemon`, `mcp`, `index`, `lint --format=json|github`,
`config --format=json`, `explain --format=json`, `doc --format=json`,
`profile --format=json`, `mutate --format=json`, and `test --reporter=tap` or
`--reporter=junit-xml` without `-o`. Progress, timings, notices and what the
loaded code prints go to stderr. `index` prints its JSON summary on stdout with
or without `-o`.

`--format` (`-f`) picks the output of `lint`, `doc`, `profile`, `config`,
`explain` and `mutate`, and `text` is the default for each. The former names
`lint --format=human` and `doc` or `profile --format=table` still select
`text`. `mutate --reporter` is the deprecated spelling of `mutate --format`: it
still works, prints a notice on stderr, and exits 2 when passed with a
different `--format`. `test --reporter` is a separate flag that selects one or
more test reporters.

## Editor setup

`phel lsp` (Language Server, stdio) and `phel nrepl` (default `127.0.0.1:7888`) plug
Phel into your editor. Per-editor setup lives on the website:

- **LSP** — VS Code, Emacs (eglot / lsp-mode), Vim / Neovim (coc.nvim / vim-lsp): [Editor support](https://phel-lang.org/documentation/tooling/editor-support/)
- **nREPL** — Calva, Conjure: [REPL / nREPL](https://phel-lang.org/documentation/tooling/repl/)

## compile vs eval vs run vs build

Pick by what you want back:

| Command | Input | Runs the code? | Output |
|---|---|---|---|
| `compile` | snippet / file / stdin | no | emitted **PHP source** (honors `optimizationLevel`) |
| `eval` | expression / stdin | yes | the **value** of the last form |
| `run` | file / namespace | yes | whatever the script prints / its side effects |
| `build` | the whole project | compiles (no run) | **PHP files** in the output dir, for deployment |

`eval` is a developer tool with full host access, not a sandbox. On using it as a
playground primitive, and why that needs isolation: [playground.md](playground.md).

## Optimization level

`withOptimizationLevel()` in `phel-config.php` sets the level `compile`, `run`,
`eval`, `test`, `repl` and `build` compile at (0 by default). Two things beat it:

- `PHEL_OPTIMIZATION_LEVEL` in the environment, for every command of that
  process and the processes it starts: `PHEL_OPTIMIZATION_LEVEL=0 phel test`.
  The value is a non-negative integer (`0`, `1`, `2`; anything above 2 acts as
  2). Any other value, such as `-1` or `fast`, exits 2 naming the variable
  (see [Environment variables](#environment-variables)).
- `phel build -O <level>`, for that build only. It beats the environment too.

At level 2 a call can hold the body of a small function instead of calling it.
When a program replaces a function with `with-redefs` or `alter-var-root` while
it runs, mark that function `^:redef`, so its calls see the change.

`phel mutate` always runs at 0: it sets `PHEL_OPTIMIZATION_LEVEL=0` for itself
and its workers, because from level 1 up a caller inlines the body of the fn it
calls, and a mutant of that fn would never run. `phel watch` does, too: a caller
would keep the old body of a function that changed.

## Environment variables

Phel reads these from the environment of every command:

| Variable | Kind | Effect |
|---|---|---|
| `PHEL_OPTIMIZATION_LEVEL` | number, 0 or more | The [optimization level](#optimization-level), over the config. |
| `PHEL_WARN_DEPRECATIONS` | switch | Print deprecation notices, like `--warn-deprecations`. |
| `PHEL_TEST_WORKERS` | number, 1 or more | Worker count for `test --parallel` and `mutate --parallel`, over the CPU count and its cap of 8. |
| `PHEL_DIR` | path | Where Phel keeps its state, instead of `<project>/.phel` ([project layout](project-layout.md)). |
| `PHEL_CACHE_DIR` | path | Where the compiled-code cache goes, over `PHEL_DIR`. |
| `XDG_CACHE_HOME`, `HOME`, `LOCALAPPDATA` | path | Where `phel eval`, `phel doc` and scripts keep their state [outside a project](project-layout.md#outside-a-project). |
| `PHEL_OPCACHE_REEXEC` | switch | Restart with the OPcache file cache for every command ([runtime](internals/runtime.md)). |
| `PHEL_NO_OPCACHE_REEXEC` | switch | Never restart with the OPcache file cache. |
| `CI` | switch, lenient | A `^:focus` left in fails `phel test`. |
| `NO_COLOR` | any value | No colour in Phel's own output. |
| `GITHUB_ACTIONS` | `true` | `phel test` adds the [`github` reporter](#tests-on-github-actions). |

A switch is on with `1`, `true`, `yes` or `on`, and off with `0`, `false`, `no`
or `off`, in any case. Surrounding whitespace is ignored, and an unset or empty
variable counts as not set. Any other value of a switch or a number stops the
command with exit 2 and the variable named on stderr:

```sh
$ PHEL_TEST_WORKERS=abc phel test
PHEL_TEST_WORKERS must be a whole number of at least 1, got "abc".
```

`CI` is the exception: CI services set it to their own values (`CI=woodpecker`),
so any value other than an off spelling turns it on, and it never stops a
command. `NO_COLOR` follows [no-color.org](https://no-color.org): any non-empty
value, `0` included, turns colour off. The OPcache switches are a tuning knob,
outside the stability promise.

## Exit codes

Every command exits `0` when it ran and found nothing to fail on, `1` when it ran
and found something, and `2` when it could not run as asked. A `2` names the
problem on stderr and leaves stdout empty. The rule and what it covers:
[ADR 0022](adr/0022-the-cli-machine-surface-is-under-semver.md).

| Command | `1` means | `2` means |
|---|---|---|
| `analyze` | a diagnostic is an error | a path is missing or unreadable |
| `lint` | a diagnostic is an error (warnings exit `0`) | a path is missing, an unknown `--format`, a `--config` file that is not there, no readable files, or the linter itself failed |
| `balance` | a file is unbalanced, or `--fix` could not repair it | a path is missing |
| `format` | `--dry-run` would change a file, or a file could not be formatted | a path is missing |
| `test` | a test failed or errored, or a `^:focus` run under `CI` or `--fail-on-focus` | a path is missing, an unknown `--reporter`, a bad `--parallel`, `--repeat`, `--seed`, `--slowest` or `--timeout` value, `--timeout` without a parallel run, `--changed` outside a git repository |
| `bench` | a benchmark is slower than `--tolerance` against `--ref`, nothing to load in the given paths, or a benchmark threw | a path is missing, a `--ref` file that is not there, a bad `--ab`, `--pairs`, `--revs`, `--iterations`, `--warmup` or `--tolerance` value |
| `mutate` | the score is below `--min-msi` or `--min-covered-msi`, the suite fails without mutants, or a worker could not load | a path or `--tests` path is missing, a bad option value, `--changed` outside a git repository |
| `run` | the program threw | no entry point, a path or namespace that is not there |
| `ns` | | a namespace that is not there |
| `profile` | the program threw, or the `-o` file could not be written | a path or namespace that is not there, an unknown `--format` or `--sort`, a bad `--top` value |
| `build` | a namespace does not compile, or the app needs one that is not there | a bad `-O` value |
| `index` | the `-o` file could not be written | a directory is missing |
| `config` | | an unknown `--format` |
| `doc` | | an unknown `--format`; no match is not an error |
| `explain` | | an unknown code or `--format` |
| `compile`, `eval`, `export` | the code does not compile or throws | |
| `doctor` | a check failed | |
| `init` | a file could not be written | an unknown `--template` |
| `self-update` | `--check` found a newer release; the download does not match its digest; the new release does not start here; a file could not be written; no earlier file for `--rollback`, or it does not start; another update is running | not run from a released `phel.phar`; GitHub could not be reached or lists no usable release; `--rollback` with another option |
| `watch` | the watcher stopped on an error | a path is missing, an unknown `--backend`, a bad `--poll` or `--debounce` value |
| `agent-install` | `--check` found no installed docs, a version other than the bundled one, or a missing or outdated `--mcp` entry | an unknown platform; `--mcp` met a tool config it cannot edit safely |
| `api-daemon`, `lsp`, `mcp`, `nrepl` | the server could not start or stopped on an error | `nrepl`: a bad `--port` value |

Every command exits `2`, before it starts, on an unknown command or option, a
missing or extra argument, and a `PHEL_OPTIMIZATION_LEVEL`,
`PHEL_WARN_DEPRECATIONS` or `PHEL_TEST_WORKERS` it cannot read
([Environment variables](#environment-variables)). `phel.phar` does the same on
a PHP that is too old or lacks an extension, and without a temporary directory
it can write to. A program run by `run`,
`eval`, `test` or `repl` can exit with its own code, and a PHP fatal error exits
`255`.

## Output shapes

Field names and their meaning are covered by the
[stability policy](stability.md#command-line-interface): a field is only ever
added, so a reader ignores fields it does not know. Positions, paths and what
goes to stdout follow the rules under [Commands](#commands).

### Diagnostics

`lint --format=json` and `analyze` print a JSON array, and the `api-daemon`
`analyzeSource` method returns one. Each element:

| Field | Meaning |
|---|---|
| `code` | the lint rule (`phel/unused-require`), or for `analyze` the `PHELxxx` code |
| `severity` | `error`, `warning`, `info` or `hint` |
| `message` | the human text; match on `code`, not on this |
| `uri` | the file; `api-daemon` returns the `uri` the request sent |
| `startLine`, `startCol` | where the problem starts |
| `endLine`, `endCol` | where it ends; `endCol` is one past the last character |
| `errorCode` | the `PHELxxx` code behind the diagnostic, `null` for a lint-only rule |
| `suggestions` | the names a "did you mean" offers, possibly empty |
| `fix` | the catalog's advice, or `null` |

`lint --format=github` prints one workflow command per diagnostic:
`::error file=<path>,line=<n>,col=<n>,endLine=<n>,endColumn=<n>,title=<code>::<message>`.
The level is `error` for an error, `notice` for `info` and `hint`, and
`warning` otherwise. `file` is relative to the working directory.

### Project index

`phel index <dirs>...` prints a summary on stdout:
`{"namespaces": <count>, "definitions": <count>, "dirs": [<dirs as passed>]}`.
With `-o <file>` it also writes the full index there, the shape the `api-daemon`
`indexProject` method returns:

| Field | Meaning |
|---|---|
| `namespaces`, `definitions` | counts |
| `symbols` | a definition per `namespace/name` key |
| `references` | a list of locations per `namespace/name` key |
| `namespaceLocations` | the location of each namespace's `ns` form, keyed by namespace |

A definition carries `namespace`, `name`, `uri`, `line`, `col`, `kind` (`def`,
`defn`, `defmacro`, `defstruct`, `defenum`, `definterface`, `defprotocol`,
`defexception` or `unknown`), `signature` (a list of strings), `docstring`,
`private`, `deprecated` (the deprecation message, or `""`), `derivedFrom`
(the name in the source when a form adds this one, as `Point` for `->Point`, or
`""`) and `owner` (the protocol or interface that declares this method, or `""`).
A location carries `uri`, `line`, `col`, `endLine` and `endCol`. A
reference location spans the name, `add` in `calc/add` too, and is keyed by the
namespace it names: a use through an `:as` alias or a `:refer` of the `ns` form
counts under the required namespace. A use of a type counts under its
definition: `(Point. 1 2)`, `^Point p` and `Suit/hearts`.

### `api-daemon`

A request is `{"id": <any>, "method": "<name>", "params": {...}}` on one line.
The reply is `{"id": <same>, "result": ...}`, or
`{"id": <same>, "error": {"code": <n>, "message": "..."}}` with `-32600` for a
missing method, `-32601` for an unknown one and `-32000` when the method
failed.

| Method | Params | Result |
|---|---|---|
| `analyzeSource` | `source`, `uri` | a list of [diagnostics](#diagnostics) |
| `indexProject` | `srcDirs` | the [project index](#project-index), kept for the methods below |
| `resolveSymbol` | `namespace`, `symbol` | a definition, or `null` |
| `findReferences` | `namespace`, `symbol` | a list of locations |
| `completeAtPoint` | `source`, `line`, `col` | a list of completions: `label`, `kind`, `detail`, `documentation` |
| `version` | none | the running Phel version, as in `v0.54.0`; `phel --version` prints it after `Phel `, and the LSP sends it as `serverInfo.version` |

PHP member completion keeps native union and intersection return types. A union
of object types offers their common members; an intersection offers members
from either type. The existing `detail` text includes the receiver type and
alternative signatures. Scalar and null alternatives stay in that type text,
so `A|false` and `A|null` do not appear as unconditional `A` values. Signature
help uses its existing `signatures` list for differing alternatives.

### phel self-update

`php phel.phar self-update` replaces the running `phel.phar` with the newest
release of the same major version. It downloads the file next to the old one,
compares it with the sha256 GitHub publishes for it, starts it once with
`--version`, and only then renames it over the old one. When any step fails, the
old file stays as it was. A release that needs a newer PHP than yours fails the
start, and the message says which PHP it needs.

- `--check` changes nothing. It exits `1` when an update would install something
  and `0` when it would not, so a script can ask.
- `--major` also accepts a new major version. Without it, the command names one
  when it exists and stays on yours, and `--check` exits `0`.
- `--rollback` goes back to the file the last update replaced, which stays next to
  the PHAR with `.old` after its name. It starts that file once first, too.

Only releases that have a `phel.phar` with a sha256 count. A second run at the
same time stops with exit `1`.

The digest finds a broken or changed download. It does not protect against a
release changed on GitHub itself. With Composer, run
`composer update phel-lang/phel-lang` instead.

### `phel mcp`

Experimental: outside the [stability policy](stability.md#command-line-interface),
free to change in any release. `phel mcp` is a [Model Context
Protocol](https://modelcontextprotocol.io/specification/) server on stdio:
one JSON-RPC 2.0 message per line in, one per line out, until stdin closes,
then it exits `0`. It serves the project at `--project-dir <dir>`, or else the
project its working directory is in (a subdirectory finds the root). `bin/phel`
changes into that root before the config loads, so every tool, child process
and path argument works from there; a `--project-dir` that is not a directory
exits `2`. Nothing reaches stdout before the first reply: what
`phel-config.php` prints goes to stderr. Register it with an agent, for
example `claude mcp add phel -- vendor/bin/phel mcp --project-dir "$PWD"`.
Or let `phel agent-install <claude|codex|cursor> --mcp` add a `phel` entry to
`.mcp.json`, `.codex/config.toml` or `.cursor/mcp.json`. That changes only the
`phel` entry, leaves the rest of the file as written, and `--uninstall` takes
it out again. It runs `php vendor/bin/phel mcp`, or `php phel.phar mcp` when the
project has a `phel.phar` and no `vendor/bin/phel`; the Cursor entry adds
`--project-dir ${workspaceFolder}`
([details](../resources/agents/skills/INSTALL.md#mcp-server---mcp)). For other tools,
`agnostic-ai packs apply ./vendor/phel-lang/phel-lang/resources/agents/agent-pack`
writes the same entry (Cursor aside: see the details).

It is dual-era. A `2026-07-28` client sends
`io.modelcontextprotocol/protocolVersion` and
`io.modelcontextprotocol/clientCapabilities` in the `_meta` of every request,
may open with `server/discover`, and gets `"resultType": "complete"` on every
result. A `2025-11-25` or `2025-06-18` client opens with `initialize`; a
version the server does not know gets `2025-11-25` back. A request naming
another version in `_meta` gets `-32022` with `data.supported` (the versions
`_meta` accepts) and `data.requested`. Errors: `-32700` for a line that is not JSON, `-32600` for
a malformed message, `-32601` for an unknown method (and for `ping` with
`2026-07-28` `_meta`: that revision has no ping), `-32602` for missing
`_meta`, malformed params or an unknown tool. An error to a request whose id
cannot be read carries no `id`. A `notifications/cancelled` for
a tool that runs a child process stops it, and the request gets no reply.
Closed stdin shuts the server down: requests already sent are answered, each
within 15 seconds of stdin closing, all together; a
child still running then is stopped. With ext-pcntl, SIGTERM, SIGINT or
SIGHUP stops the running child and the server exits with 128 plus the signal
number.

| Tool | Runs | Arguments | `structuredContent` |
|---|---|---|---|
| `eval` | child process | `code`, `timeoutSeconds` (default 30, max 300) | `value` (printed readably), `output`, `stderr`; on failure `error`, `errorCode`, `exceptionClass`, `phase` (`print` when the value throws while it is printed), `file`, `line`, `column`, `endLine`, `endColumn`, `output`, `stderr`; on timeout `timedOut` |
| `test` | `phel test --reporter=junit-xml` | `paths`: files or directories (default: the configured test directories), `filter`, `timeoutSeconds` (default 300, max 1800) | `passed`, `counts` (`tests`, `failures`, `errors`, `skipped`), `failed` (`namespace`, `test`, `file`, `line`, `kind`, `type`, `message`, `details`; the first 50), `failedOmitted`; when not passed, `exitCode` and `log` |
| `lint` | `phel lint --format=json` | `paths` (default: the configured source directories) | `diagnostics`, the [diagnostics](#diagnostics) unchanged (the first 200), `diagnosticsOmitted` |
| `explain` | `phel explain --format=json` | `code` | `code`, `title`, `summary`, `example`, `fix` |
| `doc` | child process | `search` (matches `namespace/name`, and a project function's bare name), `namespaces` (`phel.string` or `string`; default: the standard library and the project) | `matches` (the first 30): the `doc --format=json` entries without `description`, project namespaces by source name and without `githubUrl`; `matchesOmitted`; `projectLoadError` when a project namespace failed to load |
| `analyze` | child process | `source` and `uri`, or `path` | `diagnostics`, as `api-daemon` `analyzeSource` returns them (the first 200), `diagnosticsOmitted` |
| `resolve` | in process | `namespace`, `symbol` (an `:as` alias such as `repo/find-user` and a `:refer`red name resolve through the namespace's requires) | `definition`, a [project index](#project-index) definition or `null` |
| `references` | in process | `namespace`, `symbol`, resolved first as `resolve` does | `references` (the first 200): locations, aliases and `:refer` entries included; `referencesOmitted` |
| `complete` | in process | `source`, `line`, `col` | `completions` (the first 100): `label`, `kind`, `detail`, `documentation`; `completionsOmitted` |

Every result carries its `structuredContent` object also as JSON in one text
block. A failure the agent can act on (a compile error, a timeout, a failing
test run, an unknown code, a bad argument) is a result with `"isError": true`.
Only `explain`, `resolve`, `references` and `complete`, which run no project
code, carry the `readOnlyHint` annotation. Positions are 1-based. A path
argument must exist inside the project directory, symlinks resolved.

`eval`, `analyze` and `doc` run in a fresh `phel _mcp-worker` child process
([ADR 0024](adr/0024-mcp-evaluates-in-a-child-process-and-keeps-no-session.md)),
so definitions do not carry over between calls and project code cannot write
to the protocol stream or end the server. `eval`, `test`, `lint`, `analyze`
and `doc` run project code with the rights of the user, as `phel run` does;
none is a sandbox. A timed-out `eval` returns what it printed (ext-pcntl).
Its `output` lists direct `php://stdout` writes before what the code printed
through the capture: two streams keep no common order. The worker runs with a
1G `memory_limit`; a child leads a process group of its own (ext-posix), so
what it started ends with the call, even after a normal exit.
`resolve`, `references` and `complete` read a project index of the configured
source and test directories, rebuilt when a `.phel` file under them changes.

### Other JSON outputs

| Command | Shape |
|---|---|
| `config --format=json` | one object with every `PhelConfig` key, described under [Commands](#commands) |
| `explain <code> --format=json` | `{"code", "title", "summary", "example", "fix"}`; with no code, a list of `{"code", "title"}`; an unknown code exits 2 and leaves stdout empty |
| `doc --format=json` | a list of `{"namespace", "name", "requireNs", "require", "signatures", "doc", "description", "example", "githubUrl", "docUrl"}`; `name` is `namespace/name` with the namespace's short label, `requireNs` the namespace to require, `require` the `(:require ...)` form, or `null` when nothing needs requiring. No match is `[]` |
| `mutate --format=json` | `baselineSeconds`; `coverage` (the driver that matched tests to lines, or `""`); `totals` with `mutants`, `killed`, `survived`, `notCovered`, `errors`, `timeouts`, `msi`, `coveredMsi`; `mutants`, a list of `file`, `line`, `column`, `namespace`, `definition`, `mutator`, `description`, `verdict` (`killed`, `survived`, `error`, `timeout` or `not-covered`), `seconds`, `detail`, `diff` |

### Test reporters

`test --reporter=tap` prints TAP version 13, `--reporter=junit-xml` one JUnit
XML document (a `<testsuite>` per namespace, a `<testcase>` per assertion with
`file` and `line`), and `--reporter=github` GitHub workflow commands. The other
reporters (`default`, `testdox`, `dot`) are human text.
`--parallel` gives the same JUnit XML document a serial run gives; `tap` and
a custom reporter run serially. A file that does not compile is an error in
both formats, `<error type="CompileError">` in JUnit XML, and a worker that died
is `<error type="WorkerDied">`. With an `ns` form that does not compile nothing
runs: stdout stays empty and the exit code is 1.

`test --parallel` starts the longest namespace first, from the times the last
parallel run left in `.phel/test-timings.json`. Keep that file between CI runs
to keep the order. A namespace without a time is placed by the size of its file,
and none starts before one it requires.

`test --parallel=N --timeout=<seconds>` limits how long one namespace may run.
The time a worker needs to start and load the library does not count.
A namespace past the limit is stopped and reported as an error that names the
last test that started; in JUnit XML it is a `<testcase>` with an `<error
type="Timeout">`. The other namespaces still run. `--timeout` needs a parallel
run: one PHP process cannot interrupt its own loop without `pcntl`, which
Windows lacks, so a serial run exits 2. `--watch` rejects it too. Stopping a
namespace stops its PHP worker only: a process the test started, such as one
from `shell_exec`, keeps running.

### nREPL

`phel nrepl` writes the port it bound to `.nrepl-port` in the working
directory and removes the file when it stops. Next to the standard nREPL ops it
answers `reload` (param `all`: `true` or `1` reloads every namespace, else only
the changed ones) and `run-tests` (param `ns`, optional `var` for one test).

`eval` runs in the namespace that its `ns` param names, for that request alone. A
namespace that is not loaded gives the status `namespace-not-found`: evaluate its
`ns` form or load its file first. `completions` and `lookup` take `ns`, too.
Without it, the namespace of the session counts.

`eval` takes the `file` and `line` where the form starts, and `load-file` takes
`file-path`. Definitions keep that place, so `lookup` and `info` answer it, and an
error names it.

#### Incremental value inspection

`describe` advertises `phel-inspect-start`, `phel-inspect-page` and `phel-inspect-release`. These operations require a live session created by `clone`. Standard `eval` replies are unchanged.

| Operation | Parameters | Result |
|-----------|------------|--------|
| `phel-inspect-start` | `session`, `code`, optional `ns` | Evaluates once; returns `inspection`, `root`, `ns`, bounded `out` and `output-truncated` |
| `phel-inspect-page` | `session`, `inspection`, `handle`, optional integer `offset` (0) and `limit` (32) | Returns `children`, `next-offset`, `truncated` and `reason` |
| `phel-inspect-release` | `session`, `inspection` | Releases every handle in the inspection; returns `released: 1` |

Each value descriptor has an opaque `handle`, `kind`, byte-bounded `preview`, `preview-truncated`, `expandable`, `truncated` and `reason`. Children also have a bounded key/property/index `label` and `reference: 1` when an object already has a handle. Live resources include `resource-type` and `resource-id`. Descriptors contain no raw PHP values. Bencode represents booleans as `1`/`0`; previews are byte strings.

A page visits at most 32 children. An inspection retains at most 128 handles and visits at most 128 entries across all pages, to depth 16. A session holds at most eight inspections. Each response fits within 16 KiB, previews within 96 bytes and captured output within 512 bytes. Overlong routing ids (more than 256 bytes) produce a bounded error without routing fields. Release an inspection before starting another when the session limit is reached.

`next-offset: -1` ends a page stream. Otherwise pass that offset with the same handle. Offsets may revisit cached children but cannot skip unseen entries. Repeating a page reuses the visited children. No operation counts a lazy sequence; a final empty page can establish exhaustion. A sequence's own implementation may compute ahead when obtaining an element. Truncation reasons are `depth`, `items` (entry or handle budget) and `unavailable` (iteration failed). An unavailable or exhausted budget ends that stream.

PHP objects expose stored, initialized public instance properties through raw reflection access. Inspection skips virtual properties, static properties and uninitialized lazy objects. It does not invoke property hooks, getters, `__debugInfo` or `__toString`. Object cycles reuse handles; recursive PHP arrays stop at the depth limit. This is a live view, so mutations can affect children not yet visited. Paging never reevaluates the expression. Inspection does not add values to eval history. Release, session close and server restart invalidate handles; unknown, released or foreign handles return `error`, `inspection-error`, `done`.

Start `phel nrepl --port=0` in one terminal. Run this Python 3 client from the same directory in another terminal. It prints each request and decoded response, expands a lazy sequence, then releases the inspection and closes the session. It uses only the Python standard library.

```sh
python3 <<'PY'
import pathlib
import socket


def encode(value):
    if isinstance(value, int):
        return b'i' + str(value).encode() + b'e'
    if isinstance(value, dict):
        return b'd' + b''.join(encode(k) + encode(v) for k, v in sorted(value.items())) + b'e'
    data = value.encode()
    return str(len(data)).encode() + b':' + data


def decode(stream, first=None):
    token = stream.read(1) if first is None else first
    if not token:
        raise EOFError('nREPL disconnected')
    if token == b'i':
        digits = b''
        while (byte := stream.read(1)) != b'e':
            if not byte:
                raise EOFError('incomplete integer')
            digits += byte
        return int(digits)
    if token in (b'l', b'd'):
        entries = []
        while (byte := stream.read(1)) != b'e':
            entries.append(decode(stream, byte))
        return entries if token == b'l' else dict(zip(entries[::2], entries[1::2]))
    digits = token
    while (byte := stream.read(1)) != b':':
        if not byte:
            raise EOFError('incomplete string')
        digits += byte
    return stream.read(int(digits)).decode('utf-8', errors='replace')


port = int(pathlib.Path('.nrepl-port').read_text())
with socket.create_connection(('127.0.0.1', port), timeout=10) as connection:
    stream = connection.makefile('rb')

    def request(op, **params):
        message = dict(op=op, **params)
        print('request:', message)
        connection.sendall(encode(message))
        response = decode(stream)
        print('response:', response)
        if 'error' in response.get('status', []):
            raise RuntimeError(response)
        return response

    session = request('clone')['new-session']
    try:
        start = request('phel-inspect-start', session=session,
                        code='{"vector" (vec (range 10000)) "lazy" (iterate inc 0) "object" (stdClass.)}')
        inspection = start['inspection']
        try:
            page = request('phel-inspect-page', session=session, inspection=inspection,
                           handle=start['root']['handle'], limit=3)
            lazy = next(child for child in page['children'] if child['label'] == 'lazy')
            request('phel-inspect-page', session=session, inspection=inspection,
                    handle=lazy['handle'], limit=2)
        finally:
            request('phel-inspect-release', session=session, inspection=inspection)
    finally:
        request('close', session=session)
PY
```

## Error codes

A compile or runtime failure prints a `[PHELxxx]` code in front of its message.
`phel explain` turns that code back into prose:

```sh
phel explain PHEL001      # what it means, a minimal example, the fix
phel explain 1            # same code: the prefix and leading zeroes are optional
phel explain              # every code, one line each
phel explain phel/unused-require        # a lint rule code, as phel lint prints it
phel explain PHEL001 --format=json      # the same entry as JSON
```

`phel lint --format=json` and `phel analyze` report every diagnostic with the
same fields, listed under [Diagnostics](#diagnostics).

An unknown code exits 2. The text comes from the same catalog the pages under
`docs/errors/` are generated from, so the terminal and the docs cannot drift.

## Errors from a built app

`build` writes a `.php.map` and a `.phel` beside every compiled file, so a stack
trace can be reported against the source you wrote. Nothing installs that
reporting for you, and PHP's default handler knows only the generated file:

```
Uncaught RuntimeException: boom in out/app/main.php:22
#0 out/app/main.php(43): Phel\Lang\AbstractFn@anonymous->__invoke(2)
```

One line in the entry point replaces it with the Phel reading:

```php
\Phel::installExceptionHandler(__DIR__);
```

```
RuntimeException: boom
in out/app/main.phel:3 (gen: out/app/main.php:22)

#0 out/app/main.phel:6 (gen: out/app/main.php:43) : (app.main/level-three 2)
#1 out/app/main.phel:9 (gen: out/app/main.php:64) : (app.main/level-two 1)
```

It follows PHP's own rules about where a report goes rather than inventing new
ones: the error log when `log_errors` is on, and output only when
`display_errors` is on, so a production response body stays clean. The process
still exits `255`. The log copy carries no ANSI escapes; the `display_errors`
copy is coloured unless `NO_COLOR` is set.

If the trace cannot be mapped, the plain PHP rendering goes out instead: the
reporter never replaces the exception it exists to report.

## Common workflows

### Start a project

```sh
phel init my-app          # scaffold config + main + test
phel run                  # run the auto-detected entry point
phel completion zsh       # (optional) enable tab-completion
```

### The dev loop

```sh
phel test --watch         # re-run tests on change
phel watch                # hot-reload namespaces instead
phel format --dry-run     # check formatting; --exclude='src/*_data.phel' skips generated files
```

`phel format` walks `format-dirs`; a glob passed as `--exclude` (repeatable) or
listed under the `format-exclude` config key is skipped, matched against each
path as found and relative to the working directory, with `*` spanning
directories. Use it for baked data files and vendored trees that live beside
their consumers.

Both reuse the compiled-code cache, so a one-file edit recompiles only the
affected namespaces. `phel repl` (or `phel nrepl` from your editor) for
interactive exploration.

### Ship it

```sh
phel build                # compile the project to PHP in the output dir
phel doctor               # verify runtime + OPcache cold-start setup
```

### Tests on GitHub Actions

`phel test` adds the `github` reporter next to the default one whenever
`GITHUB_ACTIONS` is `true` and no `--reporter` was given: every failed or
errored assertion becomes an inline `::error file=...,line=...` annotation on
the pull request diff, each namespace is a collapsible `::group::`, a run
narrowed by `^:focus` is a `::warning`, and the counts are appended to the job's
step summary (`$GITHUB_STEP_SUMMARY`). `--reporter=github` selects it anywhere;
an explicit `--reporter` list is never extended.

## Discoverability

- `phel <command> --help` — description, options, and at least one example.
- `phel doc <fn>` — docstring, signature, and example for any function.
- `phel completion <shell>` — tab-complete commands, options, namespaces.
