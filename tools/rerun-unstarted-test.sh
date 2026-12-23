#!/usr/bin/env bash

set -euo pipefail

RERUN_WORKFLOWS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/.github/workflows"
RERUN_FIXTURE=""
RERUN_CALL='api --method POST repos/o/r/actions/runs/7/rerun-failed-jobs'
PASSED='{"name":"a","conclusion":"success","steps":[{}]}'
SKIPPED='{"name":"b","conclusion":"skipped","steps":[]}'
FAILED='{"name":"c","conclusion":"failure","steps":[{}]}'
STOPPED='{"name":"d","conclusion":"cancelled","steps":[{}]}'
UNSTARTED='{"name":"e","conclusion":"cancelled","steps":[]}'
BENCH_TESTS='{"name":"Bench tests","conclusion":"failure","steps":[{}]}'

function set_up() {
    RERUN_FIXTURE=$(mktemp -d)
    export RERUN_FIXTURE
    mkdir "$RERUN_FIXTURE/bin"
    : > "$RERUN_FIXTURE/calls"
    echo '{"run_attempt":1}' > "$RERUN_FIXTURE/run.json"
    echo '[{"head":{"sha":"newest"}},{"head":{"sha":"other"}}]' > "$RERUN_FIXTURE/pulls.json"
    sed -n '/run: |/,$p' "$RERUN_WORKFLOWS/rerun-unstarted.yml" | sed -e 1d -e 's/^          //' > "$RERUN_FIXTURE/step.sh"
    cat > "$RERUN_FIXTURE/bin/gh" <<'SH_GH'
#!/usr/bin/env bash
case "$*" in
    *'/actions/runs/7/jobs?'*' --jq '*) exec jq -r "${!#}" "$RERUN_FIXTURE/jobs.json" ;;
    *'/pulls?state=open'*' --jq '*) exec jq -r "${!#}" "$RERUN_FIXTURE/pulls.json" ;;
    *'/actions/runs/7 --jq '*) exec jq -r "${!#}" "$RERUN_FIXTURE/run.json" ;;
esac
printf '%s\n' "$*" >> "$RERUN_FIXTURE/calls"
SH_GH
    chmod +x "$RERUN_FIXTURE/bin/gh"
}

function tear_down() {
    if [[ -n "$RERUN_FIXTURE" && "$RERUN_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$RERUN_FIXTURE"
    fi
}

# Prints the calls that change something on GitHub for the run of an event and
# a commit with these jobs.
function calls_for() {
    local event=$1 sha=$2 IFS=,
    shift 2
    # An empty script would pass every case that expects no call.
    test -s "$RERUN_FIXTURE/step.sh" || echo 'The workflow has no step to run'
    printf '{"jobs":[%s]}' "$*" > "$RERUN_FIXTURE/jobs.json"
    PATH="$RERUN_FIXTURE/bin:$PATH" REPO=repos/o/r RUN=repos/o/r/actions/runs/7 ATTEMPT=1 EVENT="$event" SHA="$sha" \
        bash -e "$RERUN_FIXTURE/step.sh" > /dev/null
    cat "$RERUN_FIXTURE/calls"
}

function test_a_run_with_only_unstarted_jobs_starts_them_again() {
    assert_equals "$RERUN_CALL" "$(calls_for push old "$PASSED" "$SKIPPED" "$UNSTARTED" "$UNSTARTED")"
}

function test_a_run_with_a_failed_job_stays_red() {
    assert_equals '' "$(calls_for push old "$PASSED" "$UNSTARTED" "$FAILED")"
}

function test_a_run_with_a_job_that_was_stopped_at_its_time_limit_stays_red() {
    assert_equals '' "$(calls_for push old "$UNSTARTED" "$STOPPED")"
}

function test_a_run_without_a_red_job_is_left_alone() {
    assert_equals '' "$(calls_for push old "$PASSED" "$SKIPPED")"
}

function test_the_job_that_sums_up_the_benchmarks_does_not_count_as_failed() {
    assert_equals "$RERUN_CALL" "$(calls_for push old "$UNSTARTED" "$BENCH_TESTS")"
}

function test_a_failed_benchmark_stays_red() {
    assert_equals '' "$(calls_for push old "$FAILED" "$BENCH_TESTS")"
}

function test_the_newest_commit_of_an_open_pull_request_starts_again() {
    assert_equals "$RERUN_CALL" "$(calls_for pull_request newest "$UNSTARTED")"
}

function test_an_older_commit_of_a_pull_request_is_left_alone() {
    assert_equals '' "$(calls_for pull_request old "$UNSTARTED")"
}

function test_a_run_that_somebody_started_again_by_hand_is_left_alone() {
    echo '{"run_attempt":2}' > "$RERUN_FIXTURE/run.json"
    assert_equals '' "$(calls_for push old "$UNSTARTED")"
}

function test_every_watched_workflow_exists() {
    local watched name
    watched=$(sed -n 's/^ *workflows: \[ \(.*\) \]$/\1/p' "$RERUN_WORKFLOWS/rerun-unstarted.yml")
    assert_not_empty "$watched"
    for name in ${watched//,/ }; do
        assert_equals 1 "$(cat "$RERUN_WORKFLOWS"/*.yml | grep -cx "name: $name")" "$name"
    done
}

function test_the_job_that_sums_up_the_benchmarks_exists() {
    assert_equals 1 "$(grep -cx '    name: Bench tests' "$RERUN_WORKFLOWS/tests.yml")"
}
