# ADR 0026: `phel format` keeps its layout in 1.x and indents bodies like Clojure in 2.0

- **Status**: Accepted
- **Date**: 2026-12-24

## Context

`phel format` indents the body of `let`, `when` or `defn` by two spaces, as
Clojure code does. It has such a rule per form. `testing`, `comment`, `while`,
`doto` and others have none, so their body goes under the first argument, or one
space in when the head stands alone:

```phel
(testing "adds"                       (testing "adds"
         (is (= 3 (+ 1 2))))            (is (= 3 (+ 1 2))))
```

The right side is what [cljfmt](https://github.com/weavejester/cljfmt), the usual
Clojure formatter, writes. Editors and people who know Clojure write it, too, and
`phel format` moves it back.

A rule is one entry in a table, so adding it looks like a small fix. But
`phel format --dry-run` ends with exit code 1 when a file would change, and
projects run it in CI. In this repository the rules of cljfmt move about 600
lines in 38 of 384 files, most of them tests. Only spaces change.

## Decision

**In 1.x every form keeps the layout of `1.0.0`.** A fault, such as a layout that
changes again on the second run, is still fixed. A form that is new in a 1.x
release gets its rule in that release.

**In 2.0 `phel format` indents as cljfmt does by default, all in one release.**
What moves two spaces in:

| Where | What |
|---|---|
| `comment`, `future`, `with-out-str` | a body that starts on its own line |
| `cond->`, `cond->>`, `doto`, `match`, `testing`, `while` | the same, after the first argument |
| `are`, `as->`, `deftype` | the same, after the second argument |
| `use-fixtures`, and any name that starts with `with-` or `def` and has no rule of its own | every line after the first |
| a method in `deftype`, `defrecord`, `reify`, `defprotocol`, `extend-type` or `extend-protocol`, and a function in the bindings of `letfn` | its body |

The name patterns are those of cljfmt, which leaves out names such as `default`.
They cover the macros of a project, such as `with-db`. A form that only Phel has,
such as `foreach`, keeps its rule.

## Consequences

- Upgrading Phel within 1.x does not turn a `phel format --dry-run` job red
  because of a new taste in layout.
- Until 2.0, tests look different from Clojure tests.
- With 2.0 a project runs `phel format` once and commits the result by itself.
  Listed in `.git-blame-ignore-revs`, that commit stays out of `git blame`.

## Enforcement

`FormatterFacadeTest::test_a_form_keeps_its_layout_in_1_x` pins the 1.x half.
Nothing enforces the 2.0 half before there is code for 2.0.

## Alternatives considered

- **Add the rules in a 1.x minor.** Compiled code stays the same, but a job that
  was green fails after an update nobody expects to touch their files.
- **A config key that turns them on in 1.x.** Two layouts to test and explain, for
  a choice that ends with 2.0.
- **Only `testing`, `comment`, `while` and `doto`.** The rest would need a second
  round of reformatting.
- **Keep the layout for good.** Every Clojure user meets it in their first test.

## See also

- [Deprecated surface](../migration/deprecated-surface.md#the-layout-of-phel-format)
- `.agnostic-ai/rules/module-formatter.md`
