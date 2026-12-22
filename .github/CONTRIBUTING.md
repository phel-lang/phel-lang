# Contributing to Phel

- [Report a bug](https://github.com/phel-lang/phel-lang/issues/new?labels=bug&template=bug.yml)
- [Propose a feature](https://github.com/phel-lang/phel-lang/issues/new?labels=enhancement&template=feature.yml)
- [Open a pull request](https://github.com/phel-lang/phel-lang/pulls)

For bigger changes, open an issue first so we can discuss.

## Understanding the Codebase

Two-language project (compiler/runtime in PHP, standard library in Phel):

```
src/php/      → Compiler, runtime, CLI tools (PHP, Gacela modules)
src/phel/     → Core standard library (Phel source, Clojure-inspired)
tests/php/    → PHPUnit tests
tests/phel/   → Phel tests
docs/         → Guides, examples, internals
```

Compiler pipeline: Lexer → Parser → Reader → Analyzer → Emitter. Each `src/php/` module exposes a Facade as its public API.

For a deeper architecture overview, see [docs/internals/architecture.md](../docs/internals/architecture.md).

## Quick Start

Requires **PHP 8.6+** and **Composer**.

```bash
composer install
composer test   # baseline after setup
```

## Making Changes

1. Branch from `main` (prefixes: `feat/`, `fix/`, `ref/`, `docs/`)
2. Write code and tests
3. Run the [targeted test command](#which-tests-to-run) for your change
4. Run `composer fix` to auto-format
5. Open a PR following the [PR template](PULL_REQUEST_TEMPLATE.md)

## Commands

**Day-to-day:**

```bash
composer test   # Run everything; every stage runs, with a summary at the end
composer fix        # Auto-format (Rector + CS Fixer)
composer create-pr  # Open a PR
```

**Testing:**

```bash
composer test-compiler  # PHPUnit (unit + integration)
composer test-core      # Phel's own test framework
composer test-quality   # Static analysis + linting
```

**Static analysis:**

```bash
composer psalm      # Psalm
composer phpstan    # PHPStan
composer csrun      # Code style check
composer rector     # Rector check
composer check-composer  # Form of composer.json (fix it with `composer normalize`)
```

**Benchmarks:**

```bash
composer phpbench       # Run benchmarks
composer phpbench-base  # Create baseline
composer phpbench-ref   # Compare to baseline
```

**Build:**

```bash
./build/phar.sh         # Produce build/out/phel.phar
```

## Which Tests to Run

Start with tests for the changed behavior and its affected integration path. Broaden for cross-cutting changes, failures or explicit requirements. Run affected quality checks after reviewing the final diff, and reuse passing results on unchanged code.

| Scope | Command | Notes |
|------------------|---------|-------|
| PHP behavior | `./vendor/bin/phpunit --filter=ClassOrMethod` | Include affected integration tests |
| Single Phel file | `./bin/phel test tests/phel/<file>` | Target specific test |
| Compiler fixture | `./vendor/bin/phpunit --testsuite=integration --filter=fixture-stem` | Generate expected PHP from the actual output |
| Compiler test group | `composer test-compiler` | PHPUnit unit + integration |
| Standard library test group | `composer test-core` | Phel core tests |
| Quality checks | `composer test-quality` | Formatter, static analysis, config and a warning for a dead pre-commit hook; use affected checks when isolating a change |
| Full gate | `composer test` | Run when broader coverage is needed; runs every stage even after one fails |

See the [testing docs](https://phel-lang.org/documentation/testing/) for more on the Phel test framework.

## Git Hooks

Optional but recommended:

```bash
tools/git-hooks/init.sh
```

Installs a pre-commit hook that runs `composer test-commit` (quality checks, unit and core suites) when PHP or Phel files are staged. The integration suite runs in CI; run `composer test-compiler` locally when your change can affect it. Let required hooks complete and reuse a successful gate on unchanged code. Fixture-only changes still need the selected checks because `.test` files do not trigger this hook.

## Commit Messages

We use [conventional commits](https://www.conventionalcommits.org/):

```
feat: add new string utility function
fix: correct off-by-one in map iteration
ref: simplify compiler analyzer phase
docs: update quickstart guide
test: add integration tests for try/catch
chore: bump phpstan to v2
```

## Changelog

For user-facing changes (`feat:`, `fix:`), update `CHANGELOG.md` under `## Unreleased`. Sections come in this order, each once: `Highlights`, `Changed`, `Added`, `Removed`, `Performance`, `Fixed`. Write short entries that say what the user sees, merge bullets about the same change, and end with the refs: `(#1234)`. Full style: [`.agnostic-ai/rules/changelog.md`](../.agnostic-ai/rules/changelog.md).

## AI Tooling

[.agnostic-ai/](../.agnostic-ai/) is the single source for the agent config used on this repository. [agnostic-ai](https://github.com/Chemaclass/agnostic-ai) generates Claude Code (`.claude/`, `CLAUDE.md`) and Codex (`.codex/`, `.agents/`, `AGENTS.md`) from it. The instructions (`CLAUDE.md`, every `AGENTS.md`, `.claude/rules/`) are committed, so cloud agents such as Claude Code on the web and Codex Cloud read them from a fresh clone. Settings, hooks, skills and agents stay gitignored, so run `sync` after cloning and after every spec change, and commit the instruction files it changes. After a rebase, resolve a conflict in a generated file by running `sync`. `agnostic-ai.yaml` requires 0.102.0 or later, the version CI runs; `agnostic-ai upgrade` installs the latest.

Each PHP module is documented by a rule scoped to its directory, `.agnostic-ai/rules/module-<name>.md`. Sync emits it as `src/php/<Module>/AGENTS.md` for Codex and as a path-scoped rule under `.claude/rules/` for Claude Code. Edit the rule, not the output.

```bash
brew install Chemaclass/tap/agnostic-ai   # or: go install github.com/chemaclass/agnostic-ai/cmd/agnostic-ai@latest
agnostic-ai sync
```

Edit the specs under `.agnostic-ai/`, never the generated files. Add a target (Gemini, Cursor, ...) under `targets:` in `agnostic-ai.yaml`. Run `agnostic-ai validate`, `agnostic-ai lint --strict`, `agnostic-ai sync`, and `agnostic-ai sync --check` after spec changes. CI runs the same checks. When you delete, rename or rescope a spec, also delete its generated `AGENTS.md` and `.claude/rules/` copies: sync without a local ledger keeps them, and CI fails on the leftover. For scope changes, inspect a representative file with `agnostic-ai explain --file <path> --target codex` and `--target claude`; for instruction size, use `agnostic-ai explain --context --target <target>`.

## Where to Start

Issues labeled [`good first issue`](https://github.com/phel-lang/phel-lang/issues?q=is%3Aissue+is%3Aopen+label%3A%22good+first+issue%22) are scoped and newcomer-friendly. Maintainers: put `good first issue` on small issues that have a clear acceptance check.

| Interest | Start here | Tests |
|----------|-----------|-------|
| Fix/add a language feature | `src/php/Compiler/` | `composer test-compiler` |
| Improve the standard library | `src/phel/` | `composer test-core` |
| Improve tooling (REPL, formatter) | `src/php/Run/`, `src/php/Formatter/` | `composer test-compiler` |
| Improve documentation | `docs/` | none |
| Add PHP interop wrappers | `src/php/Interop/` | `composer test-compiler` |

## Troubleshooting

**`composer test` fails after fresh clone?** Check PHP 8.6+ (`php -v`) and run `composer install` again.

**Tests pass locally but CI fails?** Inspect the failing job and reproduce its affected test or group. Broaden local coverage when the failure shows the initial scope was incomplete.

**Code style errors?** Run `composer fix`.

---

[Code of Conduct](CODE_OF_CONDUCT.md) · [MIT License](https://github.com/phel-lang/phel-lang/blob/master/LICENSE) · [Discussions](https://github.com/phel-lang/phel-lang/discussions)
