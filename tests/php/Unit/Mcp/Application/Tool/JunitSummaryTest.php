<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application\Tool;

use Phel\Mcp\Application\Tool\JunitSummary;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class JunitSummaryTest extends TestCase
{
    public function test_it_reads_counts_and_every_failure_and_error(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><testsuites tests="3" failures="1" errors="1" skipped="0" time="0.0">'
            . '<testsuite name="my-test" tests="3" failures="1" errors="1" skipped="0" time="0.0">'
            . '<testcase name="ok" classname="" file="/p/t.phel" line="2"></testcase>'
            . '<testcase name="bad" classname="" file="/p/t.phel" line="3"><failure message="one &quot;is&quot; two" type="AssertionFailed">(= 1 2)</failure></testcase>'
            . '<testcase name="boom" classname="my-test" file="/p/t.phel" line="4"><error message="" type="Exception">(boom &amp; more)</error></testcase>'
            . '</testsuite></testsuites>';

        self::assertSame([
            'counts' => ['tests' => 3, 'failures' => 1, 'errors' => 1, 'skipped' => 0],
            'failed' => [
                ['namespace' => 'my-test', 'test' => 'bad', 'file' => '/p/t.phel', 'line' => 3, 'kind' => 'failure', 'type' => 'AssertionFailed', 'message' => 'one "is" two', 'details' => '(= 1 2)'],
                ['namespace' => 'my-test', 'test' => 'boom', 'file' => '/p/t.phel', 'line' => 4, 'kind' => 'error', 'type' => 'Exception', 'message' => '', 'details' => '(boom & more)'],
            ],
            'failedOmitted' => 0,
        ], new JunitSummary()->summarize($xml));
    }

    public function test_failures_past_the_cap_are_only_counted(): void
    {
        $cases = str_repeat('<testcase name="bad" file="/p/t.phel" line="3"><failure message="m" type="AssertionFailed">x</failure></testcase>', 60);
        $summary = new JunitSummary()->summarize(
            '<testsuites tests="60" failures="60" errors="0" skipped="0"><testsuite name="t">' . $cases . '</testsuite></testsuites>',
        );

        self::assertNotNull($summary);
        self::assertCount(50, $summary['failed']);
        self::assertSame(10, $summary['failedOmitted']);
    }

    public function test_an_empty_run_has_zero_counts(): void
    {
        self::assertSame(
            ['counts' => ['tests' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0], 'failed' => [], 'failedOmitted' => 0],
            new JunitSummary()->summarize('<?xml version="1.0" encoding="UTF-8"?><testsuites tests="0" failures="0" errors="0" skipped="0" time="0.0"></testsuites>'),
        );
    }

    public function test_a_document_that_is_not_a_report_gives_null(): void
    {
        self::assertNull(new JunitSummary()->summarize(''));
    }
}
