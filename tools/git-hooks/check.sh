#!/usr/bin/env bash

# Warns when the pre-commit hook is missing or is a symlink whose target is
# gone. Git skips a hook it cannot run without a word, so `composer
# test-commit` would silently stop running on commits. Never fails: hooks are
# opt-in, and a hook from another tool is that tool's business. Silent in CI.

if [ -n "${CI:-}" ]; then
  exit 0
fi

# The folder git itself reads hooks from: core.hooksPath, `~` and worktrees
# included.
hooks="$(git rev-parse --git-path hooks 2>/dev/null)" || exit 0
target="$hooks/pre-commit"

# init.sh installs only into this repository's own hooks folder, so with a
# core.hooksPath elsewhere it is not the fix.
own="$(cd "$(git rev-parse --git-common-dir)" 2>/dev/null && pwd -P)/hooks"
if [ "$(cd "$hooks" 2>/dev/null && pwd -P)" = "$own" ]; then
  fix="Run tools/git-hooks/init.sh to install it."
else
  fix="core.hooksPath points at $hooks: call tools/git-hooks/pre-commit.sh from a pre-commit hook there."
fi

if [ -L "$target" ] && [ ! -e "$target" ]; then
  echo "Warning: the pre-commit hook points at $(readlink "$target"), which does not exist, so git skips it. $fix" >&2
elif [ ! -e "$target" ]; then
  echo "Note: the pre-commit hook is not installed, so commits skip composer test-commit. $fix" >&2
fi

exit 0
