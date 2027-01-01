---
name: module-build
description: 'Load when changing the Build module: namespace extraction, dependency order, compilation, caches.'
scope: src/php/Build
---

# Build Module

Namespace extraction, dependency ordering, compilation, caching.

## Facade notes

- `unresolvedRequireError(...)`: error for a require with no source file, null when `BundledNamespaceIndex` resolves it. The emitted `ns` form (`NsEmitter`) throws it on its miss path.
- `flushCompiledCodeCache()` does nothing. It is public API, for hosts that call it.
- `refreshNamespaceScans()`: drops process-local scans and the namespace restoration memo for daemon analysis; disk caches stay.
- `clearCache()`: clears `<tempDir>` and `<cacheDir>`, empties `<phelDir>/opcache` in place.
- `enableBuildMode()` / `disableBuildMode()` / `isBuildMode()` are static and, through `Domain/Compile/BuildMode`, write `*build-mode*` straight to `Registry`, avoiding `Phel::__callStatic` on the hot `(load ...)` path.
- `enterDependencyLoad()` / `leaveDependencyLoad(bool)` / `isLoadingDependencies()` are static and flag the region where an `ns` form evaluates its required files, or `(load ...)` a file of a program (`BuildConstants::LOADING_DEPENDENCIES`). Calls compiled there see a later redefinition. This is not build mode.

## Dependencies

| Provider key | Used for |
|--------------|----------|
| `CompilerFacadeInterface::class` | Phel-to-PHP compilation |
| `CommandFacadeInterface::class` | output and source dirs, error formatting |

Non-facade edge, **Config**: `BuildConfig` and `Domain/Compile/Output/EntryPointPhpFile` read `PhelConfig` / `PhelBuildConfig`.

Non-facade edge, **Phel** (composition root): `BuildConfig` calls `Phel::getAutoDetectedConfig()`. The root reaches Build through Run, so this closes a loop of three modules.

## Namespace extraction errors

- First form not `ns`/`in-ns` and fails on an unresolved symbol: asking for that file throws `Shared\Exceptions\MissingNsFormException`; `phel run <file>` still gets the hint.
- Reading an `ns` form in a scan keeps the current namespace, and leaves the aliases of the namespace it read: a build that keeps the compiled file of a namespace compiles a changed part of it with them. Rejected namespace analysis restores the whole compiler environment, so a failed saved declaration cannot replace aliases before source analysis starts.
- An `ns` form the analyzer rejects (`(:require [x :refer :all])`) throws `CompilerException` with its snippet. `ProjectCompiler` passes `failOnInvalidNsForm: true`, so `build` fails naming the file; so does `phel test` with no paths for its test directories (`BuildFacade::getNamespaceFromDirectories`). That strict scan also fails on a file or directory it cannot read, unless `withIgnoreWhenBuilding` names it. A scan of the project root, or of a directory above it, leaves out a locked directory in silence: it can be the volume of a database. Every other scan leaves out both.
- A directory scan (`NamespaceExtractor`, `CachedNamespaceExtractor`) skips both cases and unparseable files: one stray `.cljc` must not stop `eval`, `run`, `lint` or the REPL. The scan index stamps a skipped file's mtime, so it is reread only after a change; one that cannot be read is tried on every run.

## Dependency resolution

- Canonicalise seeds, index keys and declared dependencies with `Munge::canonicalNs`, so either separator resolves (`Watch` passes the backslash form).
- Throw `ExtractorException` when a `(:require ...)` names nothing loadable: no source file, no `clojure.*` remap target (`FrameworkNamespaces::clojureTarget`; `clojure.set` is `phel.core`) in the scan, not in the registry, and no `phel.*` namespace `BundledNamespaceIndex` finds on the source and vendor dirs (a vendored scan can lack the stdlib). The message suggests the closest namespace.
- `MissingRequireReporter` rereads the requiring `ns` form and throws `CompilerException` wrapping `MissingNamespaceException` (`PHEL014`), caret on the required namespace, searched dirs as note. Without a readable requiring file (REPL, eval), throw a bare `ExtractorException`.
- A `clojure.*` seed walks its `phel.*` target. Other unresolved seeds are tolerated (the REPL checks the empty result).
- `DependenciesForNamespace`: a prompt adds the working directory as the last directory, for loose files in it. That can be a home directory, so `LooseFiles` looks for the name of the namespace (`Shared\NamespaceFileNames`), and the whole directory is read only when that fails. Before a prompt gets "not found", the scans are read anew, for a file that was just written.
- A scan leaves out a file that it cannot read. `NamedFileError` tells why, once a namespace with the name of such a file is missing (`MissingRequireReporter`). A build calls `DependenciesForNamespace::assertComplete()` for the main namespace before it writes anything, and for no other one: an optional file can require a library that is not installed.
- `SourcePrecedence` decides which files count when several have one namespace: the library, packages and what the config names, then directories that are sources only by their names (no config, `Phel::getAutoDetectedConfig()`), then loose files. A guessed file replaces another one only at the path of its namespace, `src/phel/walk.phel`; a copy in `src/other/out/` does not. Lookups try without the guessed directories first.

