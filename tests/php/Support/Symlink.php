<?php

declare(strict_types=1);

namespace PhelTest\Support;

use function is_dir;
use function rmdir;
use function unlink;

use const PHP_OS_FAMILY;

final class Symlink
{
    public static function remove(string $link): void
    {
        if (PHP_OS_FAMILY === 'Windows' && is_dir($link)) {
            rmdir($link);

            return;
        }

        unlink($link);
    }
}
