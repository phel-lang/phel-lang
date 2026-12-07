#!/usr/bin/env bash

set -euo pipefail

JUNIT_SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/junit-file-seconds.sh"
JUNIT_FIXTURE=""

function set_up() {
    JUNIT_FIXTURE=$(mktemp -d)
}

function tear_down() {
    if [[ -n "$JUNIT_FIXTURE" && "$JUNIT_FIXTURE" == "${TMPDIR:-/tmp/}"* ]]; then
        rm -rf "$JUNIT_FIXTURE"
    fi
}

function test_it_sums_seconds_per_file_slowest_first() {
    cat > "$JUNIT_FIXTURE/junit.xml" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="integration" tests="4" time="13.5">
    <testsuite name="Fast" file="/w/tests/FastTest.php">
      <testcase name="test_a" file="/w/tests/FastTest.php" line="9" class="Fast" classname="Fast" assertions="1" time="0.4"/>
    </testsuite>
    <testsuite name="Slow" file="/w/tests/Slow/SlowTest.php">
      <testsuite name="Slow::test_b" tests="2" time="12.75">
        <testcase name="test_b with data set #0" file="/w/tests/Slow/SlowTest.php" line="9" class="Slow" classname="Slow" assertions="1" time="6.25"/>
        <testcase name="test_b with data set #1" file="/w/tests/Slow/SlowTest.php" line="9" class="Slow" classname="Slow" assertions="1" time="6.5">
          <failure type="x">boom</failure>
        </testcase>
      </testsuite>
    </testsuite>
  </testsuite>
</testsuites>
XML

    assert_equals $'13\ttests/Slow/SlowTest.php\n0\ttests/FastTest.php' \
        "$(bash "$JUNIT_SCRIPT" "$JUNIT_FIXTURE/junit.xml" /w)"
}

function test_an_inherited_test_counts_for_each_concrete_class() {
    cat > "$JUNIT_FIXTURE/junit.xml" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="integration" tests="3" time="9">
    <testsuite name="Fresh" file="/w/tests/FreshParityTest.php">
      <testcase name="test_parity" file="/w/tests/AbstractParityTestCase.php" line="9" class="Fresh" classname="Fresh" assertions="1" time="3"/>
    </testsuite>
    <testsuite name="Persistent" file="/w/tests/PersistentParityTest.php">
      <testcase name="test_parity" file="/w/tests/AbstractParityTestCase.php" line="9" class="Persistent" classname="Persistent" assertions="1" time="5"/>
      <testcase name="test_own" file="/w/tests/PersistentParityTest.php" line="9" class="Persistent" classname="Persistent" assertions="1" time="1"/>
    </testsuite>
  </testsuite>
</testsuites>
XML

    assert_equals $'6\ttests/PersistentParityTest.php\n3\ttests/FreshParityTest.php' \
        "$(bash "$JUNIT_SCRIPT" "$JUNIT_FIXTURE/junit.xml" /w)"
}

function test_it_requires_a_log_and_a_root() {
    local status=0
    bash "$JUNIT_SCRIPT" "$JUNIT_FIXTURE/junit.xml" >/dev/null 2>&1 || status=$?
    assert_equals 1 "$status"
}
