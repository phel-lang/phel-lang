<?php

declare(strict_types=1);

namespace PhelTest\Integration\Console;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function glob;
use function mkdir;
use function random_bytes;
use function realpath;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * A deploy runs `phel cache:warm --clear`, and a failure stops it.
 */
final class CacheWarmTest extends TestCase
{
    use RemoveDirTrait;

    private string $project;

    protected function setUp(): void
    {
        $this->project = realpath(sys_get_temp_dir()) . '/phel-warm-' . bin2hex(random_bytes(6));
        mkdir($this->project . '/src', recursive: true);
        file_put_contents($this->project . '/phel-config.php', "<?php\nreturn new \\Phel\\Config\\PhelConfig();\n");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->project);
    }

    public function test_it_succeeds_with_and_without_a_cache_to_clear(): void
    {
        foreach ([['--clear'], ['--clear'], ['--clear', '--attributes'], []] as $options) {
            $this->phel('cache:warm', ...$options);
            self::assertCount(1, glob($this->project . '/.phel/cache/gacela-class-names-*.php') ?: []);
        }
    }

    public function test_a_clear_leaves_no_cache_behind(): void
    {
        $this->phel('cache:warm');
        $this->phel('cache:clear');

        self::assertSame([], glob($this->project . '/.phel/cache/*') ?: []);
    }

    private function phel(string ...$arguments): void
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 4) . '/bin/phel', ...$arguments],
            $this->project,
            env: ['GACELA_CACHE_DIR' => '', 'PHEL_DIR' => ''] + getenv(),
        );

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
    }
}
