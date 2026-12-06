#!/usr/bin/env bash

set -euo pipefail

REF_SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/phpbench-ref.sh"
REF_FIXTURE=""

function set_up() {
    REF_FIXTURE=$(mktemp -d)
}

function tear_down() {
    if [[ -n "$REF_FIXTURE" && "$REF_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$REF_FIXTURE"
    fi
}

# A stand-in for phpbench that writes the given suite XML to --dump-file and exits with the given status.
function fake_phpbench() {
    local variants=$1 exit_status=$2
    cat > "$REF_FIXTURE/phpbench" <<BASH
#!/usr/bin/env bash
for arg in "\$@"; do
    case "\$arg" in
        --dump-file=*) cat > "\${arg#--dump-file=}" <<'XML'
<?xml version="1.0"?>
<phpbench><suite><benchmark class="PhelBenchmark\\VectorBench"><subject name="bench_append">$variants</subject></benchmark></suite></phpbench>
XML
        ;;
    esac
done
exit $exit_status
BASH
    chmod +x "$REF_FIXTURE/phpbench"
}

function run_ref() {
    PHPBENCH="$REF_FIXTURE/phpbench" bash "$REF_SCRIPT" "$@" 2>&1
}

function test_it_passes_when_every_variant_has_a_baseline() {
    fake_phpbench '<variant><parameter-set name="small"/><stats/><baseline-stats/></variant>' 0

    local output
    output=$(run_ref)

    assert_equals 0 "$?"
    assert_not_contains 'no entry in the baseline' "$output"
}

function test_it_names_the_variants_missing_from_the_baseline() {
    fake_phpbench '<variant><parameter-set name="small"/><stats/><baseline-stats/></variant><variant><parameter-set name="boundary"/><stats/></variant>' 0

    local output status=0
    output=$(run_ref) || status=$?

    assert_equals 1 "$status"
    assert_contains 'PhelBenchmark\VectorBench::bench_append (boundary)' "$output"
    assert_not_contains 'bench_append (small)' "$output"
}

function test_it_keeps_the_phpbench_failure_when_the_baseline_is_complete() {
    fake_phpbench '<variant><parameter-set name="small"/><stats/><baseline-stats/></variant>' 2

    local status=0
    run_ref > /dev/null || status=$?

    assert_equals 2 "$status"
}

function test_it_passes_its_arguments_to_phpbench() {
    cat > "$REF_FIXTURE/phpbench" <<BASH
#!/usr/bin/env bash
echo "\$@" > "$REF_FIXTURE/args"
BASH
    chmod +x "$REF_FIXTURE/phpbench"

    run_ref --filter=VectorBench > /dev/null

    assert_contains '--ref=baseline' "$(cat "$REF_FIXTURE/args")"
    assert_contains '--filter=VectorBench' "$(cat "$REF_FIXTURE/args")"
}
