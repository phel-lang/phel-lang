<?php

declare(strict_types=1);

namespace PhelTest\Unit\Formatter\Domain;

use Phel\Formatter\Domain\ExcludePatterns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExcludePatternsTest extends TestCase
{
    public static function provideWindowsPathsUnderAnExcludedTree(): iterable
    {
        yield 'native relative path' => ['src\\gen\\table_data.phel', 'src/gen/*'];
        yield 'mixed absolute path' => ['C:\\proj/src/gen/table_data.phel', 'src/gen/*'];
        yield 'native absolute path' => ['C:\\proj\\src\\gen\\table_data.phel', 'src/gen/*'];
        yield 'other letter case of the working directory' => ['c:\\Proj\\src\\gen\\table_data.phel', 'src/gen/*'];
        yield 'pattern written with backslashes' => ['C:\\proj\\src\\gen\\table_data.phel', 'src\\gen\\*'];
        yield 'pattern with backslashes, path with slashes' => ['src/gen/table_data.phel', 'src\\gen\\*'];
    }

    #[DataProvider('provideWindowsPathsUnderAnExcludedTree')]
    public function test_on_windows_a_pattern_matches_whatever_separators_the_path_uses(string $path, string $pattern): void
    {
        $patterns = new ExcludePatterns([$pattern], 'C:\\proj', windows: true);

        self::assertTrue($patterns->matches($path));
    }

    public function test_on_windows_a_path_outside_the_pattern_is_kept(): void
    {
        $patterns = new ExcludePatterns(['src/gen/*'], 'C:\\proj', windows: true);

        self::assertFalse($patterns->matches('C:\\proj\\src\\app\\core.phel'));
    }

    public function test_on_posix_an_absolute_path_matches_a_pattern_relative_to_the_working_directory(): void
    {
        $patterns = new ExcludePatterns(['src/gen/*'], '/proj/', windows: false);

        self::assertTrue($patterns->matches('/proj/src/gen/table_data.phel'));
        self::assertFalse($patterns->matches('/other/src/gen/table_data.phel'));
    }

    public function test_a_path_found_from_the_current_directory_matches_a_relative_pattern(): void
    {
        self::assertTrue(new ExcludePatterns(['src/gen/*'], '/proj', windows: false)->matches('./src/gen/x.phel'));
        self::assertTrue(new ExcludePatterns(['src/gen/*'], '/proj', windows: false)->matches('././src/gen/x.phel'));
        self::assertTrue(new ExcludePatterns(['src/gen/*'], 'C:\\proj', windows: true)->matches('.\\src\\gen\\x.phel'));
        self::assertFalse(new ExcludePatterns(['src/gen/*'], '/proj', windows: false)->matches('.\\src\\gen\\x.phel'));
        self::assertFalse(new ExcludePatterns(['src/gen/*'], '/proj', windows: false)->matches('./src/app/x.phel'));
    }

    public function test_on_posix_a_backslash_is_a_file_name_character(): void
    {
        $patterns = new ExcludePatterns(['src/gen/*'], '/proj', windows: false);

        self::assertFalse($patterns->matches('src\\gen\\table_data.phel'));
        self::assertFalse($patterns->matches('/proj\\src/gen/table_data.phel'));
        self::assertTrue(new ExcludePatterns(['src\\gen\\*'], '/proj', windows: false)->matches('/proj/src\\gen\\x.phel'));
    }
}
