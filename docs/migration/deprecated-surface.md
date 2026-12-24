# Migration: The Currently Deprecated Surface

Everything below still works today, except the four forms rejected as source in
`0.52.0`, which are marked as such. Everything below is scheduled for removal in
a future major release. This page is the single map of that surface: what the
item is, what replaces it, and the mechanical before/after.

Three related pages cover migrations that already finished, or are about to:

- [Upgrading 0.49 to 1.0](upgrade-0.49-to-1.0.md): the step-by-step version of everything removed for the major
- [Removed deprecated core functions](removed-deprecated-core-fns.md)
- [Backslash namespace separator to dot](backslash-to-dot.md) (deep dive on the
  one item below with its own tracking issue)

## How a deprecation announces itself

Everything the **compiler** knows about, syntax and definitions alike, goes
through one switch: `Phel\Compiler\Domain\Deprecation\DeprecationWarnings`. It
is off by default and reports when you ask for it.

Two things are outside it. A renamed CLI flag prints a one-line notice on stderr
unconditionally, because it is a single unmissable event rather than something
scattered through your source; see
[`phel mutate --reporter`](#phel-mutate---reporter) and
[cli-flag-conventions.md](../internals/cli-flag-conventions.md#renaming-an-option).
And the `\` namespace separator announces without the flag, because it is the one
deprecation scheduled for removal at the next major
([ADR 0014](../adr/0014-announce-the-separator-deprecation.md)).

Turn compiler deprecation warnings on with any of:

```bash
vendor/bin/phel run --warn-deprecations src/main.phel
PHEL_WARN_DEPRECATIONS=1 vendor/bin/phel test
```

```php
return PhelConfig::forProject()->withWarnDeprecations(true);
```

Uses inside phel's own bundled stdlib are suppressed, and so is anything under a
`vendor/` directory, so the output lists only code you own. Notices about a *definition* or a `\`-separated symbol are
deduplicated per `(file, subject)` pair, since one name can recur hundreds of
times in a file. Syntax notices are not deduplicated: each occurrence is a
separate edit you have to make.

Deprecation messages never name a concrete removal version on purpose: the
release such a message promises inevitably ships and the text goes stale.

## Namespace separator

`\` still parses as a namespace separator; `.` is the target form.

```phel
(ns my-app\core                       (ns my-app.core
  (:require phel\string :as s))         (:require phel.string :as s))

(phel\core/map inc xs)                (phel.core/map inc xs)
\Phel\Lang\ExceptionInfo              Phel.Lang.ExceptionInfo
```

Full detail, including what is and is not detected today, is in
[backslash-to-dot.md](backslash-to-dot.md). Tracked in
[#2827](https://github.com/phel-lang/phel-lang/issues/2827).

## A regex that is a string

A regex literal is a PHP pattern string. In 2.0 it gets a type of its own, and a
string given to `replace`, `replace-first` or `split` is text. The right column
works in both:

```phel
(s/replace path "/a+/" "b")           (s/replace path #"a+" "b")
(s/split line "/,/")                  (s/split line #",")
(json/encode {:match #"a+"})          (json/encode {:match (str #"a+")})
```

`#"a+"` matches characters and `"/a+/"` matches bytes. For bytes, write
`(re-pattern "/a+/")`. In 2.0 `string?` is false for a regex.

Nothing announces this yet. What else changes, and why, is in
[ADR 0025](../adr/0025-a-regex-is-a-string-until-2.0.md).

## A name that is also a PHP class

A `def` named like a PHP class hides that class in its namespace. PHP ignores case
in class names, so `error` hides `Error`. The compiler warns today and refuses it
in 2.0 ([ADR 0015](../adr/0015-a-php-class-is-named-with-dots.md)).

```phel
(defn error [text] ...)               (defn print-error [text] ...)
```

`phel.cli/error` is such a name. It works in every `1.x`, and its new name is
decided together with the refusal.

## The layout of `phel format`

In 2.0 `phel format` indents more bodies by two spaces, as Clojure code does:
those of `testing`, `comment`, `while`, `doto`, methods and `with-` macros, among
others.

```phel
(testing "adds"                       (testing "adds"
         (is (= 3 (+ 1 2))))            (is (= 3 (+ 1 2))))
```

There is nothing to do before 2.0. Then run `phel format` once and commit the
result by itself. The full list is in
[ADR 0026](../adr/0026-phel-format-keeps-its-layout-until-2.0.md).

## `phel mutate --reporter`

`--format` is the flag that picks an output format on every other command, so
`phel mutate` uses it too. `--reporter` still works and prints
`Warning: --reporter is deprecated; use --format instead.` on stderr. Passing
both with different values exits 2.

```bash
phel mutate --reporter=json -o var/mutation.json   phel mutate --format=json -o var/mutation.json
```

Tracked in [#3525](https://github.com/phel-lang/phel-lang/issues/3525).

## Redundant interop forms: `php/new`, `php/->`, `php/::`

`php/` marks host access: reaching a PHP function, a PHP array or a PHP
reference, none of which Phel has a word for. It is not a second spelling for
something Phel already says the Clojure way. These three were the second
spelling, so from `0.52.0` writing one is an error (`PHEL012`) and the
Clojure-style form is the only one. They stay the compiler's own target, so
nothing about the emitted code changes: `(new \C 1)` still becomes
`(php/new \C 1)` internally (ADR 0018).
Everything on the right has worked for a long time; what changed is that
the last positions needing a `php/*` fallback were closed
([#2881](https://github.com/phel-lang/phel-lang/issues/2881),
[#2883](https://github.com/phel-lang/phel-lang/issues/2883),
[#2887](https://github.com/phel-lang/phel-lang/issues/2887),
[#2907](https://github.com/phel-lang/phel-lang/issues/2907)).

```phel
(php/new \DateTime "2024-03-10")      (new \DateTime "2024-03-10")
                                      (\DateTime. "2024-03-10")

(php/-> d (format "Y"))               (.format d "Y")
(php/-> obj prop)                     (.-prop obj)

(php/:: \DateTime (createFromFormat   (\DateTime/createFromFormat
        "Y-m-d" "2024-03-10"))          "Y-m-d" "2024-03-10")
(php/:: \Foo BAR)                     \Foo/BAR
(php/:: \Foo $slot)                   \Foo/$slot
(php/oset (php/:: \Foo slot) v)       (set! \Foo/slot v)
```

A static property is the one member whose two spellings differ: the sigil reads
it (`\Foo/$slot`), and assignment takes the plain name, because a class constant
is not assignable and there is nothing to disambiguate
([ADR 0013](../adr/0013-static-property-spelling.md)).

Chaining needs nothing special: `(-> d (.modify "+1 day") (.format "Y-m-d"))`
threads with plain `->`, methods and properties alike.

**Writing a macro** whose method or class name is computed at expansion time is
the one case that used to force `php/->`. Build the head symbol instead:

```phel
`(~(symbol (str "." method-name)) ~receiver ~@args)   ; (.method recv args)
`(~(symbol "\\Phel" static-name))                     ; (\Phel/staticName)
```

The mutating forms are unaffected and stay: `php/aget`, `php/aset`,
`php/apush`, `php/aunset`, `php/oset`, `php/ref` and `php/callable` each reach
a PHP capability with no Clojure counterpart. `phel.core` spells the common
ones at top level (`aget`, `aset`, `aclone`, `alength`, `set!`).

Tracked in [#2877](https://github.com/phel-lang/phel-lang/issues/2877).

## `set-var`

`set-var` writes a var's **root**, which Clojure calls `alter-var-root`. Its
name reads like Clojure's `set!`, which does the opposite (it assigns the
current thread-local binding and throws when there is none), and since
[#2905](https://github.com/phel-lang/phel-lang/pull/2905) Phel has that `set!`
too, so the misleading name now sits next to the thing it is mistaken for.

```phel
(set-var *x* 3)                       (alter-var-root #'*x* (constantly 3))
```

`alter-var-root` takes a var and a **function**, so a plain value goes through
`constantly`. To assign only the current `binding` frame, that is `(set! *x* 3)`.

`binding` and `with-redefs` still expand into `set-var`: an emitted `set-var`
inside an open frame is what records the rebinding. That is why `set-var` is
rejected as *source* from `0.52.0` rather than removed. A `set-var` written in a
file is an error (`PHEL012`); one a stdlib macro expands into keeps working, and
the two are told apart by where the head was written (ADR 0018).

Tracked in [#2888](https://github.com/phel-lang/phel-lang/issues/2888).

## `to-php-array`

`to-array` is the Clojure-aligned spelling, and it already existed as an alias
of `to-php-array`. The names have swapped roles: `to-array` holds the
conversion and `to-php-array` is the deprecated alias, to be removed at the
next major.

```phel
(to-php-array coll)                   (to-array coll)
```

Behaviour is identical for every input, `nil` included, which both spellings
answer with an empty PHP array.

Both give an **indexed** array. A map becomes an indexed array of `[key value]`
pairs, not an associative array, and that has not changed either:

```phel
(to-array {:a 1})                     ; => [[:a 1]]
(phel->php {:a 1})                    ; => ["a" => 1]
```

`phel->php` is the conversion that produces an associative array, recursively.

Tracked in [#3076](https://github.com/phel-lang/phel-lang/issues/3076).

## Key-first map destructuring

Deprecated in 0.51.0 ([#3115](https://github.com/phel-lang/phel-lang/issues/3115)).
Binding-first is the Clojure order; key-first keeps working through 1.x and
reports under `--warn-deprecations`.

```phel
(let [{:a x} m] x)                    (let [{x :a} m] x)
```

## Deprecating your own definitions

The mechanism is not phel-specific. Any `def`/`defn` carrying
`:deprecated` metadata warns at every call site once warnings are enabled, so
a library can put its consumers on the same migration path:

```phel
(defn old-parse
  "Parses a config string."
  {:deprecated "1.4.0"
   :superseded-by "parse-config"}
  [s]
  (parse-config s))
```

`:deprecated` accepts a version string (rendered as "since 1.4.0"), any other
string (rendered verbatim as the reason), or `true`. `:superseded-by` is
optional and names the replacement. Both keys also show up in `phel doc`.
