---
name: module-mcp
description: 'Load when editing src/php/Mcp: the `phel mcp` Model Context Protocol server for coding agents.'
scope: src/php/Mcp
---

# Mcp Module

`phel mcp`: an MCP server on stdio exposing Phel as nine typed tools. Experimental, outside the CLI stability promise (`docs/stability.md`).

`McpFacade` has no interface: `serve($input, $output)` runs the loop, `evaluate($code)` is the child side of `eval` (`_mcp-eval-worker`).

## Dependencies

| Provider key | Used for |
|--------------|----------|
| `ApiFacadeInterface` | `doc` (`searchFunctionDocs`), `analyze` (`analyzeDaemonSource`), `resolve`, `references`, `complete`, `indexProject` |
| `RunFacadeInterface` | the eval worker: `loadPhelNamespaces`, `structuredEval` |
| `CommandFacadeInterface` | source and test directories of the project index |

Nothing imports Mcp but Console's `McpCommands`. Mcp adds no module cycle.

## Structure

- `Application/McpRequestHandler`: transport-free JSON-RPC dispatch and the dual-era rules. `Infrastructure/Transport/StdioServer` + `LineReader`: framing, echo to stderr, cancellation read-ahead.
- `Application/Tool/*Tool`: one class per tool, registered in `McpFactory::createToolRegistry()`, whose order is the `tools/list` order. `ToolSchema` builds schemas and annotations.
- `Infrastructure/Process/PhelChildProcessRunner`: every child process (`eval`, `test`, `lint`, `explain`).

## Key Constraints

- Protocol (MCP `2026-07-28`, "Versioning"): a request with modern `_meta` is served statelessly and its result carries `resultType`, plus `ttlMs` and `cacheScope` on `server/discover` and `tools/list`. `initialize` opens a `2025-11-25` / `2025-06-18` session for the process and answers a version it does not know with `2025-11-25`, as the 2025-11-25 lifecycle requires. Outside a session a request without `_meta` version is `-32602`; an unknown `_meta` version, inside a session too, `-32022` with `data.supported` (`MODERN` only: legacy versions need `initialize`) and `data.requested`.
- Stdout carries protocol messages only: `StdioServer` wraps the loop in `StandardError::redirectEcho()` and writes replies with `fwrite`, one `json_encode` line each. Never `echo` a reply.
- `eval` never runs in the server process (ADR 0024). Code and result go through files, child stdout and stderr to files, stdin is a closed pipe so the child cannot read the protocol stream. Deadlines poll `proc_get_status` and `proc_terminate`, never pcntl. The child also gets `-d max_execution_time` past the deadline, so it ends when the server is killed, and runs without `PHEL_OPCACHE_REEXEC_DONE` so it re-execs with its own OPcache file cache.
- `structuredContent` is always an object: legacy revisions type it so. List results travel under a key (`diagnostics`, `matches`, `references`, `completions`).
- Argument errors are results with `isError` (`InvalidToolArgumentException`, unknown argument names); an unknown tool or malformed `tools/call` is `-32602`.
- Read-only tools carry `readOnlyHint: true`; `eval` and `test` do not.
- `JunitSummary` parses `phel.test`'s own `junit-xml` output with patterns, so no XML extension is required. It lists 50 failures and counts the rest in `failedOmitted`; `eval` clips `value` and `output` (`TextLimit`).
- A path argument starting with `-` is refused: it would reach the child as an option.
