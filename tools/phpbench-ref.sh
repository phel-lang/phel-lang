#!/usr/bin/env bash

# Compares the benchmarks with the stored `baseline` tag (`composer phpbench-ref`).
# PHPBench compares a variant that has no baseline entry with itself, so its
# relative assert cannot fail. This lists those variants and fails, so the
# caller records the baseline again for them.

set -euo pipefail

phpbench=${PHPBENCH:-./vendor/bin/phpbench}
dump=$(mktemp)
trap 'rm -f "$dump"' EXIT

status=0
"$phpbench" run --ref=baseline --report=aggregate --progress=plain --ansi --dump-file="$dump" "$@" || status=$?

if [[ ! -s "$dump" ]]; then
    exit "$status"
fi

missing=$(php -r '
    $suite = simplexml_load_file($argv[1]);
    foreach ($suite->xpath("//variant[not(baseline-stats)]") as $variant) {
        $subject = $variant->xpath("parent::subject")[0];
        $benchmark = $subject->xpath("parent::benchmark")[0];
        printf("%s::%s (%s)\n", $benchmark["class"], $subject["name"], $variant->{"parameter-set"}["name"]);
    }
' "$dump")

if [[ -n "$missing" ]]; then
    echo >&2
    echo 'These variants have no entry in the baseline, so they were compared with themselves:' >&2
    echo "$missing" >&2
    echo 'Record the baseline for them with `composer phpbench-base` (same filter), then compare again.' >&2
    exit 1
fi

exit "$status"