## Version stamping

- `EntryPointPhpFile` copies the generating PHAR beside the entry point when building from an archive. It emits `\Phel::assertBuiltWith(...)` after Composer autoloading and before bootstrap, then `\Phel::setupRuntimeArgs(...)`.
- Built files and exported wrappers carry `VersionResolver::current()` (dev commit suffix included) and refuse another runtime version. Generated calls to internals are no cross-version ABI.
- `BuildConfig::getLockedPhelVersion()` / `getLockedPhelReference()` read the Composer lock so `BuildCommand` warns on a different Phel. Dev dependencies compare by source or dist commit, not branch; an unknown reference is no mismatch.

## Portable build sources

- `ProjectCompiler` plans where the copy of each source goes (`ArtifactSourcePaths`), and `ArtifactWriter` rewrites the paths in each file it writes. Match source-path slots, not arbitrary strings. The `eval()` of a type that cannot stand inline is code, too: its paths and the columns of its source map are rewritten like the rest.
- Outside a build, `ArtifactSourcePath::resolve()` names the shipped `.phel` copy beside the compiled PHP. While compiling, a scoped map restores original paths when a warm artifact supplies `*file*`, definition metadata or magic constants; restore the previous map in `finally`.
- `SourcePathNode` keeps bare `__FILE__` / `__DIR__` out of literal folding. Compiler FILE/CACHE output carries `SourcePathMarker` comments for the artifact pass; statement evaluation still gets the original value.
- What a namespace loads is not known from a scan: `PhelSourceLoader` notes it in `Shared\NamespaceFiles` while the build runs it. `SecondaryFileHarvester` writes each file where the built namespace looks for it (`CompiledTargetPathResolver::resolveLoaded()`), by the path in the `(load ...)`, not by the name of the source. One that stopped with an error stops the build, also when the program catches it.
- Those files use `BuiltFilePreamble` and sibling `.php.map` / `.phel` files, like primaries. They come from `CompiledSecondaryStore`, where `FileEvaluator` puts each one it runs in a build, never from the cache, which can be off. `ArtifactSourceMap` rebases generated map columns after token replacements without changing source coordinates or line counts.
- Rationale: `docs/adr/0023-build-source-paths-follow-the-artifact.md`.

## Compiled-code cache

