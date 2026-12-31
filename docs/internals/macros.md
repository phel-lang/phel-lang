# Macros

Compile-time function. Takes Phel forms, returns Phel forms. Analyzer replaces the call with the result. The emitter never sees the macro.

## Mechanism

`(defmacro when [test & body] ...)` is a `def` whose metadata carries `:macro true` (read by `DefSymbol`, stored in `Registry`). At runtime it is a function. At compile time, the analyzer:

1. Sees `(when x y)`.
2. Resolves head to `GlobalVarNode`.
3. Checks `isMacro() === true`.
4. Calls the function now: form, env, then args.
5. Analyses the returned form in place.

Source: `Compiler/Application/Analyzer.php` (macro branch), `Compiler/Application/MacroExpander.php`. Top-level forms compile + eval one at a time, so `defmacro` is available to subsequent forms in the same file.

## `macroexpand-1` vs `macroexpand`

`CompilerFacade`:

- `macroexpand1($form)`: expand once. Not a macro head: unchanged.
- `macroexpand($form)`: fixed point.

`(macroexpand-1 'form)` and `(macroexpand 'form)` do the same in Phel (`src/phel/core/macroexpand.phel`), at a prompt too, and also take a host value such as `#inst`.

```phel
(macroexpand-1 '(when x y z))
;; => (if x (do y z))

(macroexpand '(or a b c))
;; => (let [__phel_1 a] (if __phel_1 __phel_1 (or b c)))
```

Outermost only. No recursion into subforms (analyzer's job): the nested `(or b c)` above stays unexpanded because it is not at the head.

## Macro arguments

`(my-macro a b c)` invokes `myMacro($form, $env, a, b, c)`:

- `$form`: full call list including head. Useful for source location.
- `$env`: Phel map of locals (empty for top-level / `macroexpand-1`).
- Remaining args: unevaluated argument forms.

Matches user-facing `&form` / `&env`.

## Quasiquote

`Compiler/Domain/Reader/QuasiquoteTransformer.php` rewrites `` `(...) `` before the analyzer:

| Input | Output |
|-------|--------|
| `` `x `` | `(quote x)` |
| `` `~x `` | `x` |
| `` `(a b) `` | `(apply list (concat (list (quote a)) (list (quote b))))` |
| `` `(a ~x) `` | `(apply list (concat (list (quote a)) (list x)))` |
| `` `(a ~@xs b) `` | `(apply list (concat (list (quote a)) xs (list (quote b))))` |
| `` `[a ~x] `` | `(apply vector (concat (list (quote a)) (list x)))` |

Every collection form goes through `concat` and is rebuilt by `apply`, so a splice can contribute any number of elements. `~` is the unquote token; `,` is whitespace. Check any case with `(read-string "`(a ~x)")`.

`~` and `~@` outside quasiquote raise `PHEL210` at the marker. Unquote reads its operand one quasiquote level out, so a nested unquote needs another enclosing quasiquote. Splicing directly under quasiquote, without a collection, raises `PHEL202`.

Symbols inside quasiquote get namespace-qualified to the *defining* namespace. Easy half of hygiene: `` `(map f xs) `` resolves to `phel.core/map` regardless of caller shadowing.

## Auto-gensym (`x#`)

Hard half of hygiene: binding names. Inside a quasiquote, trailing `#` produces a fresh gensym consistent within that quasiquote.

```phel
`(let [x# 1] (+ x# x#))
;; => (let [x__1 1] (+ x__1 x__1))
```

`Compiler/Domain/Reader/GensymContext.php`: per-quasiquote map from base `"x__"` (the `#` is stripped and `__` appended) to a generated `Symbol`. First sight: `Symbol::gen("x__")` (→ `x__N`). Subsequent: reuse. New context per top-level quasiquote.

Explicit form: `(gensym)` or `(gensym "prefix")`.

## Common bites

- **Order matters.** `defmacro` only affects later forms. `(defmacro foo ...)` and `(foo ...)` in the same compilation unit will not see each other. Split them.
- **Return Phel data, not PHP values.** `(rand)` in a macro body bakes one number into source.
- **Compile-time side effects fire during compile.** `println` in a macro runs at build, not runtime.
- **`macroexpand` ends on `equals()`.** A macro that produces a structurally identical form terminates fine. A non-converging chain is a bug.

## Debugging

| Tool | Shows |
|------|-------|
| `(macroexpand-1 'form)` | One expansion |
| `(macroexpand 'form)` | Fixed point |
| `Compiler/Application/MacroExpander.php` | Resolution + invocation path |
| `tests/php/Integration/Fixtures/<form>/` | Round-trip checks |

## See also

[special-forms.md](special-forms.md), [compiler.md](compiler.md), `Compiler/Domain/Reader/QuasiquoteTransformer.php`.
