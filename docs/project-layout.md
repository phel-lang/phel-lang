# Project Layout

Phel writes per-project runtime state under a single `.phel/` directory at the
project root. The first command that has something to keep creates it, and Git
ignores it via a self-seeded `.phel/.gitignore` (`*`).

| Path                            | Owner            | Purpose                              |
| ------------------------------- | ---------------- | ------------------------------------ |
| `.phel/cache/`                  | Build / compiler | Namespace + compiled-code cache; `O1/` and `O2/` in it hold the code compiled at that [optimization level](cli-reference.md#optimization-level), `build/` that of `phel build` and of the library's own files |
| `.phel/opcache/`                | `bin/phel`       | OPcache file cache; `phel cache:clear` empties it |
| `.phel/lint-cache/index.json`   | Lint             | Per-file diagnostic cache            |
| `.phel/last-failed.txt`         | Test runner      | Backing file for `phel test --last-failed` |
| `.phel/test-timings.json`       | Test runner      | Seconds each test namespace took; `phel test --parallel` starts the longest first |
| `.phel/repl-history`            | REPL             | Readline history |
| `.phel/error.log`               | Runtime          | Error log, plain text; rotates at 1 MiB into `.phel/error.log.1` |
| `out/`                          | Build            | Compiled PHP entry points (build artifacts; lifecycle differs) |

- `out/`: gitignore in source repos; commit only when shipping the compiled PHP. `out/.phel-files` lists what a build wrote, and the next one removes what is no longer part of the program.

## Overrides

- **`$config->withPhelDir('/var/cache/phel')`** in `phel-config.php`: relocates the whole `.phel/` (cache, REPL history, last-failed, error log) out of the project root. Useful for WordPress plugins, shared hosting, or any web-accessible layout.
- **`PHEL_DIR` env var**: same effect at runtime; wins over `withPhelDir()`.
- **`PhelConfig::withCacheDir($path)`**: narrower override for just the build cache.
- **`PHEL_CACHE_DIR` env var**: final cache override; wins over `PHEL_DIR` and `withCacheDir()`. Useful for CI / Nix builds.

For the full list of `phel-config.php` options, caching flags, and precedence, see [Configuration](https://phel-lang.org/documentation/configuration/).

## Outside a project

`phel eval`, `phel doc` and a script started by its path (`phel ./tool.phel`)
work in any directory, and create no `.phel/` in one that is no project: neither
it nor a parent has a `phel-config.php` or a `vendor/autoload.php`, and it has no
`.phel/` yet. Their state goes to the user's cache directory instead:

- `$XDG_CACHE_HOME/phel` when that variable is set,
- else `~/.cache/phel`, `~/Library/Caches/phel` on macOS or `%LOCALAPPDATA%\phel`
  on Windows.

Each working directory has a directory of its own there. `phel cache:clear`
clears the one of the directory it runs in, and Phel removes those nobody used
for 30 days. When the cache directory belongs to another user, is open to others
or cannot be written, the state stays in `.phel/`. `PHEL_DIR` wins here too.

A file can require others in the working directory. Phel looks for `a.b` in
`a/b.phel` and `a/b.cljc`, and reads the whole directory only when neither has
that namespace.

Without a `phel-config.php`, `src/` and `tests/` count as source directories. A
file in them replaces a namespace of the library only at its path, such as
`src/phel/walk.phel` for `phel.walk`, so the build of another project further
down is left alone.

## Read-only filesystems

Directory creation is best-effort. On a read-only filesystem (Lambda, Docker
`:ro` mounts, sandbox runners), Phel skips `.phel/` creation silently and runs
without cache, last-failed tracking, or REPL history persistence. Set
`PHEL_CACHE_DIR=/some/writable/path` (e.g. `/tmp/phel-cache`) to relocate the
build cache when you still want caching.
