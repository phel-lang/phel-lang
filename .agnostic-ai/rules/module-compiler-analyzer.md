---
name: module-compiler-analyzer
description: 'Load when changing the compiler analyzer: interop shorthand, symbol resolution, destructuring, simplification, inlining or type tags.'
scope: src/php/Compiler/Domain/Analyzer
---

# Compiler Analyzer

Read `.agnostic-ai/rules/module-compiler.md` for the pipeline and constraints.

## Interop shorthand

Clojure-style interop spellings expand to `php/*` forms before analysis. Never register them as special forms: `LanguageSurfaceSpecTest` fails on a spec row with no dispatch entry.

- Call position (`AnalyzePersistentList`): `(.m obj …)`, `(.-field obj)`, `(\C/m …)`, `(\C. …)`.
- Value position (`TypeAnalyzer/QualifiedMemberExpander`, from `AnalyzeSymbol` when global resolution finds nothing): `\C/CONST` and `\C/$prop` → `php/::` (the sigil decides, no reflection), `\C/m` → `php/callable`, `\C/.m` → an `fn` of the receiver.
- `QualifiedMemberExpander` reflects the class to tell a static method from a constant. A name that is both resolves to the constant (so `\C/new` is not a constructor); an unloadable class falls back to the constant.
- `QualifiedMemberSyntax` is the one statement of how a class member is spelled. Call position, value position and `phel.core/set!` all use it; `set!` re-spells it in Phel because the stdlib cannot import `@internal` classes. It is purely lexical: `PhpClassLike` answers existence.
- `PhpIdentifier` validates raw host members, class segments and type tags before emission, including bytes above ASCII. Munge Phel declaration names before validation; host names are not munged. `ReservedDeclarationName` applies PHP type-name reservations separately, allowing keyword members and the type names `enum`, `resource` and `numeric`.

## Symbol resolution

Bare values and calls resolve in this order: lexical locals, own namespace definitions or interfaces, `:use` aliases, `:refer` bindings, core definitions. A qualified name keeps its explicit namespace.

Bare host symbols read by position, never by probing the class table (ADR 0016). `SymbolResolver::resolveBareHostSymbol()` reads an all-caps name as a global constant; `BareHostClass` re-reads it as a class wherever only a class can stand (member target in `PhpObjectCallSymbol`, `PhpNewSymbol`, `PhpCallableSymbol`), so `(WP_CLI/log "x")` emits `\WP_CLI::log("x")` whether or not the class loads. `BareHostClass` also recovers a class import that an own definition shadows. Lexical locals stay dynamic targets; `php/NAME` stays a constant. Never reintroduce probing: emitted PHP would depend on what the process had autoloaded, and the compiled-code cache freezes whichever ran first.

`PhpClassLike` is the one class-like existence predicate. It still answers for `:use` alias targets (asserted at compile time), lowercase-initial bare names (`stdClass`), and `Environment/AmbiguousBareHostWarner`, which warns when value position reads a constant that a loadable class shadows.

Bare `__FILE__` / `__DIR__` become `Ast/SourcePathNode`, not string literals. Keep them out of constant folding so a concatenation cannot erase the path before Build relocates artifacts. `LocalVarReferences` treats them as leaves.

`UnresolvedSymbolAdvisor` builds the unresolved-symbol error. A qualified symbol is searched only in its own namespace (alias resolved, plus `BundledSymbolIndex`); an unknown alias names the bundled namespace to require; a bare name from a bundled namespace names the `:require ... :refer`. `BundledSymbolIndex` regex-reads public defs from stdlib sources and never loads a namespace.

## PHP import aliases

`UseAliasRegistrar` rejects conflicting explicit targets with `PHEL004`. `NsSymbol` shares collision tracking across one `ns` form, so a later evaluation of the namespace can replace old imports. `UseAliasOrigin` separates replaceable default aliases from explicit imports. `NamespaceEnvironmentSerializer` keeps only the `default_alias` flag for imported targets.

## Local binding names

`TypeAnalyzer/SpecialForm/LocalBindingName` reserves `__phel_` for compiler variables, including local shadows. The environment indexes generated symbols separately from user symbols with the same spelling. Rebinding keeps parameter metadata.

`TrySymbol` gives a catch binding an inferred `object` type only after body analysis, and only when `LocalVarReferences::mayBeMutated()` proves it read-only. Argument or reference escapes, unknown callees or nodes, collection metadata and PHP caller-scope writers keep runtime dispatch. The walk includes nested fns; source symbol metadata stays untouched.

`BindingTypeInferrer` types a `let` or `loop` local bound to `(new C ...)` as `C` the same way: `LetSymbol` calls `graftLetConstructorTypes` after body analysis, and the loop graft checks before seeding. Later binding inits count as scope. Constructor inference follows fresh named `new` forms through `do` and matching `if` branches, including for a loop slot’s `recur` values. It cannot inherit a constructor type through an alias. Earlier inference ignores these late facts. Other init types still graft before the body.

## Sequential destructuring

`TypeAnalyzer/SpecialForm/Binding/Deconstructor/VectorBindingDeconstructor` gives `[a b & r]` an indexed path: one `iv (php/instanceof v PersistentVectorInterface)` binding, then each position reads `(php/aget v i)` under `(php/=== iv true)`, else the exact `first`/`next` walk (trailing `next` included), so lazy seqs realize the same cells and scalars throw where they did.

