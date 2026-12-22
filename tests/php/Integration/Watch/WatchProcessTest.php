<?php

declare(strict_types=1);

namespace PhelTest\Integration\Watch;

use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function mkdir;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function sprintf;
use function str_contains;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function usleep;

use const PHP_BINARY;
use const PHP_OS_FAMILY;

final class WatchProcessTest extends TestCase
{
    use RemoveDirTrait;

    private const int TIMEOUT_SECONDS = 60;

    private string $directory;

    /** @var resource|null */
    private $process;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows keeps the files of a process it ends locked.');
        }

        $this->directory = sys_get_temp_dir() . '/phel-watch-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withOptimizationLevel(2);\n");
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }

        $this->removeDir($this->directory);
    }

    /**
     * At level 2 `main` would hold the body `add` had when it was compiled.
     */
    public function test_each_save_runs_and_a_failure_is_shown(): void
    {
        $this->save('lib', '(defn add [x] (+ x 10))');
        $this->save('main', '(println "not run at the start")');
        $this->start();

        $this->save('main', '(defn total [] (l/add 1)) (println "first" (total))');
        $output = $this->waitFor('first 11');
        self::assertStringNotContainsString('not run at the start', $output);

        $this->save('main', '(defn total [] (nope 1))');
        $this->waitFor("Cannot resolve symbol 'nope'");

        $this->save('lib', '(defn add [x] (+ x 20)) (println "new lib")');
        $this->waitFor('new lib');
        $this->save('main', '(println "still the old total" (total)) (defn total [] (l/add 2)) (println "then" (total))');
        $this->waitFor('still the old total 21');
        $this->waitFor('then 22');
    }

    /**
     * The `ns` form of `main` loads what is on disk and not in memory yet,
     * also for the new version of `lib`, while the old one is in memory.
     */
    public function test_a_file_waits_for_one_that_waits(): void
    {
        $this->save('lib', '(defn add [x] (+ x 10))');
        $this->start();
        $this->save('main', '(println "main has" (l/add 1))');
        $this->waitFor('main has 11');

        $this->save('broken', '(def value (nope))');
        $this->waitFor("Cannot resolve symbol 'nope'");
        $this->save('lib', '(defn add [x] (+ x b/value))', '(:require app.broken :as b)');
        $this->save('main', '(println "main has now" (l/add 1))');
        $this->save('other', '(println "other is loaded")');
        self::assertStringNotContainsString('main has now', $this->waitFor('other is loaded'));

        $this->save('broken', '(def value 100)');
        $this->waitFor('main has now 101');
    }

    private function printed(): string
    {
        return (string) file_get_contents($this->directory . '/output.txt');
    }

    private function start(): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 4) . '/bin/phel', 'watch', 'src', '--backend=polling', '--poll=50', '--debounce=0', '--no-ansi'],
            [['file', '/dev/null', 'r'], ['file', $this->directory . '/output.txt', 'w'], ['file', $this->directory . '/output.txt', 'a']],
            $pipes,
            $this->directory,
        );
        self::assertIsResource($process);
        $this->process = $process;
        $this->waitFor('Watching src');

        // The watcher takes its first look at the files after that message, and
        // a save before it is no change. So this one is repeated until it is seen.
        $deadline = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;
        for ($i = 0; !str_contains($this->printed(), 'the watcher is ready'); ++$i) {
            self::assertLessThan($deadline, hrtime(true), 'The watcher printed: ' . $this->printed());
            $this->save('ready', sprintf('(println "the watcher is ready" %d)', $i));
            usleep(200_000);
        }
    }

    private function save(string $name, string $code, string $requires = ''): void
    {
        $requires = $name === 'main' ? '(:require app.lib :as l)' : $requires;
        file_put_contents($this->directory . '/src/' . $name . '.phel', sprintf("(ns app.%s %s)\n%s\n", $name, $requires, $code));
    }

    private function waitFor(string $text): string
    {
        $deadline = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;
        do {
            $output = $this->printed();
            if (str_contains($output, $text)) {
                return $output;
            }

            usleep(20_000);
        } while (hrtime(true) < $deadline);

        self::fail(sprintf("The watcher did not print %s in %d seconds. It printed:\n%s", $text, self::TIMEOUT_SECONDS, substr($output, -min(4000, strlen($output)))));
    }
}