- An entry is right for the sources or not found. Nothing is invalidated: the key of a file is made of its source, level and environment (`CompiledSourceHash`), the Phel version, `CompiledCodeCache::FORMAT_VERSION` and the keys of the namespaces it requires (`LoadedSources`). Files run in dependency order, so those are known. Bump `FORMAT_VERSION` when the compiler writes other PHP for the same source. What else a compile takes in has to be in the key, too: `cacheEnvFingerprint()` for a setting, `ReaderTags` for the handlers of `#tag`s.
- A compiled file is complete by itself. Its first line holds its `CompiledEntry` as JSON: key, parts, environment, deprecation notices. No index, no graph, nothing written at the end of the process, so a signal, a second process or a cache that is put back in part does no harm. Keep the entry on one line: the source map starts on the second.
- `LoadedSources` has to follow every file that runs. `FileEvaluator` and `FileCompiler` call `start()` before the first form and `finish()` or `fail()` after the last. A new way to run a file must do so, too.
- At a prompt, `fail()` notes a namespace whose first load stopped (`NamespaceFiles::noteIncomplete()`), and `Phel::isNamespaceLoaded()` is false for it, so a `require` runs the file again. A reload that failed does not count: the version before is still there (#4313).
- A source can use a namespace that it does not require, by its full name, when it is loaded. The compiler reports what a source has used (`EmitterResult::getUsedNamespaces()`), and the entry names those with the key of each.
- The entry names the types that its own file declares, never those of a part it loads (`CachedTypes`). A type with the PHP class of another one refuses the entry, and the compile that follows reports `PHEL004` at its place.
- Parts of a namespace (`(load ...)`) are compiled as if they stood where the `load` stands. So an entry names the parts that were there before it and those it loads itself. `LoadedSources::isCurrent()` compares all that with what is loaded and what is on disk. What requires the namespace has all its parts in its key.
- A key of null means neither read nor write. It stands for code that no source compiles to: a namespace that was typed or changed at a prompt, one that came from `load-file`, one that `phel watch` has loaded in two versions (what only the first one defined is still there), one that is not loaded to its end, and all that uses one of them.
- After a file that threw, `phel test` and the REPL compile what requires it against the forms that ran. Its key names them (`fail()`), so that is not compiled again while the same version fails, and never used once it loads.
- Each optimization level has a directory: `<cacheDir>/` at 0, `<cacheDir>/O<level>/` above. What a build compiles, and the loaded files of `phel.*`, have the same below `<cacheDir>/build/`: their calls keep the function they found first. That makes some library functions twice as fast, and a program must not have it, since it would miss a redefinition. Commands of one project run at different levels (`phel watch` and `phel mutate` at 0), and with one directory each switch compiled everything again. Files stay until `phel cache:clear`, also of a source that is gone.
- Compiled code from the cache does not load what it requires. So a file has a key only when every namespace it requires is loaded; else the `ns` form of a fresh compile loads the rest or reports it. `evalFile()` registers the namespace of each file that ran: one that defines nothing would look unloaded.
- `SourceFilePath` canonicalizes parent dirs of source paths but keeps file-symlink identity (source-relative loads can differ).
- `FileEvaluator` replays the deprecation notices of an entry on every hit via `CompilerFacadeInterface::replayDeprecations()`, so `--warn-deprecations` matches warm and cold. Never key the cache on the flag. `NamespaceExtractor` reads `ns` forms inside `withoutDeprecations()` and `withoutReferChecks()`: a scan runs before dependencies load, when `phel.core` already holds `*build-mode*`.
- `put` over a file this process `require`d keeps its old header in `Shared\SourceMap\SupersededSourceMaps`, and `find` stops serving that path, so one path never runs two versions. `FileEvaluator` caches `getCodeWithSourceMap()` so cached errors map to `.phel`.

## Scan-index and namespace caches

- `PhpScanIndexCache` (`<cacheDir>/scan-index.php`, `NullScanIndexCache` when disabled) lets `CachedNamespaceExtractor` skip the directory walk across processes. Keyed by resolved dir set; served only if all hold:
  - every discovered, non-pruned directory's `mtime` matches, empty nested ones included;
  - every file's `mtime` matches;
  - every directory and file `mtime` is older than the entry's `recordedAt`;
  - `ScanIndexEntry::covers()` the requested dirs that exist now (only this catches a dir that appears after the scan).
- Directory stamps are captured before descent. The active cache subtree is excluded unless it equals or contains a source, test or vendor scan root (resolved paths).
- Both caches write through `LockedPhpCacheWriter`. Prune unreachable entries in `save()`, after the disk merge, before the write. Unreachable means the anchor path is gone, not stale. Otherwise the per-call `.phel_temp_<uniqid>` dir `Api\Infrastructure\PhelFunctionRuntimeLoader` scans piles up. Never prune at load: `isValid()` already rejects dead entries.
- Never serve racily clean entries: `filemtime` is whole-second. `NamespaceCacheEntry` and `ScanIndexEntry` take `recordedAt` before the read or walk; a file not older than it is reread. Tests expecting a warm hit must backdate files and dirs.

## OPcache file cache

- `bin/phel` re-execs with a file cache under `<phel-dir>/opcache` (PHARs use a content-specific subdirectory) (`PhelProjectDirectory::opcachePath()`; ignores configured `phel-dir` because the CLI resolves it before config loads). It prunes on start, in the re-exec'd child only: foreign system-id subtrees and orphaned `.bin` files below the system temp root. The system id is probed (`OpcacheFileCache::detectSystemId()`); userland cannot compute it.
- `CacheClearer` empties it in place via `OpcacheFileCachePruner::clearContents()`, never `deleteDirectory()`: PHP aborts at startup when `opcache.file_cache` points at a missing path.
- `opcache_invalidate()` cannot drop a deleted file's `.bin` under `opcache.file_cache_only=1` (the CLI's mode): delete the `.bin`.

