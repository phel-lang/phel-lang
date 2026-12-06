<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Process;

use InvalidArgumentException;
use Phel\Shared\Process\CpuCountDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function ctype_digit;
use function exec;
use function getenv;
use function putenv;

final class CpuCountDetectorTest extends TestCase
{
    private ?string $originalEnv = null;

    protected function setUp(): void
    {
        $env = getenv('PHEL_TEST_WORKERS');
        $this->originalEnv = $env === false ? null : $env;
        putenv('PHEL_TEST_WORKERS');
    }

    protected function tearDown(): void
    {
        if ($this->originalEnv === null) {
            putenv('PHEL_TEST_WORKERS');
        } else {
            putenv('PHEL_TEST_WORKERS=' . $this->originalEnv);
        }
    }

    public function test_env_var_overrides_system_detection(): void
    {
        putenv('PHEL_TEST_WORKERS=3');

        self::assertSame(3, new CpuCountDetector()->detect());
    }

    public function test_env_var_above_cap_is_honoured(): void
    {
        putenv('PHEL_TEST_WORKERS=16');

        self::assertSame(16, new CpuCountDetector()->detect());
    }

    public function test_returns_at_least_one(): void
    {
        $count = new CpuCountDetector()->detect();

        self::assertGreaterThanOrEqual(1, $count);
    }

    public function test_capped_at_default_cap_without_env_override(): void
    {
        $count = new CpuCountDetector()->detect();

        self::assertLessThanOrEqual(CpuCountDetector::DEFAULT_CAP, $count);
    }

    public function test_detect_max_skips_the_default_cap(): void
    {
        $detector = new CpuCountDetector();
        $capped = $detector->detect();
        $uncapped = $detector->detectMax();

        self::assertGreaterThanOrEqual(1, $uncapped);
        self::assertGreaterThanOrEqual($capped, $uncapped);
    }

    public function test_detect_max_honours_env_override(): void
    {
        putenv('PHEL_TEST_WORKERS=12');

        self::assertSame(12, new CpuCountDetector()->detectMax());
    }

    public function test_windows_reads_the_processor_count_from_the_environment(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('NUMBER_OF_PROCESSORS is read on Windows only');
        }

        // On the Windows CI runner a value set with putenv() did not reach the
        // detector, so this reads the value Windows itself set.
        $processors = getenv('NUMBER_OF_PROCESSORS');
        if ($processors === false || !ctype_digit($processors)) {
            self::markTestSkipped('NUMBER_OF_PROCESSORS is not set');
        }

        self::assertSame((int) $processors, new CpuCountDetector()->detectMax());
    }

    public function test_posix_reports_the_count_of_the_system_probe(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no nproc or sysctl');
        }

        exec('nproc 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null', $output, $status);
        if ($status !== 0 || !isset($output[0])) {
            self::markTestSkipped('neither nproc nor sysctl is available');
        }

        self::assertSame((int) $output[0], new CpuCountDetector()->detectMax());
    }

    #[DataProvider('provideInvalidWorkerCounts')]
    public function test_an_invalid_env_var_is_rejected_by_name(string $value): void
    {
        putenv('PHEL_TEST_WORKERS=' . $value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHEL_TEST_WORKERS must be a whole number of at least 1, got "' . $value . '".');

        new CpuCountDetector()->detect();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidWorkerCounts(): iterable
    {
        yield 'word' => ['notanumber'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-4'];
    }
}
