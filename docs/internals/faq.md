# Internals FAQ

Grouped by reader.

## PHP developer

**Interpreter or compiler?** Compiler. Each top-level form lowers to PHP source, written to a file, then `require`d. No runtime AST walker.

**What does emitted PHP look like?** Cached files under `.phel/cache/` after one `phel run`, or the `--PHP--` section of any fixture in `tests/php/Integration/Fixtures/`. Regular PHP calling `\Phel::*` with dot-form registry keys like `"phel.core"`.

**Why `\Phel::addDefinition()` instead of plain functions?** Phel namespaces are runtime values (see [runtime.md](runtime.md)). A single static surface tracks definitions, metadata, and reloads; one `require` registers a whole namespace with no per-definition class-loading.

**How does `(my-fn arg)` reach my PHP?** Phel function: compiles to a class with `__invoke`, call site emits `(($lookup))($arg)`. Interop: `(.method obj arg)` and friends compile to literal `$obj->method($arg)`. See [special-forms.md](special-forms.md).

**Xdebug, Psalm, PHPStan?** Yes, on the generated PHP. Source maps point traces back to `.phel`. `composer test-quality` runs Psalm + PHPStan on `src/php/`.

**Call cost?** Function: one `__invoke` plus arg unpacking, negligible. Collections: trie-backed, O(log32 n) with small constants. See [benchmarks.md](benchmarks.md).

## Coming from Clojure