## Compilation order

- `ProjectCompiler` relies on `TopologicalNamespaceSorter` order: the key of a file needs the keys of what it requires.
- Main namespace auto-detect: `core.phel` or `main.phel` in source dirs (`BuildConfig`).
- Exclude the output dir from extraction (namespace shadowing).
- Prune Phel's own `src/php` from every scan (`ExcludedScanPaths`, even `none()`): its ~1,200 PHP files slow warm runs.
- Prune `<scan root>/<vendor-dir>/` like `vendor/`: a root-layout scan would otherwise pick up `phel-lang/phel-lang`'s stdlib over the PHAR's bundled one. Vendor libraries are scanned as their own roots.

## What a build remembers

- The compile cache is the only memory of a build. `FileCompiler` keeps the code of each primary file there, in the form that goes into an artifact (its key starts with `artifact-`). So `<out>` can be deleted, put back or come from other settings. Never decide by a file time.
- `ArtifactWriter` writes every built file, and leaves one with the same content alone. It lists them in `<out>/.phel-files`. What is on the list and was not written again is removed, when it still has the stamp of a built file.
- A built file has `require_once` for those it requires. So code from the cache runs from its place in `<out>`, and `writeAndLoad()` makes PHP take a file that was just compiled for loaded. Else the next file from the cache would run it a second time, without its meta in a stripped build.

## Settings

- Optimization level (`BuildConfig::getOptimizationLevel()`): `FileCompiler` constructor default, a per-call override wins (`phel build -O`). It is in the cache key when > 0.
- `cache-env-vars` (`PhelConfig::withCacheEnvVars`): env vars joining the compiled-code cache key, because a macro reading `getenv` bakes the value into PHP. `EnvCacheFingerprint::of()` hashes sorted, deduplicated name + `md5(value)` pairs (unset is `-`). `BuildFactory::cacheEnvFingerprint()` feeds `LoadedSources`. Values are never stored.
  - Project-wide: flipping a value invalidates every entry, overwritten in place (`CachePathResolver::compiledPath()` keys on namespace + path). Alternating values want a `cache-dir` each.
  - Not covered: the precompiled-sibling fast path and `Lint`'s diagnostic cache.
- `strip-symbol-meta`: `ArtifactWriter` strips def metadata (`SymbolMetaStripper`) from what it writes. `:dynamic` and `:macro` stay, since `binding` and `eval` ask for them at run time. The cache and what runs during the build keep it, because it tells what is a macro. Stripped builds drop source maps.

## Precompiled-sibling fast path

- Before the cache, `FileEvaluator::evalFile` `require_once`s a `BuiltFilePreamble`-marked `<name>.php` next to the source. Use `require_once`, not `require`: a second load must not re-null forward-declared defs.
- Reuse it only when its version stamp matches; otherwise compile. A built file has no `declare(strict_types=1)`: cached code has none, and PHP calls would treat types in another way in a built app and in the PHAR than in `phel run`.
- The PHAR ships `phel.core`, `phel.test` and what the REPL starts with this way (`BUNDLED_STDLIB_PATHS` in `build/build-phar.php`). Bundle a namespace only with its full transitive `(:require ...)` closure: FILE-mode output `require_once`s dependency siblings, by their PHP name. A name with a hyphen is there twice, `http_client.php` for them and a stub `http-client.php` next to the source for the evaluator.
- Disabled, with the `.php` preference of `(load ...)`, under `*build-mode*`, so `phel build` recompiles and harvests the stdlib. `PhelSourceLoader::load` keeps an outer build mode across every `(load ...)`.

## `--timing` and `--report`

- `--timing` installs `PhaseTimingProfilerHook` via `Registry::setProfilerHook()` around `compileProject`, reset in `finally`. `wrapFn()` is a deliberate no-op: a build evaluates `def`, so proxies would be baked into output. Pair with `--no-cache` to compare.
- `BuildReport::fromCompiledFiles` is a pure VO; `BuildCommand` renders it.
