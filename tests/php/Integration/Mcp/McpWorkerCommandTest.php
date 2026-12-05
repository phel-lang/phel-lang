<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

final class McpWorkerCommandTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function test_the_worker_sets_its_own_time_limit_whatever_its_paths_contain(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel mcp worker ' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $request = $this->dir . DIRECTORY_SEPARATOR . 'a request.json';
        $result = $this->dir . DIRECTORY_SEPARATOR . 'a result.json';
        file_put_contents($request, json_encode([
            'task' => 'eval',
            'arguments' => ['code' => '(php/ini_get "max_execution_time")'],
            'timeLimitSeconds' => 17,
        ], JSON_THROW_ON_ERROR));

        $run = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 4) . '/bin/phel', '_mcp-worker', $request, $result],
            dirname(__DIR__, 4),
            '',
        );

        self::assertSame(0, $run->exitCode, $run->stderr);
        self::assertSame(
            ['success' => true, 'value' => '"17"', 'output' => ''],
            json_decode((string) file_get_contents($result), true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
