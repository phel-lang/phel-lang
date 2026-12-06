#!/usr/bin/env bash

set -euo pipefail

SHARD_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SHARD_SCRIPT="$SHARD_ROOT/tools/benchmark-shard.sh"
SHARD_FIXTURE=""

function set_up() {
    SHARD_FIXTURE=$(mktemp -d)
}

function tear_down() {
    if [[ -n "$SHARD_FIXTURE" && "$SHARD_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$SHARD_FIXTURE"
    fi
}

function write_bench() {
    local file="$SHARD_FIXTURE/$1" subjects="$2" i
    mkdir -p "$(dirname "$file")"
    : > "$file"
    for ((i = 0; i < subjects; i++)); do
        printf '    public function bench_%s(): void {}\n' "$i" >> "$file"
    done
}

function shard() {
    (cd "$SHARD_ROOT" && bash "$SHARD_SCRIPT" "$@")
}

function test_shards_are_disjoint_and_cover_every_benchmark_file() {
    local all total index shards
    all=$(cd "$SHARD_ROOT" && find tests/php/Benchmark -type f -name '*Bench.php' | LC_ALL=C sort)

    for total in 1 2 3 4 5 6; do
        shards=''
        for ((index = 1; index <= total; index++)); do
            shards+="$(shard "$index" "$total")"$'\n'
        done
        assert_equals "$all" "$(LC_ALL=C sort <<< "${shards%$'\n'}")" "total $total"
    done
}

function test_files_go_to_the_lightest_shard_by_subject_count() {
    write_bench ABench.php 5
    write_bench BBench.php 3
    write_bench CBench.php 2
    write_bench Nested/DBench.php 1
    write_bench Helper.php 9

    assert_equals "$SHARD_FIXTURE/ABench.php"$'\n'"$SHARD_FIXTURE/Nested/DBench.php" \
        "$(BENCHMARK_ROOT="$SHARD_FIXTURE" bash "$SHARD_SCRIPT" 1 2)"
    assert_equals "$SHARD_FIXTURE/BBench.php"$'\n'"$SHARD_FIXTURE/CBench.php" \
        "$(BENCHMARK_ROOT="$SHARD_FIXTURE" bash "$SHARD_SCRIPT" 2 2)"
}

function test_an_index_outside_the_total_is_rejected() {
    local args status
    for args in '0 4' '5 4' '1' 'a 2' '1 0'; do
        status=0
        # shellcheck disable=SC2086
        shard $args >/dev/null 2>&1 || status=$?
        assert_equals 1 "$status" "$args"
    done
}
