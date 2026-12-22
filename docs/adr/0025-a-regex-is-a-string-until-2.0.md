# ADR 0025: A regex is a string in 1.x and gets a type of its own in 2.0

- **Status**: Accepted
- **Date**: 2026-12-22

## Context

A regex literal compiles to a PHP pattern string: `#"a"` is `"/a/u"`. A regex and
a string are the same value, so a function that takes either one has to guess.
`phel.string/replace` reads `"/local/"` as a regex, although it can be a piece of
a path ([#4026](https://github.com/phel-lang/phel-lang/issues/4026)). Clojure has
no such doubt, because `java.util.regex.Pattern` is a type.

A type changes what working code does: `(string? #"a")` is true today, and a
regex is found under its pattern string in a map. The
[spec](../spec/clojure-divergences.md) says that a regex is a PHP pattern string,
and code that compiles on `1.0.0` keeps its meaning in every `1.x`.
[#4027](https://github.com/phel-lang/phel-lang/issues/4027) asked for the type in
2.0 and left some points open.

## Decision

**In 1.x a regex stays a PHP pattern string.** A function that takes a string or
a regex decides by the shape that the spec describes. No option and no second
literal changes that.

**In 2.0 `#"..."` and `re-pattern` give a `Phel\Lang\Regex`:**

1. `string?` is false for it, and `type` answers `:regex`.
2. Two regexes with the same pattern and flags are equal and have the same hash,
   as today and as in Basilisp. Clojure compares them by identity, so there two
   equal literals are different map keys.
3. It is `Stringable` and gives the delimited pattern, `"/a/u"`. So `str` answers
   what it answers today, and `php/preg_match` takes a regex as it is. Compiled
   code has no `strict_types`, which would forbid that. Clojure's `str` gives the
   body, `"a"`.
4. `pr-str` gives what the reader turns into the same regex: `#"a"`, as in Clojure.
5. `replace`, `replace-first` and `split` go by the type. A string is always
   text: `(replace path "/local/" "/opt/")` replaces what it says.
6. `re-find`, `re-matches` and `re-seq` still take a delimited pattern string.
   Nothing else is expected there, and PHP code has patterns as strings.
7. EDN, JSON and transit have no regex, so writing one is an error. Written as a
   string it would come back as text, and nobody would notice.
8. It has no metadata, as in Clojure.

## Consequences

- `"/local/"` stays ambiguous for all of 1.x. `php/str_replace` replaces that
  text literally.
- Code can be ready today: write a regex as `#"..."` or with `re-pattern`, never
  as a slash-delimited string, do not ask `string?` about it, and use `(str re)`
  where a string is needed.
- 2.0 changes every compiled file that has a regex literal, fixtures included.
- The last 1.x releases have to announce it, as
  [ADR 0014](0014-announce-the-separator-deprecation.md) does for `\`. The
  compiler can see a slash-delimited string literal that is given to `replace`,
  `replace-first` or `split`.

## Enforcement

`test-a-regex-is-a-pattern-string` in `tests/phel/core/regex-functions.phel` pins
the 1.x half. Nothing enforces the 2.0 half before there is code for 2.0.

## Alternatives considered

- **Add the type in a 1.x minor.** Breaks `string?` and every function that takes
  a regex for a string, which the 1.0 promise rules out.
- **Turn it on in `phel-config.php`.** Libraries would have to work both ways.
- **Mark the string.** A PHP string cannot carry a mark, and a wrapper is the type.
- **Keep strings for good.** `replace` could never be sure what it was given.

## See also

- [Clojure divergences](../spec/clojure-divergences.md), "Pattern objects" and
  "Regex replacement strings follow PHP"
- [Deprecated surface](../migration/deprecated-surface.md#a-regex-that-is-a-string),
  what changes in code
- [ADR 0014](0014-announce-the-separator-deprecation.md)
