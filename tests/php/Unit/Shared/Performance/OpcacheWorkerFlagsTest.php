<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Performance;

use Phel\Shared\Performance\OpcacheWorkerFlags;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_replace;

use const PHP_BINARY;

final class OpcacheWorkerFlagsTest extends TestCase
{
    public function test_returns_enable_cli_and_file_cache_flags_when_opcache_is_loaded(): void
    {
        $flags = OpcacheWorkerFlags::forFileCache(true, '/var/phel/opcache-workers');

        self::assertSame(
            [
                '-d', 'opcache.enable_cli=1',
                '-d', 'opcache.file_cache="/var/phel/opcache-workers"',
                '-d', 'opcache.jit=disable',
            ],
            $flags,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cacheDirectories(): iterable
    {
        yield 'short Windows path' => ['C:\Users\RUNNER~1\AppData\Local\Temp/phel'];
        yield 'Windows path with operators' => ['C:\Program Files (x86)\a & b!\phel'];
        yield 'network path' => ['\\\\server\share\tmp\phel'];
        yield 'variable and quote' => ['/tmp/$HOME/${HOME}/a"b/phel'];
        yield 'POSIX path with operators' => ['/tmp/a~1 (b)/phel'];
    }

    /**
     * PHP parses the value, so a string comparison would not show what a
     * worker gets. `error_log` stands in, since PHP aborts on a file cache
     * that does not exist.
     */
    #[DataProvider('cacheDirectories')]
    public function test_php_reads_the_directory_as_it_is(string $directory): void
    {
        $flag = str_replace('opcache.file_cache', 'error_log', OpcacheWorkerFlags::forFileCache(true, $directory)[3]);

        $result = Subprocess::run([PHP_BINARY, '-n', '-d', $flag, '-r', 'echo ini_get("error_log");']);

        self::assertSame($directory, $result->stdout, $result->stderr);
    }

    public function test_returns_no_flags_when_opcache_extension_is_absent(): void
    {
        self::assertSame([], OpcacheWorkerFlags::forFileCache(false, '/var/phel/opcache-workers'));
    }

    public function test_returns_no_flags_when_cache_dir_is_empty(): void
    {
        // No cache dir means the file_cache path would be empty, which makes
        // PHP abort at startup; degrade to plain workers instead.
        self::assertSame([], OpcacheWorkerFlags::forFileCache(true, ''));
    }
}
