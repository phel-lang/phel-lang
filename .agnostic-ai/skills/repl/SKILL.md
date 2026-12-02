---
description: Evaluate a Phel expression with ./bin/phel eval.
argument-hint: "<phel expression>"
disable-model-invocation: true
allowed-tools:
  - "shell(./bin/phel *)"
  - "shell(echo *)"
  - "shell(printf *)"
---

# Phel REPL

Check behavior without writing a test file. Take the expression from the argument; ask for one if it is empty.

- One expression: `./bin/phel eval '<expression>'`, or `echo '<expression>' | ./bin/phel eval -`.
- Several forms that need a namespace:
  ```bash
  printf '%s\n' '(ns repl-test)' '<expression>' > "${TMPDIR:-/tmp}/phel-repl-test.phel"
  ./bin/phel run "${TMPDIR:-/tmp}/phel-repl-test.phel"
  ```

Report the result. On an error, explain what went wrong.
