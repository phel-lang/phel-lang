#!/usr/bin/env bash

# Prints `affected=true` when the diff between two revisions touches an input of
# the slow compatibility jobs (the symfony/console range), `affected=false`
# otherwise. Those jobs run on every push to main and nightly, so a change that
# skips them on its pull request is still covered.

set -euo pipefail

if [[ $# -ne 2 ]]; then
    echo 'Usage: slow-jobs-affected.sh <base-sha> <head-sha>' >&2
    exit 1
fi

slow_job_inputs='^(composer\.(json|lock)$|src/php/(Console|Command)/|\.github/workflows/tests\.yml$|\.github/actions/setup-phel/|tools/slow-jobs-affected\.sh$|tools/shard-files\.sh$|tools/junit-file-seconds\.sh$|tools/integration-shard-seconds\.tsv$|phpunit\.xml\.dist$)'

changed=$(git diff --name-only "$1...$2")

if grep -Eq "$slow_job_inputs" <<< "$changed"; then
    echo 'affected=true'
else
    echo 'affected=false'
fi
