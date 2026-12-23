<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use function array_last;
use function explode;
use function ltrim;
use function str_replace;

/**
 * The name of a PHP class in a source: `app.shapes.Point` or `\app\shapes\Point`.
 *
 * @internal
 */
final class ClassName
{
    /**
     * `\app\shapes\Point` for both spellings.
     */
    public static function rooted(string $name): string
    {
        return '\\' . ltrim(str_replace('.', '\\', $name), '\\');
    }

    /**
     * `Point`
     */
    public static function short(string $name): string
    {
        return array_last(explode('\\', self::rooted($name)));
    }
}
