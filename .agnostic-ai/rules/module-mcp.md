---
name: module-mcp
description: 'Load when editing src/php/Mcp: the `phel mcp` Model Context Protocol server for coding agents.'
scope: src/php/Mcp
---

# Mcp Module

`phel mcp`: an MCP server on stdio exposing Phel as nine typed tools. Experimental, outside the CLI stability promise (`docs/stability.md`).

`McpFacade` has no interface: `serve($input, $output, ?ServerShutdown)` runs the loop, `runWorkerTask($task, $arguments)` is the child side of `eval`, `analyze` and `doc` (`_mcp-worker`, `Application/WorkerTasks`).

## Dependencies

| Provider key | Used for |
|--------------|----------|
| `ApiFacadeInterface` | `doc` (`searchFunctionDocs`), `analyze` (`analyzeDaemonSource`), `resolve`, `references`, `complete`, `indexProject` |
| `RunFacadeInterface` | the worker: `loadPhelNamespaces`, `structuredEval`, and loading project namespaces for `doc` |
| `CommandFacadeInterface` | source and test directories of the project index |

Nothing imports Mcp but Console's `McpCommands`. Mcp adds no module cycle.

## Structure

- `Application/McpRequestHandler`: transport-free JSON-RPC dispatch and the dual-era rules. `Infrastructure/Transport/StdioServer` + `LineReader`: framing, echo to stderr, non-blocking cancellation read-ahead. `ServerShutdown`: signal and closed-stdin state that stops running work.
- `Application/Tool/*Tool`: one class per tool, registered in `McpFactory::createToolRegistry()`, whose order is the `tools/list` order. `ToolSchema` builds schemas and annotations.
- `Infrastructure/Process/PhelChildProcessRunner`: every child process. `Application/Tool/WorkerClient`: request and result files of a `_mcp-worker` call. `TerminationSignals`: pcntl handlers for the server and the worker.

## Key Constraints

- Protocol (MCP `2026-07-28`, "Versioning"): a request with modern `_meta` is served statelessly and its result carries `resultType`, plus `ttlMs` and `cacheScope` on `server/discover` and `tools/list`. `initialize` opens a `2025-11-25` / `2025-06-18` session for the process and answers a version it does not know with `2025-11-25`, as the 2025-11-25 lifecycle requires. Outside a session a request without `_meta` version is `-32602`; an unknown `_meta` version, inside a session too, `-32022` with `data.supported` (`MODERN` only: legacy versions need `initialize`) and `data.requested`.
- Stdout carries protocol messages only: `StdioServer` wraps the loop in `StandardError::redirectEcho()` and writes replies with `fwrite`, one `json_encode` line each. Never `echo` a reply.
- Project code never runs in the server process (ADR 0024): `eval`, `analyze` and `doc` go to `_mcp-worker`, `test` and `lint` to their commands. Only `resolve`, `references` and `complete` (source reads, `phel.core` only) stay in process. Request and result go through files, child stdout and stderr to files, stdin is a closed pipe so the child cannot read the protocol stream. Deadlines poll `proc_get_status` and `proc_terminate`; pcntl only adds signal handling, never a deadline. The worker sets `set_time_limit` from its request; other children get `-d max_execution_time`. A backstop only: Linux counts CPU time, macOS and Windows wall time. The worker also sets `memory_limit` (`McpConfig::WORKER_MEMORY_LIMIT`), since `bin/phel` lifts it. Each child leads its own process group (`PROCESS_GROUP_ENV`, ext-posix), and stopping signals the group. `bin/phel` changes into `--project-dir`, or the resolved project root, before the config loads, and sends `phel mcp`'s early output to stderr. `StaleTempFiles` removes a killed server's request and result files at the next start. Children run without `PHEL_OPCACHE_REEXEC_DONE` so they re-exec with their own OPcache file cache.
- Shutdown: a termination signal (pcntl) or closed stdin past `McpConfig::INPUT_CLOSED_GRACE_SECONDS` cancels the running child through its `CancellationToken`; the tool's `finally` removes temp files. Never block in a deadline loop: the read-ahead reads non-blocking. Waiting for the next line is `stream_select` rounds that check for a signal, since PHP retries a read a signal interrupts.
- `structuredContent` is always an object: legacy revisions type it so. List results travel under a key (`diagnostics`, `matches`, `references`, `completions`).
- Argument errors are results with `isError` (`InvalidToolArgumentException`, unknown argument names); an unknown tool or malformed `tools/call` is `-32602`.
- `readOnlyHint: true` only on tools that provably run no project code: `explain`, `resolve`, `references`, `complete`.
- `JunitSummary` parses `phel.test`'s own `junit-xml` output with patterns, so no XML extension is required. It lists 50 failures and counts the rest in `failedOmitted`; `eval` clips `value` and `output` (`TextLimit`).
- A path argument starting with `-` is refused: it would reach the child as an option.
