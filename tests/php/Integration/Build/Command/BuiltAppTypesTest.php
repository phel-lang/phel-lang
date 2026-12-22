<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use Phel\Shared\SourceMap\BuiltFilePreamble;
use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function getenv;
use function mkdir;
use function preg_replace;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function touch;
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

    public function test_a_file_from_another_version_is_built_anew(): void
    {
        file_put_contents($this->directory . '/src/main.phel', '(ns app.main) (println "built")');
        $phel = dirname(__DIR__, 5) . '/bin/phel';
        self::assertSame(0, $this->php($phel, 'build')->exitCode);

        $files = [$this->directory . '/out/app/main.php', $this->directory . '/out/phel/core.php'];
        foreach ($files as $file) {
            $time = (int) filemtime($file);
            $old = '<?php declare(strict_types=1); // Built with Phel v1.0.0';
            file_put_contents($file, preg_replace('/\A[^\n]*/', $old, (string) file_get_contents($file)));
            touch($file, $time);
        }

        self::assertSame(0, $this->php($phel, 'build')->exitCode);
        foreach ($files as $file) {
            self::assertTrue(BuiltFilePreamble::isCurrent((string) file_get_contents($file)), $file);
        }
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
