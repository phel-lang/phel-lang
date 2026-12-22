<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Cache;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\SharedCompiledLibrary;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function basename;
use function bin2hex;
use function copy;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function sprintf;
use function str_starts_with;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;

use const PHP_BINARY;

/**
 * What the cache holds is right for the sources or not used, however it got
 * there: a CI cache that was put back in part, another branch, two processes
 * at the same time.
 */
final class AnyCacheStateTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-cache-state-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app/page', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([]);\n");
        // Each file notes that it was compiled. All but `lib` and `other` hold a
        // macro of another file.
        $this->writeLib('v1');
        $this->write('other', '(def other :other)');
        $this->write('page', '(load "page/part") (defn text [] (str (part-version) " " (part-text)))', requires: 'app.lib');
        $this->write('page/part', '(defmacro part-version [] (str "part-" (app.lib/version))) (defn part-text [] (app.lib/version))');
        $this->write('main', '(println (app.page/text) app.other/other)', requires: 'app.page', alsoRequires: 'app.other');
        SharedCompiledLibrary::copyTo($this->directory . '/.phel/cache');
    }

    protected function tearDown(): void
    {
        SharedCompiledLibrary::keepFrom($this->directory . '/.phel/cache');
        $this->removeDir($this->directory);
    }

    public function test_older_files_in_the_cache_do_not_come_back(): void
    {
        $this->assertRuns('v1');
        $older = $this->compiledFiles('v1');
        $this->writeLib('v2');
        $this->assertRuns('v2');
        $newer = $this->compiledFiles('v2');
        self::assertCount(5, $newer);

        foreach ($older as $name => $file) {
            $this->restore($newer);
            $this->restore([$name => $file]);
            $this->assertRuns('v2', $name . ' is older than the rest');
        }

        $this->restore($older);
        $this->assertRuns('v2', 'all are older');

        $this->restore($older);
        unlink($this->directory . '/.phel/cache/compiled/' . array_key_first($older));
        $this->assertRuns('v2', 'one is gone, and the rest is older');
    }

    public function test_only_what_depends_on_a_change_is_compiled(): void
    {
        $this->assertRuns('v1');
        self::assertSame(['lib', 'main', 'other', 'page', 'page/part'], $this->compiledSinceLastTime());

        $this->assertRuns('v1');
        self::assertSame([], $this->compiledSinceLastTime());

        $this->writeLib('v2');
        $this->assertRuns('v2');
        self::assertSame(['lib', 'main', 'page', 'page/part'], $this->compiledSinceLastTime());

        $this->write('other', '(def other :other) ; changed');
        $this->assertRuns('v2');
        self::assertSame(['main', 'other'], $this->compiledSinceLastTime());
    }

    /**
     * The primary file has the macros of its parts in its code.
     */
    public function test_a_change_in_a_loaded_file_reaches_the_one_that_loads_it(): void
    {
        $this->assertRuns('v1');

        $this->write('page/part', '(defmacro part-version [] "part-v2") (defn part-text [] "v2")');
        $this->assertRuns('v2');
        $this->compiledSinceLastTime();

        $this->assertRuns('v2');
        self::assertSame([], $this->compiledSinceLastTime());
    }

    public function test_a_namespace_that_moved_to_another_file_counts(): void
    {
        $this->assertRuns('v1');

        unlink($this->directory . '/src/app/lib.phel');
        mkdir($this->directory . '/src/app/util');
        $this->write('util/lib', '(defmacro version [] "v2")', namespace: 'app.lib');
        $this->assertRuns('v2');
    }

    /**
     * The compiler finds a loaded namespace by its full name, required or not.
     */
    public function test_a_macro_that_is_used_without_a_require_is_followed(): void
    {
        $this->write('page', '(load "page/part") (defn text [] (str (part-version) " " (part-text)))');
        foreach (['v1', 'v2'] as $version) {
            $this->writeLib($version);
            foreach (['compiled', 'from the cache'] as $run) {
                $output = $this->phel(['repl'], "(require 'app.lib)\n(require 'app.page)\n(println (app.page/text))\n");
                self::assertStringContainsString(sprintf('part-%s %s', $version, $version), $output, $run);
            }

            self::assertSame(['lib', 'page', 'page/part'], $this->compiledSinceLastTime(), 'each once');
        }
    }

    public function test_a_changed_reader_tag_reaches_the_files_that_use_it(): void
    {
        $this->write('page/part', '(defmacro part-version [] (str "part-" #app/version 0)) (defn part-text [] #app/version 0)');
        foreach (['v1', 'v2', 'v1'] as $version) {
            file_put_contents($this->directory . '/src/data-readers.phel', sprintf('(ns data-readers (:require phel.reader :refer [register-tag])) (register-tag "app/version" (fn [_] "%s"))', $version));
            $this->assertRuns($version);
        }

        $this->compiledSinceLastTime();
        $this->assertRuns('v1');
        self::assertSame([], $this->compiledSinceLastTime());
    }

    /**
     * `load-file` leaves no trace of the file that the macro is in.
     */
    public function test_a_macro_that_load_file_has_read_is_followed(): void
    {
        $this->write('main', '(load-file "helpers.phel") (println (helpers/version))');
        foreach (['v1', 'v2'] as $version) {
            file_put_contents($this->directory . '/helpers.phel', sprintf('(ns helpers) (defmacro version [] "%s")', $version));
            self::assertSame($version . "\n", $this->phel(['run', 'app.main']));
        }
    }

    public function test_the_setting_for_pre_conditions_counts(): void
    {
        $this->write('main', '(defn half [x] {:pre [(even? x)]} :called) (println (try (half 3) (catch \\Throwable e :failed)))');
        foreach (['true' => ':failed', 'false' => ':called'] as $enabled => $result) {
            file_put_contents($this->directory . '/phel-config.php', sprintf("<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withEnableAsserts(%s);\n", $enabled));
            self::assertSame($result . "\n", $this->phel(['run', 'app.main']));
        }
    }

    public function test_a_macro_that_was_typed_at_the_prompt_stays_there(): void
    {
        $this->writeLib('v1');

        $output = $this->phel(['repl'], "(require 'app.lib)\n(in-ns app.lib)\n(defmacro version [] \"typed\")\n(in-ns user)\n(require 'app.page)\n(println (app.page/text))\n");
        self::assertStringContainsString('part-typed typed', $output);

        $this->assertRuns('v1');
    }

    public function test_processes_that_fill_the_cache_at_the_same_time_leave_all_of_it(): void
    {
        $command = [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', 'run', 'app.main'];
        $processes = [];
        for ($i = 0; $i < 3; ++$i) {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->directory, Subprocess::ownStateEnvironment());
            self::assertIsResource($process);
            $processes[] = [$process, $pipes[1]];
        }

        foreach ($processes as [$process, $output]) {
            self::assertSame("part-v1 v1 :other\n", stream_get_contents($output));
            fclose($output);
            proc_close($process);
        }

        $this->compiledSinceLastTime();
        $this->assertRuns('v1');
        self::assertSame([], $this->compiledSinceLastTime());
    }

    private function writeLib(string $version): void
    {
        $this->write('lib', sprintf('(defmacro version [] "%s")', $version));
    }

    private function write(string $name, string $code, string $requires = '', string $alsoRequires = '', ?string $namespace = null): void
    {
        $isPart = str_starts_with($name, 'page/');
        $namespace ??= $isPart ? 'app.page' : 'app.' . $name;
        $required = '';
        foreach ([$requires, $alsoRequires] as $other) {
            $required .= $other === '' ? '' : sprintf(' (:require %s)', $other);
        }

        file_put_contents($this->directory . '/src/app/' . $name . '.phel', sprintf(
            '(%s %s%s) (defmacro compiled [] (php/file_put_contents "compiled.txt" "%s\n" php/FILE_APPEND) nil) (compiled) %s',
            $isPart ? 'in-ns' : 'ns',
            $namespace,
            $required,
            $name,
            $code,
        ));
    }

    private function assertRuns(string $version, string $state = ''): void
    {
        self::assertSame(sprintf("part-%s %s :other\n", $version, $version), $this->phel(['run', 'app.main']), $state);
    }

    /**
     * @param list<string> $arguments
     */
    private function phel(array $arguments, ?string $input = null): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', ...$arguments],
            $this->directory,
            stdin: $input,
            env: Subprocess::ownStateEnvironment(),
        );

        return $result->stdout . $result->stderr;
    }

    /**
     * @return list<string>
     */
    private function compiledSinceLastTime(): array
    {
        $file = $this->directory . '/compiled.txt';
        $names = array_filter(explode("\n", (string) @file_get_contents($file)));
        file_put_contents($file, '');
        sort($names);

        return $names;
    }

    /**
     * @return array<string, string> copies of the compiled files of the project, by name
     */
    private function compiledFiles(string $state): array
    {
        mkdir($this->directory . '/' . $state);
        $copies = [];
        foreach ((array) glob($this->directory . '/.phel/cache/compiled/app.*.php') as $file) {
            $name = basename((string) $file);
            $copies[$name] = $this->directory . '/' . $state . '/' . $name;
            copy((string) $file, $copies[$name]);
        }

        return $copies;
    }

    /**
     * @param array<string, string> $files
     */
    private function restore(array $files): void
    {
        foreach ($files as $name => $file) {
            copy($file, $this->directory . '/.phel/cache/compiled/' . $name);
        }
    }
}
