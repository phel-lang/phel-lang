---
name: module-run
description: 'Load when changing Run: runtime execution, REPL, eval, test runner, bench, coverage and most CLI commands.'
scope: src/php/Run
---

# Run Module

Runtime execution, REPL, eval, test runner, bench, coverage and most CLI commands (`Infrastructure/Command/`).

## Facade notes

- `structuredEval()` never throws; `StructuredEvaluator` builds `Shared\Eval\EvalResult` (`success`/`incomplete`/`failure`) and owns snapshot/restore. The VOs are logic-free.
- `loadPhelNamespaces(?string)` loads core plus the startup file.
- `getAllNamespaces()` goes through `ProjectNamespaceLister` and feeds `run`/`test` completion. `autoDetectEntryPoint()` prefers `main.phel`, else `core.phel`.
- `breakpoint()` blocks in a `(break)` sub-REPL.
- `selectChangedTests()` throws `GitUnavailableException` outside a repository.
- `beginPerTestCoverage()` / `perTestCoverageByLine()` / `endPerTestCoverage()` serve hosts that run `phel.test` themselves (mutation worker); one `PerTestCoverageSession` collector per process.
- `readEffectiveConfig()` returns config files plus applied env vars and flags.
- `prepareSourceAnalysis()` (`SourceAnalysisPreparer`) refreshes in-memory Build scans and forgets project compiler namespaces before daemon analysis. Persistent caches and namespaces from Phel's own `src/phel` stay loaded; vendor and project providers refresh regardless of name.

## Dependencies

| Provider key | Used for |
|--------------|----------|
| `BuildFacadeInterface::class` | namespaces, dependency resolution, file evaluation |
| `CompilerFacadeInterface::class` | compilation, evaluation, environment |
| `CommandFacadeInterface::class` | directories, error formatting, exception hints |
| `ApiFacadeInterface::class` | REPL autocompletion (closes the `Api <-> Run` cycle) |
| `FilesystemFacadeInterface::class` | `phel doctor` health check |

Run does not depend on Console (version via `Shared\VersionResolver`).

