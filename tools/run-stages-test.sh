#!/usr/bin/env bash

# Bashunit tests for tools/run-stages.php: the gate runs every stage, also
# after one fails, and ends with a summary and a non-zero exit code.
# Run with: tools/bashunit tools/run-stages-test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

TEMP_ROOT=""
TEMP_DIR=""
ORIGINAL_PATH=""

function set_up() {
    TEMP_ROOT="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
    TEMP_DIR="$(mktemp -d "$TEMP_ROOT/run-stages-test.XXXXXX")"
    ORIGINAL_PATH="$PATH"

    # composer stub: records each stage and fails the ones named in FAIL_STAGES
    # ("name=code" pairs separated by spaces).
    mkdir -p "$TEMP_DIR/bin"
    cat > "$TEMP_DIR/bin/composer" <<STUB
#!/usr/bin/env bash
stage="\$2"
echo "\$*" >> "$TEMP_DIR/calls.log"
echo "\${COMPOSER_PROCESS_TIMEOUT-unset}" >> "$TEMP_DIR/timeout.log"
echo "output of \$stage"
for pair in \${FAIL_STAGES:-}; do
  if [ "\${pair%%=*}" = "\$stage" ]; then
    exit "\${pair##*=}"
  fi
done
STUB
    chmod +x "$TEMP_DIR/bin/composer"
    PATH="$TEMP_DIR/bin:$PATH"
    unset COMPOSER_BINARY
    : > "$TEMP_DIR/calls.log"
}

function tear_down() {
    PATH="$ORIGINAL_PATH"
    unset FAIL_STAGES
    if [[ -n "$TEMP_DIR" && "$TEMP_DIR" == "$TEMP_ROOT/run-stages-test."* ]]; then
        rm -rf "$TEMP_DIR"
    fi
}

function _run() {
    php "$SCRIPT_DIR/run-stages.php" "$@" 2>&1
}

function test_every_stage_runs_in_order_and_passes() {
    local output status=0

    output="$(_run one two three)" || status=$?

    assert_equals "0" "$status"
    assert_equals "run-script one
run-script two
run-script three" "$(cat "$TEMP_DIR/calls.log")"
    assert_contains "output of two" "$output"
    assert_contains "passed  one" "$output"
    assert_contains "passed  three" "$output"
    assert_not_contains "FAILED" "$output"
}

function test_a_failing_stage_does_not_stop_the_later_ones() {
    export FAIL_STAGES="two=2"
    local output status=0

    output="$(_run one two three)" || status=$?

    assert_equals "1" "$status"
    assert_equals "3" "$(wc -l < "$TEMP_DIR/calls.log" | tr -d ' ')"
    assert_contains "passed  one" "$output"
    assert_contains "FAILED  two (exit 2)" "$output"
    assert_contains "passed  three" "$output"
}

function test_every_failure_is_listed() {
    export FAIL_STAGES="one=1 three=255"
    local output status=0

    output="$(_run one two three)" || status=$?

    assert_equals "1" "$status"
    assert_contains "FAILED  one (exit 1)" "$output"
    assert_contains "passed  two" "$output"
    assert_contains "FAILED  three (exit 255)" "$output"
}

function test_the_summary_comes_after_the_last_stage_output() {
    export FAIL_STAGES="one=1"
    local output

    output="$(_run one two)" || true

    assert_contains "FAILED  one (exit 1)" "$(printf '%s\n' "$output" | sed -n '/output of two/,$p')"
}

function test_no_stage_is_a_usage_error() {
    local output status=0

    output="$(_run)" || status=$?

    assert_equals "2" "$status"
    assert_contains "Usage:" "$output"
    assert_equals "" "$(cat "$TEMP_DIR/calls.log")"
}

function test_stages_run_without_the_composer_process_timeout() {
    unset COMPOSER_PROCESS_TIMEOUT

    _run one >/dev/null

    assert_equals "0" "$(cat "$TEMP_DIR/timeout.log")"
}

function test_a_timeout_set_by_the_caller_is_kept() {
    local output

    output="$(COMPOSER_PROCESS_TIMEOUT=900 php "$SCRIPT_DIR/run-stages.php" one 2>&1)"

    assert_equals "900" "$(cat "$TEMP_DIR/timeout.log")"
}

function test_options_are_forwarded_to_every_stage() {
    local output status=0

    output="$(_run one two --filter="it's; here" -v)" || status=$?

    assert_equals "0" "$status"
    assert_equals "run-script one -- --filter=it's; here -v
run-script two -- --filter=it's; here -v" "$(cat "$TEMP_DIR/calls.log")"
    assert_not_contains "--filter" "$(printf '%s\n' "$output" | sed -n '/^Stages:/,$p')"
}

function test_only_options_is_a_usage_error() {
    local status=0

    _run --filter=X >/dev/null || status=$?

    assert_equals "2" "$status"
    assert_equals "" "$(cat "$TEMP_DIR/calls.log")"
}

function test_a_stage_named_twice_is_reported_twice() {
    local output

    output="$(_run one one)"

    assert_equals "2" "$(printf '%s\n' "$output" | grep -c '^  passed  one$')"
}

function test_the_composer_that_started_the_gate_runs_the_stages() {
    local dir="$TEMP_DIR/it's here" output status=0
    mkdir -p "$dir"
    cat > "$dir/composer.phar" <<STUB
<?php
file_put_contents('$TEMP_DIR/binary.log', implode(' ', array_slice(\$argv, 1)) . "\n", FILE_APPEND);
exit(\$argv[2] === 'two' ? 3 : 0);
STUB

    output="$(COMPOSER_BINARY="$dir/composer.phar" php "$SCRIPT_DIR/run-stages.php" one two 2>&1)" || status=$?

    assert_equals "1" "$status"
    assert_equals "run-script one
run-script two" "$(cat "$TEMP_DIR/binary.log")"
    assert_contains "FAILED  two (exit 3)" "$output"
    assert_equals "" "$(cat "$TEMP_DIR/calls.log")"
}
