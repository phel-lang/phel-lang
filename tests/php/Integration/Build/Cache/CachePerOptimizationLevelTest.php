<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Cache;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function mkdir;
use function random_bytes;
use function sprintf;
use function strlen;
use function sys_get_temp_dir;

use const PHP_BINARY;

final class CachePerOptimizationLevelTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-levels-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app/main', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
        $this->writeVersion('v1');
        file_put_contents($this->directory . '/src/app/part.phel', '(ns app.part (:require app.lib :as l)) (defn text [] (l/version))');
        file_put_contents($this->directory . '/src/app/main.phel', '(ns app.main (:require app.part :as p)) (load "main/loaded") (println (p/text) (loaded))');
        file_put_contents($this->directory . '/src/app/main/loaded.phel', '(in-ns app.main) (defn loaded [] :loaded)');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_commands_at_two_levels_do_not_compile_each_others_files_again(): void
    {
        foreach (['2', '0', '2', '0'] as $level) {
            self::assertSame("v1 :loaded\n", $this->runMain($level));
        }

        self::assertSame(2, $this->compiledTimes(), 'once for each level');
    }

    /**
     * Each level keeps a graph of its own. The macro is part of the code of a
     * file whose own source did not change.
     */
    public function test_a_change_reaches_the_files_that_depend_on_it_at_both_levels(): void
    {
        foreach (['v1', 'v2', 'v1'] as $version) {
            $this->writeVersion($version);
            self::assertSame($version . " :loaded\n", $this->runMain('2'));
            self::assertSame($version . " :loaded\n", $this->runMain('0'));
        }
    }

    /**
     * The parts of a namespace come from the cache of the level of the build,
     * which `-O` can set to another one than the config.
     */
    public function test_a_build_at_another_level_than_the_config_finds_the_loaded_files(): void
    {
        foreach (['first', 'from the cache'] as $build) {
            $result = $this->phel('0', 'build', '-O2');
            self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
            self::assertFileExists($this->directory . '/out/app/main/loaded.php', $build);
            self::assertFileExists($this->directory . '/out/phel/core/atoms.php', $build);
            $this->removeDir($this->directory . '/out');
        }
    }

    private function writeVersion(string $version): void
    {
        file_put_contents($this->directory . '/src/app/lib.phel', sprintf('(ns app.lib) (defmacro version [] (php/file_put_contents "compiled.txt" "x" php/FILE_APPEND) "%s")', $version));
    }

    private function compiledTimes(): int
    {
        return strlen((string) file_get_contents($this->directory . '/compiled.txt'));
    }

    private function runMain(string $level): string
    {
        $result = $this->phel($level, 'run', 'app.main');

        return $result->stdout . $result->stderr;
    }

    private function phel(string $level, string ...$arguments): Subprocess
    {
        // A cache of its own, since the tests share one otherwise.
        $environment = array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']);

        return Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', ...$arguments],
            $this->directory,
            env: [...$environment, 'PHEL_OPTIMIZATION_LEVEL' => $level],
        );
    }
}
