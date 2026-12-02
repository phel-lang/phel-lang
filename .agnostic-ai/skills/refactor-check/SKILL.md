---
description: Read-only SOLID and module-boundary review of a file or directory.
argument-hint: "[file-or-directory]"
context: fork
agent: Explore
allowed-tools:
  - "read"
  - "Glob"
  - "Grep"
---

# Refactor Check

Read the files named in the argument and report design problems. Change nothing.

## What to check

| Check | Symptoms |
|---|---|
| Single responsibility | A class hard to name without "And" or "Manager"; unrelated methods |
| Open/closed | `switch` or `if` chains that grow with each feature |
| Substitution | `instanceof` checks; overrides that change behavior |
| Interface segregation | Empty or "not implemented" methods |
| Dependency inversion | `new` in domain logic; code that needs the file system to test |
| Errors | Generic exceptions; failures caught late |

Architecture: check the file against `.agnostic-ai/rules/module-map.md` and its module's `.agnostic-ai/rules/module-<name>.md`. Cross-module calls go through facade contracts, `Shared` holds only pure cross-cutting code, and no new dependency cycle appears. Compiler phases stay in the order in `.agnostic-ai/rules/module-compiler.md`.

Phel source (`src/phel/`): kebab-case names, `:doc` on every public definition, `:see-also` as strings, Clojure-aligned behavior. Conventions: `.agnostic-ai/rules/phel.md`.

## Report

Group findings as high, medium and low priority. For each: the principle or rule, `path:line`, the problem and a suggested change. End with refactoring steps in a safe order.
