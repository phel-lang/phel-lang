#!/usr/bin/env bash

# Warns when the pre-commit hook is missing or is a symlink whose target is
# gone. Git skips a hook it cannot run without a word, so `composer
# test-commit` would silently stop running on commits. Never fails: hooks are
# opt-in, and a hook from another tool is that tool's business. Silent in CI.

if [ -n "${CI:-}" ]; then
  exit 0
fi

hooks="$(git rev-parse --git-common-dir 2>/dev/null)/hooks" || exit 0
configured="$(git config --get core.hooksPath || true)"
if [ -n "$configured" ]; then
  hooks="$configured"
fi
target="$hooks/pre-commit"

if [ -L "$target" ] && [ ! -e "$target" ]; then
  echo "Warning: the pre-commit hook points at $(readlink "$target"), which does not exist, so git skips it. Run tools/git-hooks/init.sh to reinstall it." >&2
elif [ ! -e "$target" ]; then
  echo "Note: the pre-commit hook is not installed, so commits skip composer test-commit. Run tools/git-hooks/init.sh to install it." >&2
fi

exit 0