- A vector's `& r` is `(.cdr v)` after one position, `Destructure::nthNext(v, i)` after more.
- Test `(php/=== iv true)`, not bare `iv`: the truthiness adapter costs the list walk more than the fast path saves.
- Added bindings except `v` carry `ReturnTypeInferrer::SYNTHETIC_BINDING`, so `(fn [[x y]] 1)` stays unannotated.
- `[]` and `[& r]` get no test.

## Simplification

`TypeAnalyzer/Simplification/` runs after `ConstantFolder`:

- `PureExpressionDetector` lets `(do ...)` drop pure non-tail expressions.
- `CallInliner` inlines calls at opt level >= 2 (purity from `ConstantFolder` for known calls, `SymbolicPurityDetector` for structure). `^:pure` opts a `defn` in; the author owns correctness.
- `InlinableFunctions` stores a function's node in the environment only when `InlinableBody` finds something to splice, and only once its top-level form has run: a definition inside another form may never run, so its calls keep dispatching. `DefSymbol` drops the node an earlier definition left. Nothing else that outlives a compile may hold AST nodes: PHP's cycle collector walks everything alive each time it runs, and keeping every function doubled the time of a cold run. `DefnSideTableTest` walks the environment for them.

`UpdateLiteralFnLowering`: `InvokeSymbol` lowers an analyzed `(update m k (fn [v x ...] body) x ...)` with a literal single-arity `FnNode` into the `let` the runtime `update` runs.

- Gates: opt level >= 2; never on a `:redef` or `:dynamic` `update`.
- Bindings land in the caller's PHP frame, so only return position outside a `try` (`NodeEnvironment::isWithinTry()`, reset by a fn body).
- The body is analyzed once in its own env (macros see the real `&env`, params untyped); declining builds the ordinary `CallNode`.
- Params become `let` bindings under fresh PHP names (`ParamRenamer`); a nested fn declines, since its captures name the param. `ExpressionContextRebuilder` moves the body's value to expression position.
- The `let` is marked `LetNode::withSplicedFnBodyAfter()`: `TailCallRewriter` carries the mark, `CallInliner` and `LetSimplifier` leave it alone.
- Body and extra arguments must pass the `SpliceableBody` allowlist. Extra arguments are restricted because the closure captured enclosing locals before they ran. Keep it an allowlist: a denylist kept leaking.
- `recur` to the fn, rest, multi-arity or named fns, tagged params and any return type keep the closure.

## Type tags

`BindingTypeInferrer` and `ReturnTypeInferrer` graft `:tag` meta onto binding symbols. Propagate only analyzer-published types; never fabricate.

- A parameter has only the type that its author wrote. PHP converts an argument to the type in the signature, so a type guessed from the use changes the value: `int $x` for `(php/< x 10)` made 1 of 1.5. The library writes its types down, too.
- An inferred type has to hold for each value, also after an overflow: `php/pow` and `int + int` are no `int`, `%` always is.
- `DefSymbol` publishes an inferred return type to callers only for the library (`BundledNamespace`, since a package can start with `phel.`, too) and at level 2. Callers of a `^:redef` or `^:dynamic` definition do not use its return type at all. `with-redefs` and mocks replace a function with one that returns something else.

`DefSymbol` keeps the types of a function's parameters in the metadata of the definition (`:param-tags`), as it keeps the return type in `:tag`. What a caller needs must be in the metadata or in the compiled file: with only the caller changed, nobody analyzes the definition (`ChangedCallerCacheTest`).

- `SymbolResolver` hides `:param-tags` of a `phel.*` function from other namespaces. With a type added later, source that compiles today would not any more.
- `DefinitionRegistry::getDefinition()` returns the metadata of the definition that ran. While one compile unit has two definitions of a name and none ran, it keeps only what both say.

A struct, record or exception has a constructor fn with its name. Read that name through `TypeClass::reread()` in each class position, or `(new Oops)` builds an object of the fn's class and `(instance? Oops e)` is false.

`MacroArgumentWarner` warns about a macro in the place of a function that is called (`InvokeSymbol`, `ApplySymbol`): its value writes code, so `(apply or xs)` gives nonsense. Only for the functions of `phel.core` that surely call the argument, and not for `(apply m form env xs)`: a warning on right code can stop a program whose error handler throws.

`TagCanonicalizer` rewrites a tag naming a `:use` import, or a type of this or another namespace, to the rooted class where it is declared: `FnSymbol`, `AnalyzeBindingsTrait` (`let`/`loop`), `DefSymbol`, `ForeachSymbol`, `DefStructSymbol`, `DefInterfaceSymbol`. Union (list) and intersection (vector) tags are rewritten per member, since `PhpAttributeEmitterTrait` joins them verbatim. Downstream readers resolve through stateless `Shared\TagResolver`, never the active `:use` table. A new form binding a tagged symbol must canonicalize too, or imported tags emit unqualified.

Inferred tags replace AST symbols with metadata-bearing copies. `NodeEnvironment` clones share an object-keyed inferred-type table, so a late result (loop fixpoint) reaches nodes analyzed earlier. Never restore in-place `Symbol::withMeta()` mutation.

Emitter-side specialization by tag: `.agnostic-ai/rules/module-compiler-emitter.md`.
