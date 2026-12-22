# Testing Performance &amp; DX

How the suites are wired, where wall-clock goes, and the fast paths for local
work. Numbers are from a 14-core dev machine (September 2026), indicative rather
than a benchmark. Re-measure before acting on them.

## The three suites

| Suite | Command | Count | Wall-clock | Parallel |
|-------|---------|-------|-----------|----------|
| PHPUnit `unit` | `composer test-unit` | 5220 tests | ~18 s | no |
| PHPUnit `integration` | `composer test-integration` | 1547 tests | ~115-130 s | yes (paratest) |
| Phel core | `composer test-core` | 21806 tests | ~11 s cold, ~3 s warm (December 2026) | yes (`--parallel=auto`) |

The full gate is `composer test` → `test-all`: `test-quality` (cs-fixer, psalm,
phpstan, rector), `test-compiler` (unit + integration), `test-core`. It reuses the
psalm/phpstan result caches; `composer test-all:fresh` clears them first.

The gate, `test-commit`, `test-compiler` and `test-quality` go through
`tools/run-stages.php`: every stage runs even after an earlier one fails, and a
closing `Stages:` summary names each as passed or failed. The exit code is 1
when any stage failed; the summary shows the code each stage returned.

`test-core` wall-clock swings with the compiled-PHP cache: a cold first run after
a checkout pays the full compile. That compile is most of the cost, and workers
split it: cold, serial takes ~46 s and `--parallel=auto` ~11 s. So `test-core`
runs in workers. The async concurrency tests check the order in which tasks
start and end, not the wall clock, so they run in the same pass.
`composer test-core:serial` keeps the one-process path.

