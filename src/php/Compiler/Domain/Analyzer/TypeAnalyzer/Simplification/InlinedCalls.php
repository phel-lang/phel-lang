<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

/**
 * Counts the calls that {@see CallInliner} replaced. Two equal counts say that
 * a form analysed in between holds what its source says.
 *
 * @internal
 */
final class InlinedCalls
{
    private static int $count = 0;

    public static function add(): void
    {
        ++self::$count;
    }

    public static function count(): int
    {
        return self::$count;
    }

    public static function reset(): void
    {
        self::$count = 0;
    }
}
