---
name: module-shared-process
description: 'Load when editing src/php/Shared/Performance or Shared/Process: OPcache helpers, worker framing, git and CPU probes.'
scope: src/php/Shared/Performance
globs:
  - src/php/Shared/Process/**
---

# Shared Performance and Process

Part of the Shared module (`.agnostic-ai/rules/module-shared.md`). Pure or read-only helpers, except the two that own a directory (`OpcacheFileCachePruner`, `UserStateDirectory`); `Performance/*` is `@internal`.

## OPcache (`Performance/`)

- `OpcacheReexec::decide()` decides whether `bin/phel` should `pcntl_exec` itself with a file cache; the exec itself stays in `bin/phel`. `OpcacheReexecDecision::withUserIniFlags()` puts user flags **before** Phel's, so PHP's last-wins `-d` keeps `opcache.enable_cli` / `file_cache` / `file_cache_only` authoritative.
- `UserIniFlags::extract()` recovers the user's `-d`/`-n`/`-c` flags from `ProcessCommandLine::current()` (OS argv: PHP strips interpreter flags from `$_SERVER['argv']`); returns `[]` when the two argv views are ambiguous.
- `OpcacheWorkerFlags::forFileCache()` returns `[]` without OPcache or a cache dir: PHP aborts at startup on an empty `opcache.file_cache`. Used by the re-exec and Run's test workers.
- `OpcacheFileCache::runtimeDirectory()` separates CLI and worker caches by PHAR content hash. Source installs keep the base directory.
- `OpcacheFileCache` layout: `<file_cache>/<32-char system id><absolute source path>.bin`, so a PHAR source yields a `<id>phar:` entry.
- `OpcacheFileCachePruner::clearContents()` empties the dir without removing it (PHP aborts when `opcache.file_cache` is missing). Symlinked dirs are unlinked, never descended.

## Launching (`Performance/`)

- `ScriptPath::matches()` tells `phel <file>` from `phel <command>`: an existing file with a dot or slash, which no command name has. `ArgvInputSanitizer` (Console) and `UserStateDirectory` share it.
- `UserStateDirectory::forInvocation()` serves `phel eval`, `phel doc`, a script started by path and `cache:clear` outside a project. It names one directory per working directory in the user's cache, not one for all: the caches are keyed by namespace, and two directories can each hold a `tool.phel`. It removes those unused for 30 days (never through a link), and returns null when the cache directory belongs to another user or others can write to it.
- `bin/phel` passes that directory to `PhelProjectDirectory::keepElsewhere()`, not to `PHEL_DIR`: the variable would reach every process a script starts and move the state of the projects they work in. `Phel::bootstrap()` then turns off Gacela's file cache, which only works below the project root and saves no measurable time there. `bin/phel` asks for the same (`leaveClean()`) when a command that compiles nothing finds no `.phel/`, so `phel --version` leaves none.

## Workers (`Process/`)

- `WorkerFrame`: length-prefixed JSON (`<8 hex digits>\n<payload>`) over worker stdin/stdout, shared by `_test-worker` (Run) and `_mutate-worker` (Mutate). A parent polls with `takeFrom()`, which leaves bytes that are not a frame in the buffer for the crash report.
- `WorkerStreams::descriptors()`: what `proc_open` connects a worker with, for both pools. Pipes, but sockets on Windows, where PHP blocks for up to 32 s on reading an empty pipe, non-blocking mode or not.
- `PhelBinaryLocator::locate()`: `SCRIPT_FILENAME`, else `argv[0]`, else repo `bin/phel`, so workers run the parent's code and config. Shared because `RunFactory` and `MutateFactory` may not reach into each other.
- `CpuCountDetector`: `PHEL_TEST_WORKERS` overrides; else system probes, else 4. `detect()` caps at 8, `detectMax()` does not.
- `GitChangedFiles::changedFiles()`: uncommitted + untracked; else since the default branch's merge base; or `git diff <ref>`. Throws `GitUnavailableException` outside a repo. Backs `--changed` in `test` and `mutate`.
- `ExternalProgram` (`@internal`): `run()` starts a program from an argument list, never through a shell, with stdin and stderr on `['null']` descriptors (a `/dev/null` file breaks under `open_basedir`). Pass a directory to the program (`git -C`), not as `proc_open`'s `cwd`: a failed `chdir` in a forked child is not fatal. `find()` / `isOnPath()` scan `PATH` (plus `PATHEXT` on Windows); `resolve()` turns the program into that absolute path on Windows, which otherwise runs a same-named file from the current directory first. Use it for every git or system probe and the shell watchers: `2>/dev/null`, `cd dir &&`, `command -v` and `escapeshellarg()` break under `cmd.exe`.
