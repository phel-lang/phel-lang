<?php

declare(strict_types=1);

namespace Phel\Mutate\Domain;

use InvalidArgumentException;

use function ini_parse_quantity;
use function intdiv;
use function min;
use function preg_match;
use function sprintf;
use function strtoupper;

use const PHP_INT_MAX;

/**
 * A finite `memory_limit` as a byte count. PHP reads `-1`, `0` and a size
 * past PHP_INT_MAX (it wraps to -1) as no limit at all, so those are refused.
 *
 * @internal
 */
final class MemoryLimit
{
    private const array UNIT_BYTES = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];

    /**
     * @return positive-int|null null unless `$value` is a positive whole size such as `3G` or `512m`
     */
    public static function bytes(string $value): ?int
    {
        if (preg_match('/^([1-9]\d*)([KMG]?)$/i', $value, $m) !== 1) {
            return null;
        }

        $count = (int) $m[1];
        $unit = self::UNIT_BYTES[strtoupper($m[2])];
        if ((string) $count !== $m[1] || $count < 1 || $count > intdiv(PHP_INT_MAX, $unit)) {
            return null;
        }

        return $count * $unit;
    }

    /**
     * The worker's ceiling: `$cap`, or a lower finite `max_memory_limit` the
     * parent was started with, so a worker never gets more than the parent may.
     *
     * @return positive-int
     */
    public static function ceiling(string $cap, string|false $parentMaximum): int
    {
        $cap = self::bytes($cap) ?? throw new InvalidArgumentException(sprintf('"%s" is not a finite memory limit.', $cap));
        // The parent's value went through PHP's own parser, which also takes `+256M`.
        $parent = $parentMaximum === false ? 0 : @ini_parse_quantity($parentMaximum);

        return $parent > 0 ? min($cap, $parent) : $cap;
    }
}
