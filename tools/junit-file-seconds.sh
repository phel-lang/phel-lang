#!/usr/bin/env bash

# Prints the seconds each test file took in a PHPUnit JUnit log, slowest first,
# one `<seconds>\t<path>` line per file, with <root>/ stripped from the path.
# A test counts for the class suite that ran it, not for `testcase/@file`,
# which names the file declaring the method (an abstract parent when inherited).

set -euo pipefail

if [[ $# -ne 2 ]]; then
    echo 'Usage: junit-file-seconds.sh <junit.xml> <root>' >&2
    exit 1
fi

grep -oE '<testsuite [^>]*>|</testsuite>|<testcase [^>]*>' "$1" | awk -v root="${2%/}/" '
    function attribute(name,    value) {
        if (match($0, " " name "=\"[^\"]*\"")) {
            value = substr($0, RSTART + length(name) + 3, RLENGTH - length(name) - 4)
        }
        return value
    }
    /^<testsuite / {
        file = attribute("file")
        if (file == "" || index(attribute("name"), "::") > 0) {
            file = depth > 0 ? suite[depth] : ""
        }
        if ($0 !~ /\/>$/) {
            suite[++depth] = file
        }
        next
    }
    /^<\/testsuite>/ {
        depth--
        next
    }
    {
        file = depth > 0 && suite[depth] != "" ? suite[depth] : attribute("file")
        if (index(file, root) == 1) {
            file = substr(file, length(root) + 1)
        }
        total[file] += attribute("time")
    }
    END {
        for (file in total) {
            printf "%d\t%s\n", total[file] + 0.5, file
        }
    }
' | LC_ALL=C sort -t "$(printf '\t')" -k1,1nr -k2,2
