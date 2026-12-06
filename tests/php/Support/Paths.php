<?php

declare(strict_types=1);

namespace PhelTest\Support;

use function str_replace;

use const DIRECTORY_SEPARATOR;

final class Paths
{
    public static function native(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    public static function slashes(string $path): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', $path);
    }
}
