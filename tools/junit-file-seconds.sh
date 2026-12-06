#!/usr/bin/env bash

# Prints the seconds each test file took in a PHPUnit JUnit log, slowest first,
# one `<seconds>\t<path>` line per file, with <root>/ stripped from the path.

set -euo pipefail

if [[ $# -ne 2 ]]; then
    echo 'Usage: junit-file-seconds.sh <junit.xml> <root>' >&2
    exit 1
fi

grep -o '<testcase [^>]*>' "$1" | awk -v root="${2%/}/" '
    {
        file = ""
        seconds = 0
        if (match($0, / file="[^"]*"/)) {
            file = substr($0, RSTART + 7, RLENGTH - 8)
        }
        if (match($0, / time="[^"]*"/)) {
            seconds = substr($0, RSTART + 7, RLENGTH - 8)
        }
        if (index(file, root) == 1) {
            file = substr(file, length(root) + 1)
        }
        total[file] += seconds
    }
    END {
        for (file in total) {
            printf "%d\t%s\n", total[file] + 0.5, file
        }
    }
' | LC_ALL=C sort -t "$(printf '\t')" -k1,1nr -k2,2
