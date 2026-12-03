---
name: php
description: PHP code style, typing, module boundaries and PHPUnit conventions
globs:
  - src/php/**
  - tests/php/**
---

# PHP Conventions

- Style: PER-CS 3.0 through php-cs-fixer and Rector; PHPStan level 9, Psalm level 1.
- The post-edit hook runs php-cs-fixer on each edited PHP file, which deletes an unused `use`: add an import in the same edit as its first use.
- `final` classes unless inheritance is needed; `readonly` properties where possible.
- `@template` parameters start with `T` (`TKey`, `TValue`) so they never read as a class name. `@phpstan-type` aliases do not: they are file-scoped, and some mirror external spec names (the LSP handlers).
- Before adding a Facade, Factory, Provider or cross-module call, read `.agnostic-ai/rules/module-map.md`.
- Tests: snake_case methods (`test_it_does_something()`), suites `unit` and `integration`. Use attributes (`#[DataProvider('name')]`, `#[Test]`): PHPUnit 12 ignores docblock annotations, so a `@dataProvider` test runs without data.
