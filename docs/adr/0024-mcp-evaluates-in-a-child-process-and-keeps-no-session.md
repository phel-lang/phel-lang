# ADR 0024: The MCP server evaluates in a child process and keeps no session

- **Status**: Accepted
- **Date**: 2026-12-05

## Context

`phel mcp` (#3931) exposes Phel to coding agents as Model Context Protocol
tools over stdio. Its `eval` tool runs code an agent wrote. The obvious build
evaluates in the server process: the core namespaces are already loaded, so a
call costs milliseconds instead of a PHP start, and definitions could persist
from one call to the next like a REPL.

In process, evaluation can break the server it runs in:

- `(println ...)` writes to stdout, which carries the protocol. One stray line
  and the client drops the connection.
- `(php/exit)` ends the server.
- `(loop [] (recur))` never returns. One PHP process cannot interrupt its own
  loop without `pcntl`, which Windows lacks, so there is no deadline.
- A definition, a redefined core function or a changed global outlives the
  call and changes every later answer, `analyze` and `complete` included.

MCP itself has no session: the `2026-07-28` revision serves every request on
its own, and a stdio connection "is not a conversation or session".

## Decision

`eval` runs each call in a fresh `phel _mcp-eval-worker` child process. The
code and the result travel through files; the child's stdout and stderr go to
files too. The server stops the child at `timeoutSeconds` with
`proc_terminate()` (SIGTERM, then SIGKILL), or when the client sends
`notifications/cancelled`. The child also runs with `max_execution_time` a
few seconds past `timeoutSeconds`, so it stops on its own when the server
is killed first. Definitions do not carry over between calls, and
the tool description says so.

The server keeps no state an agent depends on. The project index behind
`resolve`, `references` and `complete` is a cache: rebuilt when a `.phel` file
under the configured directories changes, never a place where an agent's
earlier calls leave definitions.

`test`, `lint` and `explain` run as child processes for the same reasons.
`doc`, `analyze`, `resolve`, `references` and `complete` stay in process: they
never evaluate the agent's code, and what project code prints while analysis
loads it goes to stderr.

Out of scope: a persistent eval session. If one is added it needs an explicit
handle the client passes on each call, as the spec's "Stateful Tools" guidance
describes, not implicit per-connection state.

## Consequences

- The protocol stream stays clean, the server survives `(php/exit)`, and a
  runaway loop costs one child, on every platform.
- Each `eval` pays a PHP start and the core load: around 0.35 s on a warm
  machine, a few seconds on a cold one.
- An agent sends the whole program, `ns` form and requires included, on every
  call. A REPL-style "define, then call" across two tool calls does not work.
- The child runs with the rights of the user, like `phel run`. It is not a
  sandbox.

## Enforcement

`tests/php/Integration/Mcp/McpCommandTest.php`: `(println "hi")` leaves stdout
with JSON lines only, `(loop [] (recur))` with `timeoutSeconds: 2` returns a
timeout and leaves no child process running, and a cancelled `eval` gets no
reply. The tool description stating that definitions do not persist is in
`src/php/Mcp/Application/Tool/EvalTool.php`.

## Alternatives considered

- Evaluate in process with output buffering: a direct write to `php://stdout`,
  `exit` and an endless loop still reach the server.
- A long-lived worker reused across calls: faster, but state leaks between
  calls, and a stopped worker loses it anyway, so the session is unreliable.
- `pcntl_alarm` for the deadline: not available on Windows.

## See also

- `docs/cli-reference.md`, "`phel mcp`"
- `.agnostic-ai/rules/module-mcp.md`
- ADR 0021 (internal tooling facades), ADR 0022 (the CLI machine surface)
