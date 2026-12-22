---
name: module-watch
description: 'Load when editing src/php/Watch: the hot-reload file watcher behind `phel watch`.'
scope: src/php/Watch
---

# Watch Module

Hot-reload file watcher: detects `.phel` changes and re-evaluates affected namespaces in dependency order.

`WatchFacade` has no interface. `watch()` options: `backend` (auto, inotify, fswatch, polling), `poll` (ms), `debounce` (ms), `publisher` (`?ReloadEventPublisherInterface`). Defaults live in `WatchConfig`. The factory's builder, orchestrator and resolver creators stay internal; tests build those collaborators directly.

## Dependencies

| Provider key | Used for |
|--------------|----------|
| `RunFacadeInterface` | `evalFile`, `structuredEval` (reload hooks) |
| `BuildFacadeInterface` | `getDependenciesForNamespace` (dependency-order reload) |
| `ApiFacadeInterface` | `indexProject`, incremental re-index for tooling |
| `CommandFacadeInterface` | source-directory defaults |

Factory getters return the Shared contract; `SatelliteFactoryFacadeInjectionTest` pins this.

`WatchCommand` also calls `\Phel::setupRuntimeArgs()` through the global `\Phel` subclass of the root, which `CompositionRootBoundaryTest` (matches `use Phel\Phel;`) does not see.

## Key Constraints

- Only `PollingWatcher` runs against a real filesystem in CI. `InotifyWatcher` / `FswatchWatcher` are runtime-probed by `FileWatcherBuilder`; `ShellWatcherIntegrationTest` drives them through fake binaries that print each tool's output format.
- `AbstractShellWatcher` buffers stdout and splits on `recordSeparator()` (newline, NUL for fswatch `-0`). A non-blocking read can stop mid-record, so never parse a raw read.
- `EventDebouncer` coalesces rapid changes so an editor double-save triggers one reload.
- `ReloadOrchestrator::handleChanges` order: resolve namespaces, reload in dependency order, run `(phel.watch/run-on-reload-hooks <ns>)` per ns, re-index, publish. Reload, hooks and re-index catch `Throwable` so one broken file never kills the loop; what fails to load or a hook call that throws goes to `publishFailure()`. Deleted files are skipped.
- A reload runs in interactive mode, or the second version of a file fails with PHEL004 at the first name it defines again. It refreshes the namespace scans first: they are kept for the whole process, and a new or renamed file is not in them.
- `NamespaceReloader` loads the changed files and what they require. A required file is loaded only when this watcher has not loaded the version on disk: loading it again would reset its state, and `phel.core` alone added 8 MB per save. A file whose dependency never loaded waits until that one loads, and one with a require that does not exist until it does, so only the error to fix is shown. Wait only for a namespace that never loaded: with an older version in memory the reload would not end. `NamespaceReloaderTest` checks random saves against a model.
- `phel watch` pins optimization level 0, as `phel mutate` does: at level 2 a caller holds the body a function had when the caller was compiled.
- `ConsoleReloadEventPublisher` is the default and prints failures; inject an nREPL-aware publisher for nREPL contexts.
- `NamespaceResolver` uses a regex on the first `ns`/`in-ns` form, not the compiler reader: it runs on every change, so speed wins over a full parse.
