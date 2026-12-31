<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\PathContainment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathContainmentTest extends TestCase
{
    public static function providePathsUnderTheirDirectoryOnBothSystems(): iterable
    {
        yield 'nested' => ['/app/tests/phel/a/b.phel', '/app/tests/phel', 'a/b.phel'];
        yield 'trailing separator on the root' => ['/app/tests/phel/core-test.phel', '/app/tests/phel/', 'core-test.phel'];
        yield 'root equal to the file' => ['/app/src/main.phel', '/app/src/main.phel', ''];
        yield 'filesystem root' => ['/app/src/main.phel', '/', 'app/src/main.phel'];
        yield 'phar' => ['phar:///usr/bin/phel.phar/src/phel/core.phel', 'phar:///usr/bin/phel.phar/src/phel', 'core.phel'];
    }

    #[DataProvider('providePathsUnderTheirDirectoryOnBothSystems')]
    public function test_a_path_under_its_directory_is_contained_on_both_systems(string $path, string $directory, string $relative): void
    {
        foreach ([new PathContainment(windows: false), new PathContainment(windows: true)] as $paths) {
            self::assertTrue($paths->isUnder($path, $directory));
            self::assertSame($relative, $paths->relativeTo($path, $directory));
        }
    }

    public function test_a_path_is_under_any_of_several_directories(): void
    {
        $paths = new PathContainment(windows: false);

        self::assertTrue($paths->isUnderAny('/app/src/main.phel', ['/app/tests', '/app/src']));
        self::assertFalse($paths->isUnderAny('/app/src/main.phel', ['/app/tests']));
        self::assertFalse($paths->isUnderAny('/app/src/main.phel', []));
    }

    public static function provideWindowsPathsUnderTheirDirectory(): iterable
    {
        yield 'backslashes' => ['C:\\app\\tests\\phel\\core-test.phel', 'C:\\app\\tests\\phel', 'core-test.phel'];
        yield 'mixed separators' => ['C:\\app/tests\\phel/a\\b.phel', 'C:/app\\tests/phel', 'a/b.phel'];
        yield 'trailing backslash on the root' => ['C:\\app\\src\\main.phel', 'C:\\app\\src\\', 'main.phel'];
        yield 'root equal to the directory' => ['C:\\app\\src\\', 'C:\\app\\src', ''];
        yield 'drive root' => ['C:\\app\\src\\main.phel', 'C:\\', 'app/src/main.phel'];
        yield 'other letter case' => ['c:\\App\\Tests\\Core.phel', 'C:\\app', 'Tests/Core.phel'];
        yield 'long-path prefix on the file' => ['\\\\?\\C:\\app\\cache\\x', 'C:\\app', 'cache/x'];
        yield 'long-path prefix on the root' => ['C:\\app\\cache\\x', '\\\\?\\C:\\app', 'cache/x'];
        yield 'long UNC prefix' => ['\\\\?\\UNC\\server\\share\\app\\x', '\\\\server\\share\\app', 'x'];
        yield 'phar on a drive' => ['phar://C:\\bin\\phel.phar/src/phel/core.phel', 'phar://C:/bin/phel.phar/src', 'phel/core.phel'];
    }

    #[DataProvider('provideWindowsPathsUnderTheirDirectory')]
    public function test_windows_reads_a_backslash_as_a_separator(string $path, string $directory, string $relative): void
    {
        $paths = new PathContainment(windows: true);

        self::assertTrue($paths->isUnder($path, $directory));
        self::assertSame($relative, $paths->relativeTo($path, $directory));
    }

    #[DataProvider('provideWindowsPathsUnderTheirDirectory')]
    public function test_posix_reads_a_backslash_as_part_of_a_file_name(string $path, string $directory, string $windowsRelative): void
    {
        self::assertNotSame($windowsRelative, new PathContainment(windows: false)->relativeTo($path, $directory));
        self::assertFalse(new PathContainment(windows: false)->isUnder($path, $directory));
    }

    public function test_posix_keeps_a_backslash_in_the_relative_path(): void
    {
        $paths = new PathContainment(windows: false);

        self::assertSame('bench\\case.phel', $paths->relativeTo('/repo/bench\\case.phel', '/repo'));
        self::assertNull($paths->relativeTo('/repo\\bench.phel', '/repo'));
        self::assertNull($paths->relativeTo('/App/Tests/Core.phel', '/app'));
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
    public function test_a_path_outside_its_directory_is_not_contained_on_both_systems(string $path, string $directory): void
    {
        foreach ([new PathContainment(windows: false), new PathContainment(windows: true)] as $paths) {
            self::assertFalse($paths->isUnder($path, $directory));
            self::assertNull($paths->relativeTo($path, $directory));
        }
    }

    public function test_a_part_written_with_slashes_occurs_in_a_scanned_path_of_either_system(): void
    {
        self::assertTrue(new PathContainment(windows: false)->contains('/app/src/scratch.phel', 'src/scratch.phel'));
        self::assertTrue(new PathContainment(windows: true)->contains('C:\\app\\src\\scratch.phel', 'src/scratch.phel'));
        self::assertTrue(new PathContainment(windows: true)->contains('C:\\app\\Src\\scratch.phel', 'src\\scratch.phel'));
        self::assertFalse(new PathContainment(windows: true)->contains('C:\\app\\src\\main.phel', 'src/scratch.phel'));
        self::assertFalse(new PathContainment(windows: false)->contains('/app/src\\scratch.phel', 'src/scratch.phel'));
    }

    public function test_windows_gives_one_comparable_spelling_to_a_path_however_it_is_written(): void
    {
        $paths = new PathContainment(windows: true);

        self::assertSame('c:/repo/build/out/', $paths->comparable('C:\\repo/Build\\out\\'));
        self::assertSame('c:/repo/x', $paths->comparable('\\\\?\\C:\\repo\\x'));
    }

    public function test_posix_compares_a_path_as_written(): void
    {
        self::assertSame('/Repo/a\\b.phel', new PathContainment(windows: false)->comparable('/Repo/a\\b.phel'));
    }
}
