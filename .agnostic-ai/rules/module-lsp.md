---
name: module-lsp
description: 'Load when editing src/php/Lsp: the Language Server Protocol v3.17 server over stdio.'
scope: src/php/Lsp
---

# Lsp Module

`phel lsp`: LSP v3.17 over stdio (JSON-RPC 2.0), a thin transport over the Api, Lint, Formatter and Run facades.

## Facade and dependencies

- `createServer($output)` binds the notification stream; the caller owns the loop via `LspServer::serve($input, $output)`. `LspFactory::createDispatcher()` stays internal; tests build a `RequestDispatcher` directly.
- Lint is injected as the concrete `LintFacade`, the codebase's one concrete binding (`.agnostic-ai/rules/module-map.md`). A Lint contract is leaf-safe only once `RuleSettings`, `LintCache` and `LintResult` move to Shared too.

## Key Constraints

- Framing is strict `Content-Length: <n>\r\n\r\n<body>`.
- New LSP method: a `HandlerInterface` class in `Application/Handler/`, registered in `LspFactory::createDispatcher()`. Handlers never touch transport: return via `RequestDispatcher` or push via `Session::sink()`.
- `DocumentStore` is authoritative for open-file content, saved or not. A handler that answers from the project index is registered in `OnFreshIndex`: `WorkspaceIndexer` puts the open texts into the index when one changed. Without it a rename writes over the wrong text.
- `UriConverter` knows the workspace roots and the open documents of the client. The index has real paths, so a project opened through a symbolic link needs `toRealPath()` on the way in and `toClientUri()` on the way out. An open document keeps the URI it was opened with, or the editor applies the answer to another one.
- Lint diagnostics use the buffer through `LintFacade::lintSource()`, never saved source or the lint result cache.
- One `DiagnosticPublisher` is shared by server and handlers. An edit replaces the queued document per URI and resets its debounce deadline (200 ms, `LspConfig`); the server calls `publishDue()` between reads. Open and save publish immediately and cancel pending work; close cancels before clearing diagnostics. Notifications carry the document version.
- `MessageReader` keeps partial headers and bodies across bounded readiness waits, so idle wakeups still flush queued diagnostics. It drains buffered frames before EOF and reports unsupported readiness as a transport failure.
- `Application/Convert/` stays pure (no facade state). `PositionConverter` is the only place 1-based `Diagnostic`/`Location`/`Definition` become 0-based LSP positions (`DiagnosticRangeLspTest`). Phel columns count characters and LSP counts UTF-16 units, so give it the URI: `SourceLines` has the text of the line.
- Completion, hover and signature help try PHP interop through the Api facade first, then Phel symbols.
- Definition, hover, references and rename ask `Handler/SymbolResolver` what the word under the cursor stands for, never the index by the bare word: two namespaces can have the same name. Rename edits nothing without a definition in the project, because changing only the uses breaks them. It changes the names that a form derives, too: `Point` renamed to `Dot` makes `->Point` `->Dot`. `RenameCheck` makes the changes on a copy and reads the project again: the new name must have the uses of the old one and no other, or a parameter or a library function of that name is in the way. A rename fails with a message (`RequestFailedException`) then, for a new name that is no name or that is taken, for the method of a `definterface` when the project has a `(.method x)` call, when a file with a broken form has the name at a place that is no known use (`ProjectIndex::unreadUseOf()`), and in a document outside of the project.
- Variable completions (`php/$_SERVER`) are the only items with an explicit `textEdit`: a client's word range stops at `$`, so plain `insertText` would give `php/$$_SERVER`. `CompletionHandler` measures the `$...` token but does not re-check the surrounding `php/`; that grammar lives in Api's `PhpInteropContextResolver`, do not fork it here.
