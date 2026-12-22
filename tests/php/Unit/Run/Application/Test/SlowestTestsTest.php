<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Test;

use Phel\Run\Application\Test\SlowestTests;
use PHPUnit\Framework\TestCase;

final class SlowestTestsTest extends TestCase
{
    public function test_it_lists_the_slowest_of_every_namespace_in_one_list(): void
    {
        $slowest = new SlowestTests();
        $slowest->add(SlowestTests::fromFrameValue([
            ['ns' => 'app.a-test', 'test-name' => 'slow', 'duration-ms' => 1500],
            ['ns' => 'app.a-test', 'test-name' => 'quick', 'duration-ms' => 0.25],
        ]));
        $slowest->add(SlowestTests::fromFrameValue([
            ['ns' => 'app.b-test', 'test-name' => 'slower', 'duration-ms' => 2000.4],
            ['ns' => 'app.b-test', 'test-name' => 'a<b->c', 'duration-ms' => 999.994],
        ]));

        self::assertSame(
            <<<'TXT'

            Slowest 3 test(s):
              2.00 s  app.b-test/slower
              1.50 s  app.a-test/slow
              999.99 ms  app.b-test/a<b->c

            TXT,
            $slowest->report(3),
        );
    }

    public function test_it_prints_nothing_without_a_limit_or_a_test(): void
    {
        self::assertSame('', SlowestTests::fromFrameValue([['ns' => 'a', 'test-name' => 'b', 'duration-ms' => 1]])->report(0));
        self::assertSame('', new SlowestTests()->report(3));
    }

    public function test_a_result_without_the_list_adds_nothing(): void
    {
        self::assertSame('', SlowestTests::fromFrameValue(null)->report(3));
        self::assertSame('', SlowestTests::fromFrameValue(['not a test'])->report(3));
    }
}
