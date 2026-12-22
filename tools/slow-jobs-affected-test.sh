#!/usr/bin/env bash

set -euo pipefail

AFFECTED_SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/slow-jobs-affected.sh"
AFFECTED_FIXTURE=""

function set_up() {
    AFFECTED_FIXTURE=$(mktemp -d)
    git -C "$AFFECTED_FIXTURE" init --quiet
    git -C "$AFFECTED_FIXTURE" config user.name 'Slow jobs test'
    git -C "$AFFECTED_FIXTURE" config user.email 'slow-jobs@example.test'
    git -C "$AFFECTED_FIXTURE" config commit.gpgsign false
    git -C "$AFFECTED_FIXTURE" commit --quiet --allow-empty -m base
}

function tear_down() {
    if [[ -n "$AFFECTED_FIXTURE" && "$AFFECTED_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$AFFECTED_FIXTURE"
    fi
}

function commit_files() {
    local file
    for file in "$@"; do
        mkdir -p "$AFFECTED_FIXTURE/$(dirname "$file")"
        echo change >> "$AFFECTED_FIXTURE/$file"
    done
    git -C "$AFFECTED_FIXTURE" add -A
    git -C "$AFFECTED_FIXTURE" commit --quiet -m change
}

function affected() {
    (cd "$AFFECTED_FIXTURE" && bash "$AFFECTED_SCRIPT" HEAD~1 HEAD)
}

function test_unrelated_changes_are_not_affected() {
    commit_files docs/guide.md CHANGELOG.md src/php/Lang/Foo.php src/phel/core.phel tests/php/Unit/Foo.php .github/workflows/quality.yml
    assert_equals 'affected=false' "$(affected)"
}

function test_slow_job_inputs_are_affected() {
    local file
    for file in composer.json composer.lock src/php/Console/Foo.php src/php/Command/Bar/Baz.php \
        .github/workflows/tests.yml .github/actions/setup-phel/action.yml tools/slow-jobs-affected.sh tools/shard-files.sh \
        tools/junit-file-seconds.sh tools/integration-shard-seconds.tsv phpunit.xml.dist; do
        commit_files "$file"
        assert_equals 'affected=true' "$(affected)" "$file"
    done
}

function test_a_lookalike_path_is_not_affected() {
    commit_files docs/composer.json docs/phpunit.xml.dist src/php/Consoles/Foo.php src/php/Commands/Foo.php .github/workflows/tests.yml.bak
    assert_equals 'affected=false' "$(affected)"
}

function test_it_requires_two_revisions() {
    local output status=0
    output=$(bash "$AFFECTED_SCRIPT" HEAD 2>&1) || status=$?
    assert_equals 1 "$status"
    assert_contains 'Usage:' "$output"
}
