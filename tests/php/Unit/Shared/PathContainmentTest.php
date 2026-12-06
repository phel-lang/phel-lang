<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\PathContainment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathContainmentTest extends TestCase
{
    public static function providePathsUnderTheirDirectory(): iterable
    {
        yield 'posix' => ['/app/tests/phel/core-test.phel', '/app/tests/phel', 'core-test.phel'];
        yield 'nested' => ['/app/tests/phel/a/b.phel', '/app/tests/phel', 'a/b.phel'];
        yield 'backslashes' => ['C:\\app\\tests\\phel\\core-test.phel', 'C:\\app\\tests\\phel', 'core-test.phel'];
        yield 'mixed separators' => ['C:\\app/tests\\phel/a\\b.phel', 'C:/app\\tests/phel', 'a/b.phel'];
        yield 'trailing separator on the root' => ['/app/tests/phel/core-test.phel', '/app/tests/phel/', 'core-test.phel'];
        yield 'trailing backslash on the root' => ['C:\\app\\src\\main.phel', 'C:\\app\\src\\', 'main.phel'];
        yield 'root equal to the file' => ['/app/src/main.phel', '/app/src/main.phel', ''];
        yield 'root equal to the directory with a trailing separator' => ['C:\\app\\src\\', 'C:\\app\\src', ''];
        yield 'filesystem root' => ['/app/src/main.phel', '/', 'app/src/main.phel'];
        yield 'drive root' => ['C:\\app\\src\\main.phel', 'C:\\', 'app/src/main.phel'];
        yield 'phar' => ['phar:///usr/bin/phel.phar/src/phel/core.phel', 'phar:///usr/bin/phel.phar/src/phel', 'core.phel'];
        yield 'phar on a drive' => ['phar://C:\\bin\\phel.phar/src/phel/core.phel', 'phar://C:/bin/phel.phar/src', 'phel/core.phel'];
    }

    #[DataProvider('providePathsUnderTheirDirectory')]
    public function test_a_path_under_its_directory_is_contained(string $path, string $directory, string $relative): void
    {
        self::assertTrue(PathContainment::isUnder($path, $directory, windows: false));
        self::assertTrue(PathContainment::isUnder($path, $directory, windows: true));
        self::assertSame($relative, PathContainment::relativeTo($path, $directory, windows: false));
        self::assertSame($relative, PathContainment::relativeTo($path, $directory, windows: true));
    }

    public static function providePathsOutsideTheirDirectory(): iterable
    {
        yield 'sibling with the same prefix' => ['/app/tests/phel-other/x.phel', '/app/tests/phel'];
        yield 'sibling with the same prefix, backslashes' => ['C:\\app\\tests\\phel-other\\x.phel', 'C:\\app\\tests\\phel'];
        yield 'sibling with the same prefix, trailing separator' => ['/app/src-extra/x.phel', '/app/src/'];
        yield 'parent of the directory' => ['/app', '/app/src'];
        yield 'other drive' => ['D:\\app\\src\\main.phel', 'C:\\app\\src'];
        yield 'other phar' => ['phar:///usr/bin/other.phar/src/core.phel', 'phar:///usr/bin/phel.phar/src'];
        yield 'empty directory' => ['/app/src/main.phel', ''];
        yield 'empty path' => ['', '/app/src'];
    }

    #[DataProvider('providePathsOutsideTheirDirectory')]
    public function test_a_path_outside_its_directory_is_not_contained(string $path, string $directory): void
    {
        self::assertFalse(PathContainment::isUnder($path, $directory, windows: false));
        self::assertFalse(PathContainment::isUnder($path, $directory, windows: true));
        self::assertNull(PathContainment::relativeTo($path, $directory, windows: false));
    }

    public function test_windows_compares_case_insensitively_and_keeps_the_path_spelling(): void
    {
        self::assertSame('Tests/Core.phel', PathContainment::relativeTo('c:\\App\\Tests\\Core.phel', 'C:\\app', windows: true));
        self::assertNull(PathContainment::relativeTo('/App/Tests/Core.phel', '/app', windows: false));
    }

    public function test_windows_ignores_the_long_path_prefix(): void
    {
        self::assertTrue(PathContainment::isUnder('\\\\?\\C:\\app\\cache\\x', 'C:\\app', windows: true));
        self::assertTrue(PathContainment::isUnder('C:\\app\\cache\\x', '\\\\?\\C:\\app', windows: true));
        self::assertTrue(PathContainment::isUnder('\\\\?\\UNC\\server\\share\\app\\x', '\\\\server\\share\\app', windows: true));
        self::assertFalse(PathContainment::isUnder('\\\\?\\C:\\app\\cache\\x', 'C:\\app', windows: false));
    }
}
