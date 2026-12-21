<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Cache;

use Phel\Build\Domain\Cache\SourceFilePath;
use PHPUnit\Framework\TestCase;

use function dirname;

use const DIRECTORY_SEPARATOR;

final class SourceFilePathTest extends TestCase
{
    /**
     * `phel build` finds the compiled parts of `phel.core` by this path. With
     * two spellings a build made with phel.phar on Windows left them out.
     */
    public function test_a_path_inside_a_phar_has_one_spelling_on_windows(): void
    {
        self::assertSame(
            'phar://D:/a/phel.phar/src/phel/core/meta.phel',
            SourceFilePath::normalize('phar://D:/a/phel.phar/src/phel\core\meta.phel', windows: true),
        );
        self::assertSame(
            'phar://D:/a/phel.phar/src/phel/core/meta.phel',
            SourceFilePath::normalize('phar://D:/a/phel.phar/src/phel/core/meta.phel', windows: true),
        );
    }

    public function test_a_backslash_is_part_of_the_name_elsewhere(): void
    {
        self::assertSame(
            'phar:///a/phel.phar/src/od\d.phel',
            SourceFilePath::normalize('phar:///a/phel.phar/src/od\d.phel', windows: false),
        );
    }

    public function test_a_file_path_is_resolved(): void
    {
        self::assertSame(
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'missing.phel',
            SourceFilePath::normalize(__DIR__ . '/../missing.phel'),
        );
    }
}