Tests tagged `^:slow` build collections of hundreds of thousands of elements to
guard release and stack-depth limits. They run in the normal suites, but under
coverage they cost minutes, so the Phel mutation job passes
`phel mutate --exclude=slow`. The 14 tagged tests took 247 s of a 540 s xdebug
baseline in Docker (December 2026, #4113). Tag a new test only when it is that
heavy under coverage, since the mutation job then never runs it against a mutant.

The job collects coverage with pcov. On PHP 8.6 the only Xdebug is the 3.6
preview, and its per-test coverage made the baseline about 3x slower than pcov
with the same test-to-line map (#4113).

## Where the time goes

- **`unit` is already fast** (~1 ms/test). Leave it alone.
- **`integration` is the bottleneck.** Its slow tests run `bin/phel` as a
  subprocess against a fixture project in a fresh temp dir, and each subprocess
  would otherwise cold-compile the bundled stdlib into that project's empty
  cache. Parallel integration tests inherit one build cache per worker, including
  in-process commands and isolated PHPUnit children. Each fixture project's own
  namespaces still compile cold because its path is fresh. Tests that inspect
  their configured cache or run `cache:clear` use `IsolatedBuildCacheTrait` to
  keep their cache separate. Worker cleanup runs after deferred cache saves,
  so a child cannot leave an index whose compiled files were already deleted.
  Gacela configuration stays private to each process, and its merged files are
  cleared before each test so temporary and source directories cannot leak.
  `composer test-integration:serial` keeps the single-process path for debugging.
- **Paratest schedules whole classes.** The slowest class sets the floor.
  On an 8-core Apple M3 loaded by other jobs (December 2026, two paratest
  JUnit runs in #4099), the two slowest were `ApiDaemonCommandTest` (110 s)
  and `McpCommandTest` (84 s). They are now split into
  `ApiDaemonProjectNamespaceParityTest`, `ApiDaemonPhelNamespaceParityTest`
  and `McpProtocolTest`, `McpDeadlinesAndSignalsTest`, `McpProjectToolsTest`,
  none above 53 s even at a higher load. The floor is now `BuildCommandTest`
  (85 s and 207 s in the two runs). `BenchAbCommandTest` took 19 s to 22 s.
  `--functional` (per-method)
  and fewer processes were both measured slower (208 s and 187 s before the
  cache change), because the cost is CPU-bound compiling, not scheduling.
- **The longest namespace sets the floor of `test-core`.** Workers start the
  longest one first, by the times of the last run in `.phel/test-timings.json`.
  `lazy-seq-large-nested` took 8.4 s, so 14 workers were as slow as 4; its two
  cases have a namespace each now, 2.5 s and 2.2 s (#4225). The next candidates:
  `./bin/phel test --parallel=8 --slowest=10`.

  | Workers | Cold | Warm | CPU, warm |
  |---|---|---|---|
  | 1 | 46 s (104 s) | 11.5 s (12.7 s) | 10 s |
  | 4 | 13.5 s (14.7 s) | 3.5 s (4.5 s) | 12 s |
  | 8 | 11.3 s (11.1 s) | 2.9 s (4.7 s) | 14 s |
  | 14 | 10.7 s (11.6 s) | 3.4 s (5.2 s) | 20 s |

  December 2026, 14 cores with other work running. Two rounds that alternate
  with v1.0.0 (in brackets), one for a single process. 14 workers gain nothing
  over 8, so `--parallel=auto` stops at 8. Cold, one process loads the library
  before any test runs, which takes about 4 s.
- **Cold time follows what stays in memory.** PHP's cycle collector walks
  everything alive each time it runs. The compiler used to keep the syntax tree
  of every function, and the collector took 54 s of a 97 s run in one process
  (#4236). `gc_status()` at the end of a process gives its share.
- **`test-core --parallel` reuses per-worker state.** Workers are long-lived and
  used to re-evaluate their whole dependency closure (mostly the shared `phel.*`
  stdlib) on every namespace frame, so `--parallel=2` was *slower* than serial and
  4-vs-8 workers plateaued. Each dependency is now evaluated once per worker.
  Warm: serial ~5.9 s, `--parallel=auto` ~4.4 s before → ~3.9 s after. Modest on
  this small core suite (~20 ms real work per frame) but grows with the number of
  namespaces, since the removed re-eval is fixed-cost per frame.

## Fast local workflows

```bash
composer test-unit                      # ~4 s, pure PHP logic
composer test-integration               # compiler fixtures only
composer test-core                      # core lib across workers
composer test-core:serial               # one process, for debugging

./bin/phel test --filter=<regex>        # one test by name
./bin/phel test --ns="phel.http.*"      # one namespace glob
./bin/phel test --last-failed           # re-run only last run's failures
./bin/phel test --watch                 # re-run on .phel change
./bin/phel test --slowest=10            # surface the slow tests
```

`phel test` also supports `--include`/`--exclude` tags, `--repeat`,
`--seed`/`--random-order`, multiple reporters and `--coverage`. See
`phel test --help`.

## Parallel isolation (adopted, #2630)

`composer test-integration` runs `brianium/paratest` with the `WrapperRunner`
(`-p auto`): ~37 s vs ~91 s serial on 10 cores, scaling with them.

The win was gated on cross-worker isolation, since paratest workers are separate
processes sharing a filesystem. Three couplings had to go:

- **Per-worker temp.** `tests/bootstrap.php` points each worker at its own
  `sys_get_temp_dir()` keyed by `TEST_TOKEN`, so every derived path (compiled-code
  cache, Gacela merged-config cache, parallel-runner opcache dir), in-process and
  in spawned `bin/phel` subprocesses, is worker-private. It reads
  `getenv('TMPDIR')` rather than `sys_get_temp_dir()`, which PHP caches on first
  call.
- **Build tests off the repo tree.** The `Build/Command` tests compiled into fixed
  in-repo `out*/` dirs and mutated in-repo fixtures. `NamespaceLoader` scans
  `getcwd()`, so a sibling worker mid-build surfaced this test's
  `out/phel/core.phel` as a duplicate of the real core and loaded the wrong file.
  `BuildCommandWorkspace` now gives each test an isolated project root under the
  worker-private temp.
- **`phel doc` temp file.** `PhelFunctionRuntimeLoader` wrote its generated
  `doc.phel` to a fixed path inside the package; concurrent `phel doc` runs
  clobbered it. It now uses a unique per-call temp dir, which also unblocks
  read-only installs.

## Worker opcache (adopted, #2628)

With per-frame re-eval removed, the next parallel ceiling was CLI opcache being
off, so each worker re-parsed every compiled `.php` it requires. Workers are now
spawned with a shared on-disk file cache
(`-d opcache.enable_cli=1 -d opcache.file_cache=<temp-dir>/opcache-workers`), so
worker N reuses what worker 1 compiled. `RunFactory` enables it only when the Zend
OPcache extension is loaded and pre-creates the dir, which PHP requires to exist
at startup. The serial path stays opcache-off by design.
