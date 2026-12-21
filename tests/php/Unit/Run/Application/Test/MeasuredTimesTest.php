<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Test;

use Phel\Run\Application\Test\Counts;
use Phel\Run\Application\Test\MeasuredTimes;
use Phel\Run\Application\Test\WorkerOutcome;
use Phel\Run\Application\Test\WorkerResult;
use PHPUnit\Framework\TestCase;

final class MeasuredTimesTest extends TestCase
{
    public function test_a_whole_run_replaces_the_recorded_times(): void
    {
        $times = new MeasuredTimes();
        $times->add($this->ran('passes', 1.0));
        $times->add($this->ran('fails', 2.0, ok: false));

        self::assertSame(
            ['passes' => 1.0, 'fails' => 2.0, 'elsewhere' => 5.0],
            $times->mergeInto(['passes' => 9.0, 'fails' => 9.0, 'elsewhere' => 5.0]),
        );
    }

    public function test_a_result_that_says_nothing_about_the_next_run_is_left_out(): void
    {
        $ran = new Counts(pass: 1, total: 1);
        $times = new MeasuredTimes();
        $times->add(new WorkerResult(0, 'has no tests', true, '', [], new Counts(), seconds: 0.1));
        $times->add(new WorkerResult(1, 'focused', true, '', [], $ran, focused: true, seconds: 0.1));
        $times->add(new WorkerResult(2, 'does not compile', false, '', [], $ran, WorkerOutcome::CompileError, seconds: 0.1));
        $times->add(WorkerResult::fromCrash(3, 'crashes', ''));

        self::assertSame([], $times->mergeInto([]));
    }

    public function test_a_timeout_only_raises_a_time(): void
    {
        $times = new MeasuredTimes();
        $times->add(WorkerResult::fromTimeout(0, 'longer', 10, 'hangs'));
        $times->add(WorkerResult::fromTimeout(1, 'shorter', 10, 'hangs'));
        $times->add(WorkerResult::fromTimeout(2, 'new', 10, 'hangs'));

        self::assertSame(['longer' => 40.0, 'shorter' => 10.0, 'new' => 10.0], $times->mergeInto(['longer' => 40.0, 'shorter' => 1.0]));
    }

    public function test_a_run_of_picked_tests_only_raises_a_time(): void
    {
        $times = new MeasuredTimes(ranEveryTest: false);
        $times->add($this->ran('longer', 0.5));
        $times->add($this->ran('shorter', 2.0));

        self::assertSame(['longer' => 40.0, 'shorter' => 2.0], $times->mergeInto(['longer' => 40.0, 'shorter' => 1.0]));
    }

    public function test_under_fail_fast_only_a_passing_namespace_ran_every_test(): void
    {
        $times = new MeasuredTimes(failFast: true);
        $times->add($this->ran('passes', 0.5));
        $times->add($this->ran('fails', 0.5, ok: false));

        self::assertSame(['passes' => 0.5, 'fails' => 9.0], $times->mergeInto(['passes' => 9.0, 'fails' => 9.0]));
    }

    private function ran(string $namespace, float $seconds, bool $ok = true): WorkerResult
    {
        return new WorkerResult(0, $namespace, $ok, '', [], new Counts(pass: 1, total: 1), seconds: $seconds);
    }
}
