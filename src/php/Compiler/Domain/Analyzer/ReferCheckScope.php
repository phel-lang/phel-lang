<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

/**
 * Holds back the check that every `:refer` names a definition of its
 * namespace. A scan that reads only a file's `ns` form runs before that
 * file's dependencies load, so a namespace can look loaded while it is not:
 * `phel.core` holds `*build-mode*` before core itself loads (#3992). The
 * compile that loads the file still runs the check.
 *
 * @internal
 */
final class ReferCheckScope
{
    private static int $suspended = 0;

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function without(callable $work): mixed
    {
        ++self::$suspended;
        try {
            return $work();
        } finally {
            --self::$suspended;
        }
    }

    public static function isSuspended(): bool
    {
        return self::$suspended > 0;
    }
}
