#!/usr/bin/env bash

# Prints the benchmark files of one shard, one per line. Files are weighted by
# their `bench` methods and dealt greedily to the lightest shard, so every file
# lands in exactly one shard and the shards stay close in subject count.

set -euo pipefail

if [[ $# -ne 2 || ! "$1" =~ ^[1-9][0-9]*$ || ! "$2" =~ ^[1-9][0-9]*$ || "$1" -gt "$2" ]]; then
    echo 'Usage: benchmark-shard.sh <index> <total>  (1 <= index <= total)' >&2
    exit 1
fi

benchmark_root=${BENCHMARK_ROOT:-tests/php/Benchmark}

find "$benchmark_root" -type f -name '*Bench.php' | LC_ALL=C sort | while IFS= read -r file; do
    printf '%s\t%s\n' "$(grep -cE 'public function bench' "$file" || true)" "$file"
done | LC_ALL=C sort -t "$(printf '\t')" -k1,1nr -k2,2 | awk -F '\t' -v index_wanted="$1" -v total="$2" '
    {
        lightest = 1
        for (shard = 2; shard <= total; shard++) {
            if (load[shard] < load[lightest]) {
                lightest = shard
            }
        }
        load[lightest] += $1
        if (lightest == index_wanted) {
            print $2
        }
    }
' | LC_ALL=C sort
