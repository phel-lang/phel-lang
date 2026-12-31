<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\SharedCompiledLibrary;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function chmod;
use function dirname;
use function file_put_contents;
use function is_dir;
use function is_readable;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;
use function var_export;

use const PHP_BINARY;

/**
 * A program that requires a namespace which is not there, or whose file cannot
 * be read, does not run and is not built. The error names the place to fix.
 */
final class IncompleteProgramTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-incomplete-' . bin2hex(random_bytes(6));
        $this->write('vendor/autoload.php', sprintf('<?php return require %s;', var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true)));
        $this->configure("->withMainPhelNamespace('app.main')");
        $this->write('src/app/main.phel', '(ns app.main (:require app.mid)) (println "runs")');
        $this->write('src/app/mid.phel', '(ns app.mid (:require app.lib))');
        SharedCompiledLibrary::copyTo($this->directory . '/.phel/cache');
    }

    protected function tearDown(): void
    {
        SharedCompiledLibrary::keepFrom($this->directory . '/.phel/cache');
        $this->removeDir($this->directory);
    }

    #[DataProvider('provideErrors')]
    public function test_every_command_names_the_place_to_fix(?string $lib, string $error, string $place): void
    {
        if ($lib !== null) {
            $this->write('src/app/lib.phel', $lib);
        }

        $this->write('tests/a.phel', '(ns tests.a (:require phel.test) (:require app.mid))');

        foreach ([['run', 'app.main'], ['test'], ['eval', "(require 'app.mid)"], ['build']] as $arguments) {
            $result = $this->phel(...$arguments);
            $output = $result->stdout . $result->stderr;

            self::assertNotSame(0, $result->exitCode, $arguments[0] . $output);
            self::assertStringContainsString($error, $output, $arguments[0]);
            self::assertStringContainsString($place, $output, $arguments[0]);
        }

        self::assertDirectoryDoesNotExist($this->directory . '/out', 'nothing was built');
    }

    /**
     * @return iterable<string, array{?string, string, string}>
     */
    public static function provideErrors(): iterable
    {
        yield 'no file' => [null, "[PHEL014] Cannot find namespace 'app.lib' required by 'app.mid'", 'src/app/mid.phel:1'];
        yield 'a parenthesis is missing' => ['(ns app.lib', '[PHEL100] Unterminated list', 'src/app/lib.phel:1'];
        yield 'no ns form' => ['(println 1)', 'src/app/lib.phel', 'Make (ns ...) '];
    }

    public function test_a_build_does_not_ask_for_what_the_app_does_not_need(): void
    {
        $this->write('src/app/lib.phel', '(ns app.lib)');
        $this->write('src/app/optional.phel', '(ns app.optional (:require acme.redis))');
        self::assertSame(0, $this->phel('build')->exitCode);
        self::assertSame("runs\n", Subprocess::run([PHP_BINARY, 'out/index.php'], $this->directory)->stdout);

        $this->configure("->withMainPhelNamespace('app.main')->withIgnoreWhenBuilding(['src/app/lib.phel'])");
        self::assertSame(0, $this->phel('build')->exitCode, 'left out on purpose');

        unlink($this->directory . '/src/app/lib.phel');
        $this->configure('');
        self::assertSame(0, $this->phel('build')->exitCode, 'no main namespace');
    }

    public function test_a_directory_that_cannot_be_read_stops_a_build_and_keeps_the_last_one(): void
    {
        $this->write('src/app/lib.phel', '(ns app.lib)');
        $this->write('src/app/deep/extra.phel', '(ns app.deep.extra)');
        self::assertSame(0, $this->phel('build')->exitCode);
        self::assertFileExists($this->directory . '/out/app/deep/extra.php');

        $locked = $this->directory . '/src/app/deep';
        chmod($locked, 0);
        try {
            if (is_readable($locked)) {
                self::markTestSkipped('chmod has no effect (running as root or on Windows)');
            }

            $build = $this->phel('build');
            $run = $this->phel('run', 'app.main');
        } finally {
            chmod($locked, 0o700);
        }

        self::assertSame(1, $build->exitCode);
        self::assertStringContainsString('Cannot read directory: ', $build->stdout . $build->stderr);
        self::assertFileExists($this->directory . '/out/app/deep/extra.php');
        self::assertSame("runs\n", $run->stdout, 'a run needs only what it requires');
    }

    public function test_tests_that_cannot_be_read_fail_the_run(): void
    {
        $this->write('src/app/lib.phel', '(ns app.lib)');
        $this->write('tests/deep/b.phel', '(ns tests.deep.b (:require phel.test :refer [deftest is])) (deftest b (is true))');
        $locked = $this->directory . '/tests/deep';
        chmod($locked, 0);
        try {
            if (is_readable($locked)) {
                self::markTestSkipped('chmod has no effect (running as root or on Windows)');
            }

            $result = $this->phel('test');
        } finally {
            chmod($locked, 0o700);
        }

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Cannot read directory: ', $result->stdout . $result->stderr);
        self::assertStringContainsString('Total: 1', $this->phel('test')->stdout);

        chmod($locked . '/b.phel', 0);
        self::assertSame(1, $this->phel('test')->exitCode);
        chmod($locked . '/b.phel', 0o600);
        self::assertStringContainsString('Total: 1', $this->phel('test')->stdout, 'the index knows that the file can be read again');
    }

    public function test_a_script_names_the_broken_file_beside_it(): void
    {
        $this->write('tool.phel', '(ns tool (:require helper)) (println 1)');
        $this->write('helper.phel', '(ns helper');

        foreach ([['run', 'tool.phel'], ['run', 'helper.phel'], ['eval', "(require 'helper)"]] as $arguments) {
            $result = $this->phel(...$arguments);
            $output = $result->stdout . $result->stderr;

            self::assertNotSame(0, $result->exitCode, $output);
            self::assertStringContainsString('[PHEL100] Unterminated list', $output);
            self::assertStringContainsString('helper.phel:1', $output);
        }
    }

    private function configure(string $options): void
    {
        $this->write('phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs(['tests'])" . $options . ";\n");
    }

    private function write(string $file, string $content): void
    {
        $path = $this->directory . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o700, true);
        }

        file_put_contents($path, $content . "\n");
    }

    private function phel(string ...$arguments): Subprocess
    {
        return Subprocess::run([PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', ...$arguments], $this->directory);
    }
}
