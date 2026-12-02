---
name: phel
description: Phel language conventions for source and test files
globs:
  - src/phel/**
  - tests/phel/**
---

# Phel Conventions

- Names: kebab-case; `defn-` for private functions; a namespace matches its path (`phel.core`, `phel.string`).
- Docs: every public definition needs `:doc`, and a new one needs an `:example` (`PublicSymbolDocumentationTest` holds both; the missing-example count only goes down). Add `:see-also` with names as strings: `["map" "filter"]`.
- Comments: `;;` on its own line, `;` after code, `#_` drops the next form.
- Semantics: follow Clojure where possible. Prefer `conj` over `put`, and `defstruct` over PHP classes for data. Build arrays with `php-indexed-array` / `php-associative-array`; raw `php/array` only in core bootstrap that loads before `core/arrays`, in those constructors themselves, and on measured hot higher-order paths.
- Commas are whitespace everywhere, quasiquote included (`~` unquotes, `~@` splices). As in Clojure, use them only between pairs of a single-line map, `{:a 1, :b 2}`, and never in multi-line maps, vectors, lists or calls; `phel format` keeps commas but never adds them.
- The post-edit hook runs `./bin/phel format` on each edited `*.phel` file. Check without writing: `./bin/phel format --dry-run <file>`.

## Tests

- `tests/phel/<path>.phel` declares `(ns phel-test.<path> (:require phel.test :refer [deftest is]))`.
- `phel test --parallel` also runs each fixture namespace under `tests/phel/fixtures/` on its own, so each one requires every namespace it uses.
- Run one file with `./bin/phel test tests/phel/<file>`; evaluate a form with `./bin/phel eval '<form>'`.
