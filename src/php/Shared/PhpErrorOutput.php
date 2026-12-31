<?php

declare(strict_types=1);

namespace Phel\Shared;

use function error_reporting;
use function in_array;
use function ini_get;
use function strtolower;
use function trim;

/**
 * Whether PHP itself would show or log an error, read from its own settings.
 *
 * @internal
 */
final class PhpErrorOutput
{
    /** What PHP reads as "off" in a boolean setting. */
    private const array OFF_SPELLINGS = ['', '0', 'off', 'no', 'false'];

    public static function reports(int $level): bool
    {
        if ((error_reporting() & $level) === 0) {
            return false;
        }

        return self::isOn('display_errors') || self::isOn('log_errors');
    }

    /**
     * `display_errors` also takes `stderr` and `stdout`, which `filter_var()`
     * would read as off.
     */
    public static function isOn(string $setting): bool
    {
        return !in_array(strtolower(trim((string) ini_get($setting))), self::OFF_SPELLINGS, true);
    }
}
