<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Run;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function hrtime;
use function mkdir;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function sprintf;
use function str_contains;
use function strlen;
use function sys_get_temp_dir;
use function usleep;

use const PHP_BINARY;

/**
 * A server ends with a signal: Ctrl+C, `docker stop` or a supervisor. PHP then
 * runs no shutdown function, which is where the index of the cache is written.
 */
final class StoppedProgramCacheTest extends TestCase
{
    use RemoveDirTrait;

    private const int TIMEOUT_SECONDS = 60;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-stopped-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([]);\n");
        // Its own source stays the same, but the macro is part of its code.
        $this->write('page', '(ns app.page (:require app.lib :as l)) (defn text [] (l/version))');
        $this->write('main', '(ns app.main (:require app.page :as p)) (println "ready" (p/text)) (when (= "1" (php/getenv "KEEP_RUNNING")) (php/sleep 300))');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_the_next_run_uses_the_source_and_not_what_the_stopped_one_compiled(): void
    {
        $this->writeLib('v1');
        self::assertSame("ready v1\n", Subprocess::run($this->command(), $this->directory, env: $this->environment())->stdout);

        $this->writeLib('v2');
        $this->runUntilReadyAndStop('ready v2');

        $this->writeLib('v1');
        self::assertSame("ready v1\n", Subprocess::run($this->command(), $this->directory, env: $this->environment())->stdout);
        self::assertSame("ready v1\n", Subprocess::run($this->command(), $this->directory, env: $this->environment())->stdout);
    }

    public function test_what_a_stopped_program_compiled_is_not_compiled_again(): void
    {
        $this->writeLib('v1');

        $this->runUntilReadyAndStop('ready v1');
        $this->runUntilReadyAndStop('ready v1');
        self::assertSame("ready v1\n", Subprocess::run($this->command(), $this->directory, env: $this->environment())->stdout);

        self::assertSame(1, strlen((string) file_get_contents($this->directory . '/compiled.txt')), 'how often the page was compiled');
    }

    private function writeLib(string $version): void
    {
        $this->write('lib', sprintf('(ns app.lib) (defmacro version [] (php/file_put_contents "compiled.txt" "x" php/FILE_APPEND) "%s")', $version));
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->directory . '/src/' . $name . '.phel', $code);
    }

    private function runUntilReadyAndStop(string $ready): void
    {
        $output = $this->directory . '/output.txt';
        $process = proc_open(
            $this->command(),
            [['pipe', 'r'], ['file', $output, 'w'], ['file', $output, 'a']],
            $pipes,
            $this->directory,
            [...$this->environment(), 'KEEP_RUNNING' => '1'],
        );
        self::assertIsResource($process);
        try {
            $deadline = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;
            while (!str_contains((string) file_get_contents($output), $ready)) {
                self::assertLessThan($deadline, hrtime(true), 'The program printed: ' . file_get_contents($output));
                usleep(20_000);
            }
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    /**
     * @return list<string>
     */
    private function command(): array
    {
        return [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', 'run', 'src/main.phel'];
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        // A cache of its own, since the tests share one otherwise.
        return array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']);
    }
}
