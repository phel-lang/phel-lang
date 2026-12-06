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

`eval`, `analyze` and `doc` run each call in a fresh `phel _mcp-worker` child
process. The request and the result travel through files; the child's stdout
and stderr go to files too. The server stops the child at its deadline with
`proc_terminate()` (SIGTERM, then SIGKILL), or when the client sends
`notifications/cancelled`. On SIGTERM the worker exits through PHP's
shutdown, so what it printed so far reaches its stdout file and a timed-out
`eval` returns it (ext-pcntl only). Definitions do not carry over between
calls, and the tool description says so.

The server stops its child when it stops itself:

- On SIGTERM, SIGINT or SIGHUP (ext-pcntl) it stops the running child,
  removes the temporary files and exits with 128 plus the signal number.
- Closed stdin is the client asking it to shut down. Requests already read
  are still answered, so a `printf` pipe works, but all of them within 15
  seconds of stdin closing (MCP asks for a prompt exit). Past that a running
  child is stopped, the queued requests are answered that they were stopped,
  and the server exits. A cold first call took 8 s (eval) to 11 s (doc) on a
  laptop and a warm one under 1 s, so 15 seconds keeps a piped first call
  working.
- As a backstop the worker sets `set_time_limit()` a few seconds past its
  deadline from its request file, and `test`, `lint` and `explain` children
  get `-d max_execution_time`. Linux counts CPU time there, so a child that
  sleeps outlives a server killed with SIGKILL; macOS (measured on arm64:
  a sleeping child died at the limit) and Windows count wall time. Without
  ext-pcntl (Windows) the server cannot stop its child on any signal, so
  that case relies on this backstop and is best effort.
- A server killed with SIGKILL cannot remove the request, result, JUnit and
  output capture temporary files (mode 0600) of the call it was running. The
  next server removes this user's `phel-mcp-*` files older than the longest
  deadline.
- A child leads a process group of its own (ext-posix). Stopping it signals
  the group, and so does its normal end: a child is one-shot, so what it
  started (`(php/shell_exec "sleep 99")`, or `sleep 99 &` left in the
  background) ends with the call. Without ext-posix only the child itself is
  signalled.

Limits that remain:

- Because the child leads its own group, a client that kills the server's
  process group (`kill -9 -<pgid>`) does not reach the child. The child ends
  at its own time limit; what it started may stay. PHP has no portable way to
  have the kernel signal a child when its parent dies (`PR_SET_PDEATHSIG`),
  and a worker that polled `getppid()` would need a `SIGALRM` timer, which
  cuts short the `sleep` calls of the code it runs and, on macOS, replaces
  the timer behind `max_execution_time`.

The server serves one project root: `--project-dir`, or the project its
working directory is in. `bin/phel` changes into it before the config loads,
so the children, the project index and path confinement agree on it whatever
directory the client starts the server in.

The worker sets a 1G `memory_limit` from its request, since `bin/phel` lifts
the limit for compiles: runaway code ends with PHP's memory error
(`McpProjectToolsTest` asserts it).

`2026-07-28` removed `ping`, so a request in that era gets `-32601`; legacy
sessions keep it. An error to a request whose id cannot be read leaves `id`
out: the `2026-07-28` and `2025-11-25` `schema.ts` type it `id?: RequestId`
(a string or a number), so `null` would not validate.

The server keeps no state an agent depends on. The project index behind
`resolve`, `references` and `complete` is a cache: rebuilt when a `.phel` file
under the configured directories changes, never a place where an agent's
earlier calls leave definitions.

`test`, `lint` and `explain` run as child processes for the same reasons.
`analyze` and `doc` load project namespaces, whose top-level code may print to
`php://stdout`, exit or loop, so they run in the worker too; `doc` with no
`namespaces` loads the whole project in the child, so its answer never
depends on earlier calls. `resolve`, `references` and `complete` stay in
process: they only read source, and `complete` loads `phel.core` alone, never
project code. With `explain`, they are the only tools that carry
`readOnlyHint`.

Out of scope: a persistent eval session. If one is added it needs an explicit
handle the client passes on each call, as the spec's "Stateful Tools" guidance
describes, not implicit per-connection state.

## Consequences

- The protocol stream stays clean, the server survives `(php/exit)`, and a
  runaway loop costs one child, on every platform.
- Each `eval`, `analyze` and `doc` pays a PHP start and the core load:
  around 0.35 s on a warm machine, a few seconds on a cold one.
- An agent sends the whole program, `ns` form and requires included, on every
  call. A REPL-style "define, then call" across two tool calls does not work.
- The child runs with the rights of the user, like `phel run`. It is not a
  sandbox.

## Enforcement

`tests/php/Integration/Mcp/`, in `McpProtocolTest`, `McpDeadlinesAndSignalsTest`
and `McpProjectToolsTest`: `(println "hi")` leaves stdout
with JSON lines only, `(loop [] (recur))` with `timeoutSeconds: 2` returns a
timeout with what it printed and leaves no child process running, a cancelled
`eval` gets no reply, closed stdin stops a sleeping child within the grace,
and `analyze` of a namespace whose dependency writes `php/STDOUT` and calls
`(php/exit 7)` returns an error while the server keeps answering. The tool description stating that definitions do not persist is in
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
