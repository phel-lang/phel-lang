<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mutate\Domain;

use InvalidArgumentException;
use Phel\Mutate\Domain\MemoryLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const PHP_INT_MAX;

final class MemoryLimitTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?int}>
     */
    public static function values(): iterable
    {
        yield 'bytes' => ['1073741824', 1024 ** 3];
        yield 'kilobytes' => ['512K', 512 * 1024];
        yield 'megabytes' => ['512M', 512 * 1024 ** 2];
        yield 'gigabytes' => ['3G', 3 * 1024 ** 3];
        yield 'lowercase unit' => ['3g', 3 * 1024 ** 3];
        yield 'the largest size' => ['9223372036854775807', PHP_INT_MAX];
        yield 'unlimited' => ['-1', null];
        yield 'zero' => ['0', null];
        yield 'leading zero' => ['01G', null];
        yield 'empty' => ['', null];
        yield 'two-letter unit' => ['3GB', null];
        yield 'decimal' => ['1.5G', null];
        yield 'bytes past PHP_INT_MAX' => ['18446744073709551615', null];
        yield 'one byte past PHP_INT_MAX' => ['9223372036854775808', null];
        yield 'gigabytes past PHP_INT_MAX' => ['8589934592G', null];
    }

    #[DataProvider('values')]
    public function test_bytes_reads_only_a_finite_size(string $value, ?int $bytes): void
    {
        self::assertSame($bytes, MemoryLimit::bytes($value));
    }

    public function test_the_ceiling_is_the_cap_without_a_finite_parent_maximum(): void
    {
        self::assertSame(3 * 1024 ** 3, MemoryLimit::ceiling('3G', '-1'));
        self::assertSame(3 * 1024 ** 3, MemoryLimit::ceiling('3G', false));
    }

    public function test_the_ceiling_is_a_lower_parent_maximum(): void
    {
        self::assertSame(512 * 1024 ** 2, MemoryLimit::ceiling('3G', '512M'));
        self::assertSame(3 * 1024 ** 3, MemoryLimit::ceiling('3G', '8G'));
    }

    public function test_the_parent_maximum_is_read_as_php_reads_it(): void
    {
        self::assertSame(256 * 1024 ** 2, MemoryLimit::ceiling('3G', '+256M'));
        self::assertSame(256 * 1024 ** 2, MemoryLimit::ceiling('3G', '256m'));
        self::assertSame(3 * 1024 ** 3, MemoryLimit::ceiling('3G', 'garbage'));
        self::assertSame(3 * 1024 ** 3, MemoryLimit::ceiling('3G', '0'));
    }

    public function test_the_ceiling_refuses_an_unlimited_cap(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MemoryLimit::ceiling('-1', '512M');
    }
}
