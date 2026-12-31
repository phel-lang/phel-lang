<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\PhpErrorOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function error_reporting;
use function ini_get;
use function ini_set;

use const E_ALL;
use const E_USER_WARNING;

final class PhpErrorOutputTest extends TestCase
{
    private string $display;

    private string $log;

    private int $level;

    protected function setUp(): void
    {
        $this->display = (string) ini_get('display_errors');
        $this->log = (string) ini_get('log_errors');
        $this->level = error_reporting(E_ALL);
    }

    protected function tearDown(): void
    {
        ini_set('display_errors', $this->display);
        ini_set('log_errors', $this->log);
        error_reporting($this->level);
    }

    #[DataProvider('provideSpellings')]
    public function test_it_reads_a_setting_as_php_does(string $value, bool $isOn): void
    {
        ini_set('display_errors', $value);

        self::assertSame($isOn, PhpErrorOutput::isOn('display_errors'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideSpellings(): iterable
    {
        yield 'empty' => ['', false];
        yield 'zero' => ['0', false];
        yield 'off' => ['Off', false];
        yield 'off with a space' => ['off ', false];
        yield 'one' => ['1', true];
        yield 'stderr' => ['stderr', true];
    }

    public function test_a_level_is_reported_when_one_output_is_on(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');

        self::assertTrue(PhpErrorOutput::reports(E_USER_WARNING));
    }

    public function test_a_level_is_not_reported_when_both_outputs_are_off(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');

        self::assertFalse(PhpErrorOutput::reports(E_USER_WARNING));
    }

    public function test_a_masked_level_is_not_reported(): void
    {
        ini_set('display_errors', '1');
        error_reporting(E_ALL & ~E_USER_WARNING);

        self::assertFalse(PhpErrorOutput::reports(E_USER_WARNING));
    }
}
