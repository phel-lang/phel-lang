<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Infrastructure\Process;

use Phel\Mcp\Infrastructure\Process\StaleTempFiles;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_put_contents;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function time;
use function touch;
use function unlink;

final class StaleTempFilesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phel-stale-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (['phel-mcp-request-old', 'phel-mcp-result-new', 'phel-mcp-junit-old', 'phel-mcp-out-old', 'other-old'] as $name) {
            @unlink($this->dir . '/' . $name);
        }

        rmdir($this->dir);
    }

    public function test_it_removes_only_old_files_with_the_server_prefixes(): void
    {
        foreach (['phel-mcp-request-old', 'phel-mcp-junit-old', 'phel-mcp-out-old', 'other-old'] as $name) {
            file_put_contents($this->dir . '/' . $name, '{}');
            touch($this->dir . '/' . $name, time() - 7200);
        }

        file_put_contents($this->dir . '/phel-mcp-result-new', '{}');

        self::assertSame(3, StaleTempFiles::remove(3600, $this->dir));
        self::assertFalse(is_file($this->dir . '/phel-mcp-out-old'));
        self::assertFalse(is_file($this->dir . '/phel-mcp-request-old'));
        self::assertFalse(is_file($this->dir . '/phel-mcp-junit-old'));
        self::assertTrue(is_file($this->dir . '/phel-mcp-result-new'), 'a running server may still use a recent file');
        self::assertTrue(is_file($this->dir . '/other-old'));
    }
}
