#!/usr/bin/env bash

# Prints the files of one shard, one per line. Every file under <root> whose
# name matches <name-pattern> is weighted and dealt greedily to the lightest
# shard, so each file lands in exactly one shard and the shards stay close in
# weight. A file's weight is its seconds in <seconds-file> (`<seconds>\t<path>`
# lines, `#` for comments) when listed there, otherwise its lines matching
# <weight-regex> times <seconds-per-match> (1 without a seconds file).

set -euo pipefail

if [[ ($# -ne 5 && $# -ne 7) || ! "$1" =~ ^[1-9][0-9]*$ || ! "$2" =~ ^[1-9][0-9]*$ || "$1" -gt "$2" ]]; then
    echo 'Usage: shard-files.sh <index> <total> <root> <name-pattern> <weight-regex> [<seconds-file> <seconds-per-match>]  (1 <= index <= total)' >&2
    exit 1
fi

if [[ ! -d "$3" ]]; then
    echo "No such directory: $3" >&2
    exit 1
fi

seconds_file=/dev/null
seconds_per_match=1
if [[ $# -eq 7 ]]; then
    if [[ ! -f "$6" || ! "$7" =~ ^[0-9]+(\.[0-9]+)?$ ]]; then
        echo "Expected a seconds file and a number, got: $6 $7" >&2
        exit 1
    fi
    seconds_file=$6
    seconds_per_match=$7
fi

find "$3" -type f -name "$4" | LC_ALL=C sort | while IFS= read -r file; do
    printf '%s\t%s\n' "$(grep -cE "$5" "$file" || true)" "$file"
done | awk -F '\t' -v per_match="$seconds_per_match" -v seconds_file="$seconds_file" '
    BEGIN {
        while ((getline line < seconds_file) > 0) {
            if (line !~ /^#/ && split(line, field, "\t") == 2) {
                seconds[field[2]] = field[1]
            }
        }
    }
    { printf "%s\t%s\n", ($2 in seconds) ? seconds[$2] : $1 * per_match, $2 }
' | LC_ALL=C sort -t "$(printf '\t')" -k1,1gr -k2,2 | awk -F '\t' -v index_wanted="$1" -v total="$2" '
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