Non-facade edges:
- **Config**: `PhelConfig` / `PhelBuildConfig` read directly.
- **HttpClient**: `Infrastructure/SelfUpdate/GithubReleaseSource.php` calls `StreamTransport::send()` by class name. The module has no facade by decision (#2261), so `phpstan.neon` pins that one reference.
- **Phel**: `Infrastructure/Command/RunCommand.php` calls `Phel::setupRuntimeArgs()`, the accepted `Phel <-> Run` cycle kept one file wide. `ModuleDependencyCycleTest` fails if a second Run file imports the root; `CompositionRootBoundaryTest` fails if `RunCommand` calls more than `setupRuntimeArgs()`.

## Commands

- `SelfUpdateCommand` (`Application/SelfUpdate/`, `Domain/SelfUpdate/`, `Infrastructure/SelfUpdate/`) replaces the running `phel.phar`. PHP reads the next class of a running PHAR by path, so after the rename nothing can be autoloaded: `PharUpdater::prepare()` returns the rename as a `PharReplacement` and the last shutdown function applies it, with text formatted before. `PharUpdater::lock()` comes before the request to GitHub, since another update can finish while this one waits. Every other file is written under a `.new-` name and renamed into place, the backup included, which must still be the running version. A new major needs `--major`.
- `DoctorCommand` reads the effective config once. The installation check (`Domain/Doctor/InstallationReport`) only warns: install mode, version, project autoloader, Phel libraries in `vendor/`, a vendored Phel under a PHAR, PHP packages the PHAR bundles at another version (compared by commit reference when both sides have one, since `dev-main` names many commits). Composer mode is detected by layout (`<vendor-dir>/phel-lang/phel-lang` beside `<vendor-dir>/composer/`), so a renamed vendor dir still counts. The storage check reports `<phel-dir>/opcache` size and subtrees a retired system id made unreadable; no other command reports it.
- `ExplainCommand` renders one `Shared\Exceptions\ErrorCodeExplanation` or `LintRuleExplainerInterface::explainRule()` result, text or `--format=json`. The console injects `LintFacade::ruleExplainer()` because Lint depends on Run. `ErrorCodeCatalog` and `LintRuleCatalog` own prose and input normalisation and are also rendered in `docs/errors/`: change wording there, never here. Fix-text `docs/` paths go through `InstallDocsPath` (`vendor/phel-lang/phel-lang/docs/...` in user projects). An unknown code or `--format` exits 2.
- `AgentInstallCommand` (`Application/Agent/`, `Domain/Agent/`): `--mcp` registers `phel mcp` through `McpConfigInstaller`. `AgentPlatform::$mcp` names the file and its editor (`JsonMcpConfigEditor`, `TomlMcpConfigEditor`: pure text in, text out, no re-encoding, so user bytes survive; anything they cannot edit safely throws `UnsupportedMcpConfigException`; the command dry-runs every edit first, so a refusal exits 2 with nothing written). Every entry is `php <script> mcp` (Windows cannot start the Composer proxy directly); `McpConfigTarget::$rootVariable` (Cursor: `${workspaceFolder}`) prefixes a relative script and adds `--project-dir`; the plain entry there is kept (`McpConfigChange::PackEntry`, `McpConfigStatus::PackEntry`) only when `.agnostic-ai/applied/*.json` records its hash, and `--force` replaces it. phel.phar ships the skills and docs, so sources are read from `phar://` paths: no `realpath()` on them. An install without them still runs `--mcp`. `McpServerLauncher::CANDIDATES` must match `resources/agents/agent-pack/mcps/phel.yaml` (`AgentPackTest`). Config files are replaced atomically (`AgentFileOperations::replace()`). The `.agents/` manifest records the hash of each docs file (`files`) and skill file (`skills`) and each tool entry (`mcp`), the last two omitted when empty; `--check` and the tool part of `--uninstall` act only on recorded entries. An uninstall removes a docs file only while its hash is the recorded one and it lies in `.agents/` with every link followed; a skill file only while its hash is the recorded one, the one this Phel ships, or in `UnrecordedSkills` (0.35.0 to 1.0.0 recorded none, so that list never grows). The manifest and any link come with the repository: `.agents/` without a manifest stays, `AgentFileOperations::copy()` and `write()` replace a link at the target, and only `replace()`, for tool configs, follows one. A linked tool folder (`.claude`, `.cursor`) is followed on purpose. The docs stay while the skill file of another platform is there. An uninstall is planned before anything goes, so a dry run prints what the real one does. The docs sync skips `agent-pack/`.
- `--stack-trace`: `StackTraceOption` declares it once for `run`, `eval`, `repl`, `test`; one filter, `TextExceptionPrinter::getUserFacingTraceString()`.

## REPL and eval

- REPL snapshots and restores the env on eval failure. `ReplCommandSystemIo` needs `readline`, else `ReplCommandFallbackIo`. `ReplHistory` registers `*1`/`*2`/`*3`/`*e` in `phel.core` after boot. `ReplCommand::registerDefaultTap()` adds `phel.repl/print-tap`, skipped when a custom startup ns does not define it.
- Uncaught runtime errors: `ReplOutputTrait::writeReplError()` prints `CommandFacade::getRuntimeErrorReport()`, the same report as `phel run`, and logs the full trace. Add no other formatter. Compile-time failures keep their own shapes.
- Error hints: add to `Shared\Exceptions\Hint\` AND register in `CommandFactory::createExceptionHints()`.
- Optimization level: `RunConfig::getOptimizationLevel()` feeds `EvalExecutor` and `CompileExecutor`; `run`/`test` get it via Build's `FileEvaluator`. REPL and nREPL always compile at level 0.

## Bundled namespace loading

- `NamespaceLoader` (REPL, eval, lint, lsp, nrepl, watch) eagerly seeds only the startup ns and `phel.core`. It registers `LazyBundledNamespaceResolver` on the global env; `SymbolResolver` calls it when a qualified `phel.*` ref hits an unloaded bundle, then retries.
- After each input, `ReplCommand` and `StructuredEvaluator` (nREPL) call `Runtime/PromptNamespace::goBack()`: a prompt leaves the namespace that `load-file` moved it to, unless the input ended with its own `ns` or `in-ns` form. After an error they call `backTo()`: an input that failed leaves the prompt where it was. A program and `phel eval` never call it.
- `(load path)` compiles to `Runtime/PhelSourceLoader::load()`. `Shared\LoadedSourceLocator` alone decides which file that is, for programs, builds, built apps, lint and the editor. It starts at the directory of the file with the `ns` form, which `Shared\NamespaceFiles` knows for every namespace that has started.
- `NamespaceFileTracker` (process-wide static) dedupes evaluated files across eager and lazy loads; `NamespaceLoader::reset()` clears it.
- `FileRunner` runs the file it was given, also when another file in the source directories has its namespace.
- `FileRunner`'s `BundledNamespaceDetector` seeds only bundles referenced qualified or via Clojure-compatible requires (`clojure.test` -> `phel.test`).
- Completion uses `ApiConfig::allNamespaces()`, not what the REPL loaded, so lazy loading does not affect it.

## Bench

- `BenchCommand` mirrors `TestCommand`, then `eval()`s a generated `(phel.bench/run-benchmarks ...)` form. Measurement lives in Phel so no language boundary sits in the measured region. `ReportFile` checks destinations and byte counts for benchmarks and JUnit. An invalid `--store` path exits 2. A failed baseline write after measurement or a `--tolerance` regression exits 1. `json_encode` string options with `JSON_UNESCAPED_SLASHES`, else every `/` reaches the reader as `\/`.
- `--ab=<ref>` never evaluates Phel in the parent and refuses to run outside the repository root. `AbBenchRunner` runs side A (detached `TemporaryWorktree`, with a state directory of its own) and side B (working tree) as `phel bench --store=<tmp>` children, A then B per pair. `AbComparison`/`AbRow` (Domain, pure) decide the verdict.
- `WorktreeVendor` must not symlink `vendor/` wholesale: Composer derives the project root from the resolved `__DIR__`, so side A would run side B's code. It links each package and copies `vendor/composer/` and `vendor/autoload.php`; a different `composer.lock` gets `composer install --no-dev`. `BenchAbCommandTest` pins this.
- Children drop `PHEL_OPCACHE_REEXEC_DONE` so each side gets its own OPcache file cache.
- Cleanup: a `finally` plus `BenchCommand::handleSignal()` (pcntl only). `TemporaryWorktree::forRef()` fixes the temp path before `add()`. `ChildProcess` tracks every child for `abort()` and writes output to files, never pipes, so a chatty stderr cannot deadlock.

## Test runner

- Coverage maps PHP line coverage to `.phel` via `CommandFacade::getCompiledFileLineMap`, filtered to project source dirs, and forces serial execution.
  - `per-test` installs `PerTestCoverageCollector` as `phel.test/*event-hook*` via `PhelVar::alterRoot` after the namespaces load, so the `def` does not overwrite it.
  - pcov instruments only `pcov.directory` (default `<cwd>/src`), but compiled PHP runs from system temp, so an empty report suggests `php -d pcov.directory=/`. It is PHP_INI_SYSTEM; the process cannot widen it.
- Parallel: `ParallelTestOrchestrator` spawns a `phel _test-worker` pool, one ns per length-prefixed JSON frame; output is flushed per ns in input order. `TestTimings` starts the longest ns first from `<phel-dir>/test-timings.json`. The worker measures without loading, since the first frame of each worker also loads the library; for `--timeout` it sends one `ready` notice when that is done, and the parent starts the clock there. A ns never starts before one it requires: workers are long-lived, so a dependent that ran first leaks its state changes into the tests of the required ns. `CpuCountDetector` honours `PHEL_TEST_WORKERS` and caps at 8.
  - `--timeout=<s>`: each frame carries a progress file the worker overwrites on every `:begin-test`; the parent records a non-retryable `WorkerOutcome::TimedOut` with its own JUnit document and continues on a fresh worker.
  - `NamespaceCollector` seeds the `phel.*` modules a run reaches: required ones, any `ModuleReferences` mention in a project file, qualified calls in a library file, and the runner's own (`TEST_RUNNER_MODULES`). It must not miss one: the name does not resolve, or a cached artifact reads it as null. A project file that compiles code nobody can read beforehand (`ModuleReferences::loadsUnseenCode()`: `eval`, `compile`, `load-file`, `load-string`) or uses `phel.repl` gets all of them.
  - `NamespacesWithTests` drops what the parent has evaluated and found without a test, so a library or source namespace never costs a worker; the load order and the start order still count it. A `phel.` prefix does not say library: projects use it, too.
  - Before dispatch the parent evaluates only `SharedNamespaces` (namespaces another one requires, plus every bundled `phel.*` of the run), warming a cold cache once. Each frame carries its `LoadOrderResolver` list; the worker evaluates each file once and never walks dependencies or calls `loadPhelNamespaces()`.
  - `RetryBudget` retries on a fresh worker only for a worker fault (load error, or died without a verdict), never a `CompilerException` or failing test.
  - `--slowest`: workers return their slowest tests as data and `SlowestTests` prints one list, in the format of `print-slowest!` in `phel.test`.
  - `junit-xml`: workers return their document via a temp file; `JunitXmlReport` joins them in namespace order. Serial runs and the parallel parent use `JunitOutput` to check the destination and the byte count. A failed write exits 2.
  - A non-built-in `--reporter` runs serially, like `tap` (the parent never loads it). If still unresolved, `phel.test` throws `UnknownReporterException` and `TestCommand` exits 2.
- GitHub Actions: with `GITHUB_ACTIONS=true` and no `--reporter`, `TestCommandOptionParser::reporters()` adds the `github` reporter. Serially it writes `$GITHUB_STEP_SUMMARY`; in parallel `TestWorkerCommand` drops the variable and the orchestrator appends totals through `GithubStepSummary`, whose line must match the reporter's word for word.
- `--changed[=<ref>]`: `Shared\Process\GitChangedFiles` (shared with `phel mutate`) lists changed files. `AffectedTestNamespaces` (Domain, scan-based, no compiled cache) walks the reverse `(:require ...)` graph; `TestNamespacePruner::pruneTo()` keeps those plus their dependency closure. Zero affected: notice and exit 0, never a silent full run.
- Focus: `phel.test` narrows to `^:focus` tests; the harness returns `[successful? total focused?]`. `TestCommand` fails a focused run when `CI` is set or `--fail-on-focus` is given. In parallel, focus is per namespace.
- `--watch` (`TestWatchLoop`) polls src/test dirs every 500ms for `.phel` / `phel-config.php` changes and reruns `$runTests` as a subprocess.
