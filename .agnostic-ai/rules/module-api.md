---
name: module-api
description: 'Load when changing src/php/Api: REPL completion, function docs, diagnostics, project index, jump-to-def, find-references, PHP-interop tooling.'
scope: src/php/Api
---

# Api Module

Editor and REPL tooling over the compiler: completion, docs, diagnostics, project index, definitions, references, PHP interop help.

## Facade

Every method except `createApiDaemon()` is on `Phel\Shared\Facade\ApiFacadeInterface`, injected by Lint, Lsp, Mcp, Nrepl, Run and Watch. `ApiDaemon` is an `Infrastructure` stdio adapter used only by `ApiDaemonCommand`, so it stays off the contract. Contract transfers live in `Phel\Shared\Api`; `Transfer/` holds only interop reflection types, which never cross the facade.

## Dependencies

- `RunFacadeInterface`: namespace resolution, directory listing. `CompilerFacadeInterface`: lex, parse, read, analyze. Analysis goes through compiler facade phases only.
- `Api <-> Run` is the only mutual provider pair (`.agnostic-ai/rules/module-map.md`). Providers name the concrete `ApiFacade` in method bodies (Gacela resolves by class); keys, getters and collaborators type `ApiFacadeInterface`. `ModuleDependencyCycleTest` pins `ApiProvider`/`RunProvider` as the only two files.
- `ApiConfig::githubRef()` returns `VersionFinder::LATEST_VERSION`.

## Analysis

