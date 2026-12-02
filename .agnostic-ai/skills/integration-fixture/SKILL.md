---
description: Add a compiler .test fixture for one behavior.
argument-hint: "[category] [name]"
disable-model-invocation: true
allowed-tools:
  - "read"
  - "write"
  - "edit"
  - "Glob"
  - "shell(ls *)"
  - "shell(./vendor/bin/phpunit *)"
  - "shell(composer *)"
---

# Integration Fixture

Adds one `.test` fixture in the format of `.agnostic-ai/rules/compiler-fixtures.md`. Read that rule first.

## Context

Run first: `ls tests/php/Integration/Fixtures/`.

## Instructions

1. Parse the argument as `<category> <name>`. The category is an existing directory under `tests/php/Integration/Fixtures/` (`Def`, `Fn`, `Let`, `Try`, `Call`, ...); without a match, pick the one that owns the behavior from sibling fixtures, and create a new one only when none fits. `name` is the file stem: `fn-variadic`, `try-one-catch`.
2. Use the task's Phel input, or the smallest reproducer of the described behavior. Ask only when the intended behavior is unclear.
3. Write `tests/php/Integration/Fixtures/<Category>/<name>.test` with the input and an empty `--PHP--` section, then capture and check the output as the rule describes.
4. If the output is not what you intended, trace it. Keep a changed expected output only for an intentional behavior or source-location change; otherwise fix the compiler within scope or report the defect.
5. Run the gate in `.agnostic-ai/rules/build-test-and-development-commands.md`, also for a fixture-only change.

One fixture per behavior. Editing the Phel input means regenerating `--PHP--`: it embeds source locations.
