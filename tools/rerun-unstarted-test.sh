#!/usr/bin/env bash

set -euo pipefail

RERUN_WORKFLOWS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/.github/workflows"
RERUN_FIXTURE=""
PASSED='{"conclusion":"success","steps":[{}]}'
SKIPPED='{"conclusion":"skipped","steps":[]}'
FAILED='{"conclusion":"failure","steps":[{}]}'
STOPPED='{"conclusion":"cancelled","steps":[{}]}'
UNSTARTED='{"conclusion":"cancelled","steps":[]}'

function set_up() {
    RERUN_FIXTURE=$(mktemp -d)
    export RERUN_FIXTURE
    mkdir "$RERUN_FIXTURE/bin"
    : > "$RERUN_FIXTURE/calls"
    sed -n '/run: |/,$p' "$RERUN_WORKFLOWS/rerun-unstarted.yml" | sed -e 1d -e 's/^          //' > "$RERUN_FIXTURE/step.sh"
    cat > "$RERUN_FIXTURE/bin/gh" <<'SH_GH'
#!/usr/bin/env bash
if [[ "$*" == *' --jq '* ]]; then
    exec jq -r "${!#}" "$RERUN_FIXTURE/jobs.json"
fi
printf '%s\n' "$*" >> "$RERUN_FIXTURE/calls"
SH_GH
    chmod +x "$RERUN_FIXTURE/bin/gh"
}

function tear_down() {
    if [[ -n "$RERUN_FIXTURE" && "$RERUN_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$RERUN_FIXTURE"
    fi
}

# Prints the calls that change something on GitHub for a run with these jobs.
function calls_for_jobs() {
    local IFS=,
    # An empty script would pass every case that expects no call.
    test -s "$RERUN_FIXTURE/step.sh" || echo 'The workflow has no step to run'
    printf '{"jobs":[%s]}' "$*" > "$RERUN_FIXTURE/jobs.json"
    PATH="$RERUN_FIXTURE/bin:$PATH" RUN=repos/o/r/actions/runs/7 bash -e "$RERUN_FIXTURE/step.sh" > /dev/null
    cat "$RERUN_FIXTURE/calls"
}

function test_a_run_with_only_unstarted_jobs_starts_them_again() {
    assert_equals 'api --method POST repos/o/r/actions/runs/7/rerun-failed-jobs' \
        "$(calls_for_jobs "$PASSED" "$SKIPPED" "$UNSTARTED" "$UNSTARTED")"
}

function test_a_run_with_a_failed_job_stays_red() {
    assert_equals '' "$(calls_for_jobs "$PASSED" "$UNSTARTED" "$FAILED")"
}

function test_a_run_with_a_job_that_was_stopped_at_its_time_limit_stays_red() {
    assert_equals '' "$(calls_for_jobs "$UNSTARTED" "$STOPPED")"
}

function test_a_run_without_a_red_job_is_left_alone() {
    assert_equals '' "$(calls_for_jobs "$PASSED" "$SKIPPED")"
}

function test_every_watched_workflow_exists() {
    local watched name
    watched=$(sed -n 's/^ *workflows: \[ \(.*\) \]$/\1/p' "$RERUN_WORKFLOWS/rerun-unstarted.yml")
    assert_not_empty "$watched"
    for name in ${watched//,/ }; do
        assert_equals 1 "$(cat "$RERUN_WORKFLOWS"/*.yml | grep -cx "name: $name")" "$name"
    done
}
