#!/usr/bin/env bash

# Prints the files of one shard, one per line. Every file under <root> whose
# name matches <name-pattern> is weighted by its lines matching <weight-regex>
# and dealt greedily to the lightest shard, so each file lands in exactly one
# shard and the shards stay close in weight.

set -euo pipefail

if [[ $# -ne 5 || ! "$1" =~ ^[1-9][0-9]*$ || ! "$2" =~ ^[1-9][0-9]*$ || "$1" -gt "$2" ]]; then
    echo 'Usage: shard-files.sh <index> <total> <root> <name-pattern> <weight-regex>  (1 <= index <= total)' >&2
    exit 1
fi

if [[ ! -d "$3" ]]; then
    echo "No such directory: $3" >&2
    exit 1
fi

find "$3" -type f -name "$4" | LC_ALL=C sort | while IFS= read -r file; do
    printf '%s\t%s\n' "$(grep -cE "$5" "$file" || true)" "$file"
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
