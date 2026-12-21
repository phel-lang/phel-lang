<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Performance;

use Phel\Shared\Performance\ScriptPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function basename;
use function chdir;
use function getcwd;

final class ScriptPathTest extends TestCase
{
    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        chdir(__DIR__ . '/../../../../..');
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function arguments(): iterable
    {
        yield 'absolute path' => [__FILE__, true];
        yield 'file with an extension' => ['composer.json', true];
        yield 'file without one, by path' => ['./bin/phel', true];
        yield 'file without one, by name' => ['LICENSE', false];
        yield 'missing file' => ['./' . basename(__FILE__), false];
        yield 'directory' => ['./src', false];
        yield 'command' => ['test', false];
        yield 'nothing' => ['', false];
    }

    #[DataProvider('arguments')]
    public function test_only_an_existing_file_with_a_dot_or_slash_is_a_script(string $argument, bool $expected): void
    {
        self::assertSame($expected, ScriptPath::matches($argument));
    }
}
