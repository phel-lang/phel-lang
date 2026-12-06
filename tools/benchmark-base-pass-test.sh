#!/usr/bin/env bash

set -euo pipefail

BASE_PASS_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BASE_PASS_FIXTURE=""

function set_up() {
    BASE_PASS_FIXTURE=$(mktemp -d)
    export BASE_PASS_FIXTURE
    export RUNNER_TEMP="$BASE_PASS_FIXTURE" HEAD_SHA=head BASE_SHA=base
    mkdir -p "$BASE_PASS_FIXTURE/bin" "$BASE_PASS_FIXTURE/vendor/bin"
    echo tests/php/Benchmark/FooBench.php > "$BASE_PASS_FIXTURE/benchmark-files"
    : > "$BASE_PASS_FIXTURE/calls"
    : > "$BASE_PASS_FIXTURE/base-pass.sh"
    # The step runs on Ubuntu's bash 5; macOS ships bash 3.2 without `mapfile`.
    if ! bash -c 'type mapfile' >/dev/null 2>&1; then
        cat > "$BASE_PASS_FIXTURE/base-pass.sh" <<'SH'
mapfile() {
    local line
    eval "$2=()"
    while IFS= read -r line; do
        eval "$2+=(\"\$line\")"
    done
}
SH
    fi
    awk '
        /- name: Measure the base revision/ { step = 1; next }
        step && /run: \|/ { body = 1; next }
        body && /^      [-#]/ { exit }
        body { sub(/^          /, ""); print }
    ' "$BASE_PASS_ROOT/.github/workflows/tests.yml" >> "$BASE_PASS_FIXTURE/base-pass.sh"

    printf '#!/usr/bin/env bash\n' > "$BASE_PASS_FIXTURE/bin/git"
    cat > "$BASE_PASS_FIXTURE/vendor/bin/phpbench" <<'SH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$BASE_PASS_FIXTURE/calls"
if [[ "$1" == run ]]; then
    exit "${PHPBENCH_RUN_STATUS:-0}"
fi
SH
    chmod +x "$BASE_PASS_FIXTURE/bin/git" "$BASE_PASS_FIXTURE/vendor/bin/phpbench"
}

function tear_down() {
    if [[ -n "$BASE_PASS_FIXTURE" && "$BASE_PASS_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$BASE_PASS_FIXTURE"
    fi
}

function run_base_pass() {
    (cd "$BASE_PASS_FIXTURE" && PHPBENCH_RUN_STATUS="$1" PATH="$BASE_PASS_FIXTURE/bin:$PATH" bash -e base-pass.sh >/dev/null 2>&1)
}

function test_the_base_pass_tolerates_assertions_and_shows_errors() {
    local run
    run_base_pass 0
    run=$(head -n 1 "$BASE_PASS_FIXTURE/calls")

    assert_contains '--tag=baseline --store --tolerate-failure' "$run"
    assert_contains '--iterations=5 --warmup=2' "$run"
    assert_not_contains '--progress=none' "$run"
    assert_contains 'tests/php/Benchmark/FooBench.php' "$run"
}

function test_a_clean_base_pass_prints_its_own_report_only() {
    local status=0
    run_base_pass 0 || status=$?

    assert_equals 0 "$status"
    assert_equals 1 "$(wc -l < "$BASE_PASS_FIXTURE/calls" | tr -d ' ')"
}

function test_a_base_pass_error_fails_after_printing_the_stored_report() {
    local status=0
    run_base_pass 1 || status=$?

    assert_equals 1 "$status"
    assert_equals 'report --ref=baseline --report=aggregate' "$(tail -n 1 "$BASE_PASS_FIXTURE/calls")"
}
