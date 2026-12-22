<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Run;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function substr_count;
use function sys_get_temp_dir;

use const PHP_BINARY;

final class RunEachFileOnceTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-once-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/my-app', 0o700, true);
        mkdir($this->directory . '/scripts', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([]);\n");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_a_required_file_that_defines_nothing_runs_once(): void
    {
        file_put_contents($this->directory . '/src/my-app/server.phel', '(ns my-app.server) (println "serving")');
        file_put_contents($this->directory . '/src/my-app/main.phel', '(ns my-app.main (:require my-app.server)) (println "main")');

        self::assertSame("serving\nmain\n", $this->phel('src/my-app/main.phel'), 'compiled');
        self::assertSame("serving\nmain\n", $this->phel('src/my-app/main.phel'), 'from the cache');
    }

    /**
     * Only the `ns` form of the script finds the helper, and the code in the
     * cache has no such step.
     */
    public function test_a_script_finds_its_helper_on_each_run(): void
    {
        file_put_contents($this->directory . '/scripts/tool.phel', '(ns tools.tool (:require tools.helper :as h)) (println (h/text))');
        file_put_contents($this->directory . '/scripts/helper.phel', '(ns tools.helper) (defn text [] "helped")');

        self::assertSame("helped\n", $this->phel('scripts/tool.phel'), 'compiled');
        self::assertSame("helped\n", $this->phel('scripts/tool.phel'), 'from the cache');

        unlink($this->directory . '/scripts/helper.phel');
        self::assertStringContainsString("Cannot find namespace 'tools.helper'", $this->phel('scripts/tool.phel'));
    }

    /**
     * The first run compiles every file, and no later one does: not for a file
     * without definitions, a part of a namespace, a Clojure name that stands
     * for one of Phel or one that is a namespace of the project.
     */
    public function test_a_second_run_compiles_nothing(): void
    {
        mkdir($this->directory . '/src/my-app/main');
        $compiled = '(defmacro compiled [] (php/file_put_contents "compiled.txt" "x" php/FILE_APPEND) nil) (compiled)';
        file_put_contents($this->directory . '/src/my-app/empty.phel', '(ns my-app.empty)');
        mkdir($this->directory . '/src/clojure');
        file_put_contents($this->directory . '/src/clojure/of-this-project.phel', '(ns clojure.of-this-project)');
        file_put_contents($this->directory . '/src/my-app/main.phel', '(ns my-app.main (:require my-app.empty) (:require clojure.string :as str) (:require clojure.of-this-project)) (load "main/part") (println (str/upper-case (part)))' . $compiled);
        file_put_contents($this->directory . '/src/my-app/main/part.phel', '(in-ns my-app.main) (defn part [] "part")' . $compiled);

        self::assertSame("PART\n", $this->phel('src/my-app/main.phel'));
        self::assertSame('xx', file_get_contents($this->directory . '/compiled.txt'));
        self::assertSame("PART\n", $this->phel('src/my-app/main.phel'));
        self::assertSame('xx', file_get_contents($this->directory . '/compiled.txt'));
    }

    /**
     * A file that is compiled later still finds the definitions.
     */
    public function test_a_definition_inside_another_form_comes_from_the_cache(): void
    {
        $compiled = '(defmacro compiled [] (php/file_put_contents "compiled.txt" "x" php/FILE_APPEND) nil) (compiled)';
        file_put_contents($this->directory . '/src/my-app/defs.phel', '(ns my-app.defs) (let [v (def in-let 1)] v) [(def in-vector 2)] (if (defonce once 3) 1 2)' . $compiled);
        foreach (['first', 'second'] as $text) {
            file_put_contents($this->directory . '/src/my-app/main.phel', '(ns my-app.main (:require my-app.defs :as d)) (println d/in-let d/in-vector d/once "' . $text . '")');

            self::assertSame("1 2 3 {$text}\n", $this->phel('src/my-app/main.phel'));
            self::assertSame('x', file_get_contents($this->directory . '/compiled.txt'));
        }
    }

    #[DataProvider('provideNames')]
    public function test_the_named_file_runs_when_another_one_has_its_namespace(string $name, string $expected): void
    {
        file_put_contents($this->directory . '/src/my-app/tool.phel', '(ns my-app.tool (:require my-app.dep :as d)) (println "src" (d/text))');
        file_put_contents($this->directory . '/src/my-app/dep.phel', '(ns my-app.dep) (println "dep") (defn text [] "one")');
        file_put_contents($this->directory . '/scripts/tool.phel', '(ns my-app.tool (:require my-app.helper :as h)) (println "scripts" (h/text))');
        file_put_contents($this->directory . '/scripts/helper.phel', '(ns my-app.helper) (defn text [] "two")');
        file_put_contents($this->directory . '/src/my-app/broken.phel', '(ns my-app.broken (:require my-app.not-there))');
        file_put_contents($this->directory . '/scripts/broken.phel', '(ns my-app.broken) (println "scripts")');
        mkdir($this->directory . '/src/my-app/split');
        file_put_contents($this->directory . '/src/my-app/split.phel', '(ns my-app.split (:require phel.string :as s)) (def text "split") (load "split/part")');
        file_put_contents($this->directory . '/src/my-app/split/part.phel', '(in-ns my-app.split) (println "part of" (s/upper-case text))');

        self::assertSame($expected, $this->phel($name), 'the first run');
        self::assertSame($expected, $this->phel($name), 'the second run');
    }

    public function test_the_repl_loads_a_required_file_once(): void
    {
        file_put_contents($this->directory . '/src/my-app/server.phel', '(ns my-app.server) (println "serving")');

        $output = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', 'repl'],
            $this->directory,
            stdin: "(require 'my-app.server)\n(require 'my-app.server)\n",
            env: Subprocess::ownStateEnvironment(),
        )->stdout;

        self::assertSame(1, substr_count($output, 'serving'), $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideNames(): iterable
    {
        yield 'a script outside the source directories' => ['scripts/tool.phel', "scripts two\n"];
        yield 'a script with the namespace of a file that cannot run' => ['scripts/broken.phel', "scripts\n"];
        yield 'a part, which runs with its namespace' => ['src/my-app/split/part.phel', "part of SPLIT\n"];
        yield 'a file in the source directories' => ['src/my-app/tool.phel', "dep\nsrc one\n"];
        yield 'the namespace' => ['my-app.tool', "dep\nsrc one\n"];
    }

    private function phel(string $name): string
    {
        return Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', 'run', $name],
            $this->directory,
            env: Subprocess::ownStateEnvironment(),
        )->stdout;
    }
}
