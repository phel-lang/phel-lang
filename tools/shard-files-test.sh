#!/usr/bin/env bash

set -euo pipefail

SHARD_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SHARD_SCRIPT="$SHARD_ROOT/tools/shard-files.sh"
SHARD_FIXTURE=""

function set_up() {
    SHARD_FIXTURE=$(mktemp -d)
}

function tear_down() {
    if [[ -n "$SHARD_FIXTURE" && "$SHARD_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$SHARD_FIXTURE"
    fi
}

function write_file() {
    local file="$SHARD_FIXTURE/$1" weight="$2" i
    mkdir -p "$(dirname "$file")"
    : > "$file"
    for ((i = 0; i < weight; i++)); do
        printf '    public function bench_%s(): void {}\n' "$i" >> "$file"
    done
}

function shard() {
    (cd "$SHARD_ROOT" && bash "$SHARD_SCRIPT" "$@")
}

function assert_shards_cover() {
    local root="$1" pattern="$2" all total index shards
    shift 2
    all=$(cd "$SHARD_ROOT" && find "$root" -type f -name "$pattern" | LC_ALL=C sort)

    for total in 1 2 3 4 5 6; do
        shards=''
        for ((index = 1; index <= total; index++)); do
            shards+="$(shard "$index" "$total" "$root" "$pattern" "$@")"$'\n'
        done
        assert_equals "$all" "$(LC_ALL=C sort <<< "${shards%$'\n'}")" "$root, total $total"
    done
}

function test_benchmark_shards_are_disjoint_and_cover_every_benchmark_file() {
    assert_shards_cover tests/php/Benchmark '*Bench.php' 'public function bench'
}

function test_integration_shards_are_disjoint_and_cover_every_integration_test_file() {
    assert_shards_cover tests/php/Integration '*Test.php' 'public function test|#\[Test\]' \
        tools/integration-shard-seconds.tsv 0.3
}

function test_integration_shards_hold_exactly_the_files_phpunit_runs_for_the_suite() {
    local suite shards='' index
    suite=$(cd "$SHARD_ROOT" && vendor/bin/phpunit --testsuite=integration --list-test-files \
        | sed -n "s#^ - $SHARD_ROOT/##p" | LC_ALL=C sort)
    for index in 1 2 3 4; do
        shards+="$(shard "$index" 4 tests/php/Integration '*Test.php' 'public function test|#\[Test\]' \
            tools/integration-shard-seconds.tsv 0.3)"$'\n'
    done

    assert_not_empty "$suite"
    assert_equals "$suite" "$(LC_ALL=C sort <<< "${shards%$'\n'}")"
}

function test_files_go_to_the_lightest_shard_by_weight() {
    write_file ABench.php 5
    write_file BBench.php 3
    write_file CBench.php 2
    write_file Nested/DBench.php 1
    write_file Helper.php 9

    assert_equals "$SHARD_FIXTURE/ABench.php"$'\n'"$SHARD_FIXTURE/Nested/DBench.php" \
        "$(bash "$SHARD_SCRIPT" 1 2 "$SHARD_FIXTURE" '*Bench.php' 'public function bench')"
    assert_equals "$SHARD_FIXTURE/BBench.php"$'\n'"$SHARD_FIXTURE/CBench.php" \
        "$(bash "$SHARD_SCRIPT" 2 2 "$SHARD_FIXTURE" '*Bench.php' 'public function bench')"
}

function test_listed_seconds_override_the_scaled_match_count() {
    write_file ABench.php 5
    write_file BBench.php 3
    write_file CBench.php 2
    printf '# measured\n4\t%s\n' "$SHARD_FIXTURE/CBench.php" > "$SHARD_FIXTURE/seconds.tsv"

    assert_equals "$SHARD_FIXTURE/CBench.php" \
        "$(bash "$SHARD_SCRIPT" 1 2 "$SHARD_FIXTURE" '*Bench.php' 'public function bench' "$SHARD_FIXTURE/seconds.tsv" 0.5)"
    assert_equals "$SHARD_FIXTURE/ABench.php"$'\n'"$SHARD_FIXTURE/BBench.php" \
        "$(bash "$SHARD_SCRIPT" 2 2 "$SHARD_FIXTURE" '*Bench.php' 'public function bench' "$SHARD_FIXTURE/seconds.tsv" 0.5)"
}

function test_bad_arguments_are_rejected() {
    local args status
    for args in '0 4' '5 4' '1' 'a 2' '1 0' '1 2 tests/php/Benchmark' '1 2 no/such/dir x y' \
        '1 2 tests x y no/such/file 1' '1 2 tests x y tools/integration-shard-seconds.tsv many'; do
        status=0
        # shellcheck disable=SC2086
        shard $args >/dev/null 2>&1 || status=$?
        assert_equals 1 "$status" "$args"
    done
}