**Missing features.** No agents, no STM/refs (use `Atom` + `swap!`), no `core.async` (Phel has fibers + futures via `Fiber/`, see [async](https://phel-lang.org/documentation/language/async/)). These are stated non-goals, not gaps: see [the language surface spec](../spec/language-surface.md#stated-non-goals).

**Something behaves differently from Clojure.** Check [clojure-divergences.md](../spec/clojure-divergences.md) first. Everything listed there is deliberate and pinned by the nightly `clojure-test-suite` run; anything else is worth an issue.

**Present.** `defprotocol` / `extend-type` / `extend-protocol` / `satisfies?` and `defrecord` live in `src/phel/core/protocols.phel`. `definterface` is the lower-level PHP-interface form; `defstruct` the lower-level fixed-key map.

**Real persistent collections?** Yes. `PersistentVector` (32-way trie), `PersistentHashMap` (HAMT), `LazySeq` (per-element realisation). Under `Lang/Collections/`.

**Hygienic macros?** Quasiquote namespace-qualifies symbols at read time. `x#` inside a quasiquote expands to a fresh gensym consistent within that quasiquote. See [macros.md](macros.md).

**REPL? nREPL?** Both. `phel repl` is interactive. `phel nrepl` runs over bencode/TCP. See [REPL & nREPL](https://phel-lang.org/documentation/tooling/repl/).

**`recur` and tail calls.** Loop body becomes `while (true) { ... }` rebinding parameters. No stack growth. PHP has no TCO; `recur` does not need it.

## Modifying the compiler

**Where to start.** `.agnostic-ai/rules/module-compiler.md` for facade overview, then [compiler.md](compiler.md). Most edits hit one of:

- `Compiler/Domain/Analyzer/TypeAnalyzer/SpecialForm/`
- `Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/`
- `Compiler/Domain/Reader/`
- `Compiler/Application/Lexer.php`

**Inspect a single phase.** Facade hooks:

```php
$tokens = $facade->lexString('(print "hi")');
$tree   = $facade->parseAll($tokens);
$read   = $facade->read($tree->getChildren()[0]);
$ast    = $facade->analyze($read->getAst(), NodeEnvironment::empty());
$emit   = $facade->compile('(print "hi")', new CompileOptions());
```

**Add a special form.** [special-forms.md](special-forms.md#adding-one). Most common miss: dispatch wiring in `AnalyzePersistentList`.

**Add a core function.** Pure Phel: `src/phel/core/...` with `:doc`, `:see-also`, `:example`. Run `composer test-core`. Needs PHP: thin wrapper under `src/phel/...` calling a PHP helper, run `composer test-compiler` + `composer test-core`.

**`NodeEnvironment` context.** `Expression`, `Statement`, `Return`. Analyzer picks by position (function body's last form: `Return`; `if` branch in expression position: `Expression`). Wrong PHP output is usually a wrong context, not an emitter bug. Helpers: `withReturnContext()`, `withStatementContext()`, `withExpressionContext()`.

**Broken integration fixture.** Update only if new PHP is intentional. Verify by hand first. The `fixture-reviewer` agent (`.agnostic-ai/agents/fixture-reviewer.md`) audits drift.

**Run one test.**

```bash
./vendor/bin/phpunit --filter=test_method_name
./vendor/bin/phpunit tests/php/path/to/Test.php
./bin/phel test tests/phel/path/to/test.phel
```

## Building tools around Phel

**Public API.** [The stability policy](../stability.md#public-php-api) names the covered facades and types. `CompilerFacade`, `BuildFacade` and `FormatterFacade` are public; `ApiFacade` and `LintFacade` are internal tooling. Each module's `.agnostic-ai/rules/module-<name>.md` documents its operations. `Lsp/` and `Nrepl/` are internal worked examples.

**Run compiler without CLI.** Bootstrap Gacela, fetch `CompilerFacade`, call `compile()` / `eval()`. `tests/php/Integration/` does this.

**Source locations.** Every readable form, AST node, and emitted line carries a `SourceLocation` (file + line + col). Parse tree node: ask first/last token. AST node: stored in constructor. Emitted PHP: reverse via source map in `Compiler/Domain/Emitter/OutputEmitter/SourceMap/`.

**Macroexpand from PHP.** `CompilerFacade::macroexpand1($form)`, `macroexpand($form)`. Returns Phel forms. Same path nREPL uses.

**Introspect a namespace at runtime.** `ApiFacade` provides symbol search, doc, `:see-also` and source locations for Phel's own tooling; its PHP API is internal. A PHP host can inspect definitions through `\Phel` and the public `Lang\Registry` methods.

**Cache invalidation.** There is none. The key of a compiled file is made of its source, the keys of the namespaces it requires, the optimization level, the Phel version and the declared `cache-env-vars`, so it is right or not found. Local generated-code change: `phel cache:clear` or `rm -rf .phel/cache/`.

**A macro that reads the environment.** Macro expansion runs at compile time, so `(php/getenv "MY_MODE")` inside a macro bakes the current value into the emitted PHP. The key knows nothing about it, so a later run with another value gets the old expansion. Name the variable in `cache-env-vars` (`PhelConfig::withCacheEnvVars(['MY_MODE'])`) and the flip becomes a miss; only the hash of the value is stored. It is one fingerprint for the whole project, so alternating between values recompiles everything each way: a `cache-dir` per value keeps both warm.

## Bug hunting

**"Cannot resolve symbol X".** `AnalyzeSymbol` checks locals, then current-ns globals, then `use` aliases, then `phel.core`. Miss: `SymbolSuggestionProvider` builds a suggestion and throws with `SourceLocation`. Common cause: missing `(require ...)`.

**"Type X cannot be coerced" or unexpected `nil`.** Run `(macroexpand-1 'form)`. Often a macro expansion surprise.

**Compiles fine, runtime is weird.** Read the cached `.php`. Surprising emit usually means an analyzer bug (wrong context, wrong recur frame, wrong locals). The emitter only transcribes.

**`Lang/` change breaks ten modules.** Working as designed. `composer test` before push. Faster signal: `composer test-compiler`.

## Source map

| Question | File |
|----------|------|
| Special forms list | `src/php/Lang/Symbol.php` (`NAME_*`) |
| Special form analysis | `Compiler/Domain/Analyzer/TypeAnalyzer/SpecialForm/` |
| Node emission | `Compiler/Domain/Emitter/OutputEmitter/NodeEmitter/` |
| Reader macros | `Compiler/Domain/Reader/ExpressionReader/` |
| Quasiquote rewrite | `Compiler/Domain/Reader/QuasiquoteTransformer.php` |
| Macro expansion | `Compiler/Application/MacroExpander.php` |
| AST nodes | `Compiler/Domain/Analyzer/Ast/` |
| Module API | each `*Facade.php` + `.agnostic-ai/rules/module-<name>.md` |
