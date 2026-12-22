# Add tests

`phel.test`: `deftest`, `is`, `are`, `testing`, fixtures.

## Layout

| Layout | Source | Test |
|--------|--------|------|
| flat (default) | `src/<name>.phel` | `tests/<name>_test.phel` |
| `--nested` | `src/phel/<name>.phel` | `tests/phel/<name>_test.phel` |
| `--minimal` | `<name>.phel` | `<name>_test.phel` |

Namespace: `tests.<name>-test`.

## Example

`src/math.phel`:

```phel
(ns my-app.math)

(defn ^int add [^int a ^int b] (+ a b))

(defn divide [^"int|float" a ^"int|float" b]
  (when (zero? b)
    (throw (new InvalidArgumentException "division by zero")))
  (/ a b))
```

`tests/math_test.phel`:

```phel
(ns tests.math-test
  (:require phel.test :refer [deftest is are testing])
  (:require my-app.math :refer [add divide]))

(deftest test-add
  (is (= 4 (add 2 2))))

(deftest test-add-table
  (are [x y sum] (= sum (add x y))
    0 0 0
    1 2 3))

(deftest test-divide-rejects-zero
  (is (thrown-with-msg? InvalidArgumentException "division by zero"
        (divide 1 0))))
```

## Run

```bash
./vendor/bin/phel test                       # all
./vendor/bin/phel test tests/math_test.phel  # one file
./vendor/bin/phel test --filter=test-add     # by name substring
./vendor/bin/phel test --testdox
./vendor/bin/phel test --fail-fast
./vendor/bin/phel test --reporter=github            # GitHub Actions annotations (auto-added on a runner: GITHUB_ACTIONS=true)
./vendor/bin/phel test --changed                        # only the tests affected by uncommitted changes (--changed=main: since main)
./vendor/bin/phel test --coverage                       # .phel line coverage (pcov or XDEBUG_MODE=coverage)
./vendor/bin/phel test --coverage=per-test --coverage-output=var/coverage/per-test.json  # which tests cover which lines
./vendor/bin/phel mutate [src/app/calc.phel] [--min-msi=80]   # mutation testing: lists the mutants the suite misses
XDEBUG_MODE=coverage ./vendor/bin/phel mutate --parallel=auto --changed   # coverage-guided, one worker per CPU, only changed files
```

## Assertion forms (inside `is`)

| Form | Asserts |
|------|---------|
| `(= expected actual)` | equality; reports both sides |
| `(pred x)` | unary predicate |
| `expr` | truthy fallback |
| `(not form)` | negation |
| `(thrown? Class body)` | body throws `Class` |
| `(thrown-with-msg? Class "msg" body)` | message match |
| `(output? "text" body)` | stdout match |

## Skip and focus

```phel
(deftest ^{:skip "needs the redis service"} talks-to-redis ...)   ; listed and counted as skipped, never run
(deftest ^:skip flaky ...)                                         ; bare flag, reason :metadata
(deftest needs-network
  (when-not (online?) (skip! "no network"))                        ; skips at run time, keeps earlier assertions
  (is ...))
(deftest ^:focus only-this ...)   ; the run narrows to focused tests and says "Focused run: N test(s), M ignored"
```

`skip!` goes in the test body, not inside `is`. A `^:focus` left in fails the run when `CI` is set or with `--fail-on-focus`; remove it before pushing.

## Fixtures

```phel
(use-fixtures :once  (fn [t] (open-db)  (t) (close-db)))
(use-fixtures :each  (fn [t] (clear-tables) (t)))
```

Compose outer-to-inner. Keyed by `*ns*`.

## Mocking

```phel
(:require phel.mock :refer [with-mocks mock mock-fn mock-returning mock-throwing spy
                            called? called-with? called-once? never-called?
                            call-count calls reset-mock!])

(deftest hits-endpoint
  (with-mocks [http-get (mock {:id 1})]
    (fetch-user 123)
    (is (called-with? http-get "/users/123"))
    (is (called-once? http-get))))
```

Helpers: `mock` (fixed return), `mock-fn` (custom behavior), `mock-returning` (sequence), `mock-throwing` (error), `spy` (wrap real fn).

Full: <https://phel-lang.org/documentation/testing/>.

## Extend `is`

`phel.test/assert-expr` is an open multimethod. Register a `defmethod` to teach `is` a new form. See <https://phel-lang.org/documentation/language/macros/>.

## Gotchas

- File `_test.phel`, namespace `-test`.
- `:refer [deftest is]` required.
- `(thrown? body)` catches any `Throwable`; specify class to target.
- In a REPL, `(repl/reload!)` loads changed files and `(repl/run-tests 'my-app.core-test)` runs them.
- Typed fn under test: literal arg mismatch is now a compile error in the test file too. Cast or use a non-literal binding to test runtime paths.

## See also

- `tasks/typed-defn.md` — typed fns under test
- <https://phel-lang.org/documentation/testing/>
- `vendor/phel-lang/phel-lang/src/phel/test.phel`
