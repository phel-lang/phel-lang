#!/usr/bin/env bash

set -euo pipefail

COMPARE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPARE_FIXTURE=""

function set_up() {
    COMPARE_FIXTURE=$(mktemp -d)
    export COMPARE_FIXTURE
    export RUNNER_TEMP="$COMPARE_FIXTURE" HEAD_SHA=head BASE_SHA=base
    mkdir -p "$COMPARE_FIXTURE/bin" "$COMPARE_FIXTURE/vendor/bin"
    echo tests/php/Benchmark/FooBench.php > "$COMPARE_FIXTURE/benchmark-files"
    : > "$COMPARE_FIXTURE/calls"
    : > "$COMPARE_FIXTURE/compare.sh"
    # The step runs on Ubuntu's bash 5; macOS ships bash 3.2 without `mapfile`.
    if ! bash -c 'type mapfile' >/dev/null 2>&1; then
        cat > "$COMPARE_FIXTURE/compare.sh" <<'SH_MAPFILE'
mapfile() {
    local line
    eval "$2=()"
    while IFS= read -r line; do
        eval "$2+=(\"\$line\")"
    done
}
SH_MAPFILE
    fi
    awk '
        /- name: Compare the pull request/ { step = 1; next }
        step && /run: \|/ { body = 1; next }
        body && /^( {6}[-#]| {2}[^ ])/ { exit }
        body { sub(/^          /, ""); print }
    ' "$COMPARE_ROOT/.github/workflows/tests.yml" >> "$COMPARE_FIXTURE/compare.sh"

    cat > "$COMPARE_FIXTURE/bin/git" <<'SH_GIT'
#!/usr/bin/env bash
printf 'git %s\n' "$*" >> "$COMPARE_FIXTURE/calls"
SH_GIT
    # Exits with the next of the given codes; 2 stands for a slower benchmark,
    # which phpbench names on stderr.
    cat > "$COMPARE_FIXTURE/vendor/bin/phpbench" <<'SH_PHPBENCH'
#!/usr/bin/env bash
printf 'phpbench %s\n' "$*" >> "$COMPARE_FIXTURE/calls"
read -r code rest < "$COMPARE_FIXTURE/codes"
echo "$rest" > "$COMPARE_FIXTURE/codes"
if [[ "$code" -eq 2 ]]; then
    exec 1>&2
    printf '2 variants failed:\n\n  ✘ \\PhelTest\\Benchmark\\Lang\\FooBench::bench_slow # \n\n    1) mode(variant[time][avg]) <= 1\n'
    printf '  ✘ \\PhelTest\\Benchmark\\Lang\\FooBench::bench_slow # set b\n\n'
fi
exit "$code"
SH_PHPBENCH
    chmod +x "$COMPARE_FIXTURE/bin/git" "$COMPARE_FIXTURE/vendor/bin/phpbench"
}

function tear_down() {
    if [[ -n "$COMPARE_FIXTURE" && "$COMPARE_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$COMPARE_FIXTURE"
    fi
}

# Runs the step with one phpbench exit code per run and prints its own code.
function compare_with_codes() {
    local status=0
    echo "$*" > "$COMPARE_FIXTURE/codes"
    (cd "$COMPARE_FIXTURE" && PATH="$COMPARE_FIXTURE/bin:$PATH" bash -e compare.sh >/dev/null 2>&1) || status=$?
    echo "$status"
}

function phpbench_runs() {
    grep -c '^phpbench run' "$COMPARE_FIXTURE/calls" || true
}

function test_a_comparison_without_a_slower_benchmark_measures_once() {
    assert_equals 0 "$(compare_with_codes 0)"
    assert_equals 1 "$(phpbench_runs)"
    assert_contains '--ref=baseline' "$(cat "$COMPARE_FIXTURE/calls")"
}

function test_a_benchmark_that_is_slower_only_once_passes() {
    assert_equals 0 "$(compare_with_codes 2 0 0)"
    assert_equals 3 "$(phpbench_runs)"
}

function test_a_benchmark_that_is_slower_twice_fails() {
    assert_equals 2 "$(compare_with_codes 2 0 2)"
}

function test_the_second_measurement_takes_base_and_head_of_the_slower_benchmark_only() {
    compare_with_codes 2 0 0 > /dev/null
    local second
    second=$(sed -n '/^phpbench/,$p' "$COMPARE_FIXTURE/calls" | tail -n +2)

    assert_equals "$(printf '%s\n' \
        'git checkout --quiet --force --detach base' \
        'git checkout --quiet head -- tests/php/Benchmark phpbench.json' \
        'phpbench run --iterations=5 --warmup=2 --report=aggregate --tag=again --store --tolerate-failure --filter=FooBench::bench_slow$ tests/php/Benchmark/FooBench.php' \
        'git checkout --quiet --force head' \
        'phpbench run --iterations=5 --warmup=2 --report=aggregate --ref=again --filter=FooBench::bench_slow$ tests/php/Benchmark/FooBench.php')" "$second"
}

function test_an_error_fails_without_a_second_measurement() {
    assert_equals 1 "$(compare_with_codes 1)"
    assert_equals 1 "$(phpbench_runs)"
}

function test_an_error_in_the_second_measurement_fails() {
    assert_equals 1 "$(compare_with_codes 2 1)"
    assert_equals 1 "$(compare_with_codes 2 0 1)"
}