- `SourceAnalyzer` stages, wired in `ApiFactory::createSourceAnalyzer()`: Preload, LexAndParse, ReadAndAnalyze.
- `PreloadDependenciesStage` really evaluates `phel.*` and the file's dependencies. `ReadAndAnalyzeStage` therefore wraps its pass in `GlobalEnvironment::enterAnalysisMode()`/`leaveAnalysisMode()`; without it every top-level `def` raises `DuplicateDefinitionException`. A new stage re-analyzing loaded sources needs the guard too.
- The pass never evaluates a `def`. `ReadAndAnalyzeStage` skips a form whose macro expansion failed only for that reason (`UnevaluatedDefinitionException`, raised by `InvokeSymbol`), so it reports no `PHEL005` that `phel run` would not raise (#3621). That covers a macro whose fn was analysed but never run, or a PHP `Error` from a macro whose arguments name a definition absent from the runtime registry. Report every other failure (`(defstruct 1 [x])`, `(def ^:macro m 1)`).
- `GlobalEnvironment` records which pass defined each analysis-only name. `setNs` in analysis mode drops that namespace's macros from earlier passes, so LSP and api-daemon stop expanding a deleted `defmacro`; other `def`s stay, so a `load`ed file linted alone resolves its loader's `defn`s.
- Saved-source daemon requests (`analyzeDaemonSource`) refresh project compiler and scan state; `DaemonSourceAnalyzer` replays the latest unsaved buffers so cross-buffer definitions stay available. A saved secondary file preloads its owning primary; an unsaved secondary buffer skips it so disk signatures do not override buffer signatures.
- `Shared\Api\Diagnostic::fromLocatedException()` builds every analyzer diagnostic (`errorCode`, `suggestions`, catalog `fix`), so `phel analyze` and `phel lint` agree. Columns are 1-based. `phel analyze` reports absolute paths and exits 1 on an error diagnostic, 2 on a missing or unreadable path.
- Literal `load` paths resolve through `Shared\LoadedSourceLocator`, also used by the lint cache.
- `ProjectIndexer` re-reads every file, but `SymbolExtractionCache` keeps each file's extraction by path and content hash for the process, and `retain()` forgets files an index pass no longer saw, so a long-lived caller (MCP, api-daemon, LSP) re-extracts only changed files. It reads each file once by its real path, also when a link or a second root leads to it. `$openTexts` count instead of the files, and a new document counts without one.
- `DefinitionReader` knows which forms define something and which names a form adds: `->Point`, `map->Point` and `Point?` have the place of `Point` and `Definition::$derivedFrom`. A method of a protocol is a definition of the namespace of the protocol. A new defining form of `phel.core` goes into `DefinitionReader`, a new form with method bodies into `ReferenceCollector::IMPLEMENTATIONS`.
- What some places mean depends on another file: `Suit/hearts`, `^Point p` and `(Point. 1)` are uses of a type only when there is one, and `(area [s] 1)` in an `extend-type` belongs to the protocol above it. `ReferenceCollector` keeps such a place with the type or protocol it names, and `DefinitionTable` answers when all files are read, for the index and for `SymbolAtPoint`. A key with a leading backslash is a PHP class. `RequiredNames` gives a part of a namespace (`in-ns`) the aliases, `:refer`s and imports of its `ns` form.
- `ProjectIndex::$unread` (`UnreadSourceCollector`): each file with a broken form. A missing quote swaps code and strings from there on, in front of the error, so the whole text counts, and a tool that has to know every use asks `unreadUseOf()`. An `ns` form is also broken when a bracket at the wrong place leaves a clause out or takes code in. A file whose `ns` form cannot be read is not in the index.
- `ProjectIndex::$files` are the files of the project: those below a root, each one once by its real path, an open text instead of the file, and new documents (`untitled:Untitled-1`). A link to a directory is not followed, as in the compiler.
- `BindingForms` lists the forms that bind names and what each part of them sees, in the order of the compiler. `LocalScopes` (definition, hover, references, rename) and `LocalNames` (completion) follow its steps. A new binding macro of the library goes there, and into the text-based lists of `PhpInteropContextResolver` (types of PHP receivers). A macro of a project is an ordinary call.
- `ReferenceCollector`: a quoted name counts as a use, because macros build code from them (`(list 'total x)`). Only `'total` in a file with `{:syms [total]}` is a key.
- `NameReader` takes the word under the caret from the lexer, so nothing else decides which characters a name has. `FormReader` reads the outermost form around the caret; when a bracket is missing it closes the text up to the caret.
- `SymbolAtPoint` reads a word in a source as the compiler does: a local, a `:refer`red name, an alias, its own namespace, then `phel.core`. A `phel.*` function comes from `LibraryFunctionFinder` and is not in the project index, which rename and workspace symbols read.
- A file that starts with `in-ns` belongs to that namespace in the index, and its names go through the requires of the file with the `ns` form.
- `ProjectIndex::$namespaceRequires` (each namespace's `:as` aliases and `:refer` names) lets `SymbolResolver` resolve `repo/find-user`; it stays out of `toArray()`, so the api-daemon wire shape is unchanged.

## Docs and signatures

- Signatures: a fenced `phel` block a docstring spells out (`DocstringSignatureParser`, used by the native catalog), else the `:arglists` keyword metadata, a list of parameter vectors (`ArglistSignatureParser::fromMeta`). `defn` writes no fenced block since #3997, so every Phel definition's signatures come from `:arglists`.
- `Infrastructure/NativeSymbolCatalog`: docs for special forms and built-ins with no `.phel` source. Special forms (`load`, `in-ns`, `use`) need an entry to show in `phel doc`. Its `signatures` **override** runtime ones and go stale: omit them when the symbol has a runtime definition.
- `phel doc <x>` is a similarity search (`similar_text` >= 45%) in `Application/FunctionDocSearch`, shared by `DocCommand` and `searchFunctionDocs()` (the MCP `doc` tool, whose `$alsoNamespaces` adds project namespaces to the standard library; the loader loads them itself). `PhelFunctionRuntimeLoader` adds what is missing to the running session and clears nothing: the precompiled library of a PHAR comes in by `require_once` and cannot be loaded twice. No match is not an error: text prints "No function matches", json gives `[]`, both exit 0 (`DocCommandTest`).
- Show a namespace through `Domain/RegistryNamespace::sourceName()`. The registry stores `phel.http-client` as `phel.http_client`, so only `phel.*` is decoded; `my_app` and `my-app` are different namespaces (#3645).

## PHP interop (`Application/Php*`)

- Everything degrades to empty or null on unknown types or reflection failure.
- `PhpSymbolCatalog` is the single home for `php/` symbol sets. `SUPERGLOBALS` is shared by `ReplCompleter` (REPL/nREPL) and `PhpInteropReflector` (LSP).
- `PhpInteropContextResolver`: a `let` binding counts only before the cursor and while its form is still open there, nearest first. A capitalised bare name with no alias or binding is a global class; `Foo.Bar` reads as `Foo\Bar`. Dot-shorthand receivers *follow* the cursor (`CursorText::firstTokenAfter`). Match `php/$NAME` (superglobals) *before* `php/<fn>`: `$` is not a word character.
- `PhpInteropReflector::isInstantiable` guards `new` help (not interfaces, abstract classes or enums). Static properties show sigil-first, `$prop` (ADR 0013).
