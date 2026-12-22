<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_put_contents;
use function getenv;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function var_export;

use const PHP_BINARY;

final class BuiltAppTypesTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-types-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o700, true);
        mkdir($this->directory . '/vendor');
        file_put_contents($this->directory . '/vendor/autoload.php', sprintf('<?php return require %s;', var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true)));
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_php_converts_types_in_a_built_app_as_in_phel_run(): void
    {
        file_put_contents($this->directory . '/src/main.phel', "(ns app.main) (println (php/str_repeat 5 3) (php/strlen 'four))");
        $phel = dirname(__DIR__, 5) . '/bin/phel';

        $run = $this->php($phel, 'run', 'src/main.phel');
        self::assertSame("555 4\n", $run->stdout . $run->stderr);

        self::assertSame(0, $this->php($phel, 'build')->exitCode);
        $built = $this->php('out/index.php');
        self::assertSame("555 4\n", $built->stdout . $built->stderr);
    }

    private function php(string ...$arguments): Subprocess
    {
        return Subprocess::run(
            [PHP_BINARY, ...$arguments],
            $this->directory,
            env: array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']),
        );
    }
}
