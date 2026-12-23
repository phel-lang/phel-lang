<?php

declare(strict_types=1);

namespace PhelTest\Integration\Console;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_diff_key;
use function array_flip;
use function array_values;
use function basename;
use function bin2hex;
use function chmod;
use function dirname;
use function escapeshellarg;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function mkdir;
use function random_bytes;
use function realpath;
use function scandir;
use function symlink;
use function sys_get_temp_dir;

use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * `phel ./tool.phel` runs a file, which is what a `#!/usr/bin/env phel` line
 * starts, and neither it nor `phel eval` leaves state in a directory that is
 * no project (#4224).
 */
final class ScriptInvocationTest extends TestCase
{
    use RemoveDirTrait;

    private const string SCRIPT = "#!/usr/bin/env phel\n(ns tool)\n(println (apply str (interpose \",\" *argv*)))\n(when (= \"fail\" (first *argv*)) (php/exit 3))\n";

    private string $root;

    private string $work;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/phel-script-' . bin2hex(random_bytes(6));
        $this->work = $this->root . '/work';
        mkdir($this->work, 0755, true);
        mkdir($this->root . '/bin');
        file_put_contents($this->work . '/tool.phel', self::SCRIPT);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_a_path_runs_the_file_and_passes_on_its_arguments(): void
    {
        $result = $this->phel('./tool.phel', 'a', '--with-time', '-v');

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertSame("a,--with-time,-v\n", $result->stdout);
        self::assertSame(['tool.phel'], $this->filesInWork());
    }

    public function test_an_executable_file_runs_by_itself(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows does not read the first line of a file.');
        }

        chmod($this->work . '/tool.phel', 0755);
        symlink(dirname(__DIR__, 4) . '/bin/phel', $this->root . '/bin/phel');
        $environment = $this->environment();
        $environment['PATH'] = $this->root . '/bin:' . dirname(PHP_BINARY) . ':' . $environment['PATH'];

        // Through a shell, as at a prompt: on macOS 15 proc_open() does not find a
        // relative program in the working directory it is given.
        $result = Subprocess::run(['sh', '-c', './tool.phel fail --flag'], $this->work, env: $environment);

        self::assertSame(3, $result->exitCode, $result->stderr . $result->stdout);
        self::assertSame("fail,--flag\n", $result->stdout);
    }

    public function test_a_command_wins_over_a_file_of_its_name(): void
    {
        file_put_contents($this->work . '/list', self::SCRIPT);

        $result = $this->phel('list');

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringContainsString('Available commands:', $result->stdout);
    }

    public function test_a_path_to_nothing_is_still_no_command(): void
    {
        $result = $this->phel('./nope.phel');

        self::assertSame(2, $result->exitCode);
        self::assertStringContainsString('Command "./nope.phel" is not defined.', $result->stderr);
    }

    public function test_nothing_is_left_in_a_directory_that_is_no_project(): void
    {
        foreach (['cold', 'warm'] as $cache) {
            $eval = $this->phel('eval', '(+ 1 2)');
            self::assertSame("3\n", $eval->stdout, $cache . ': ' . $eval->stderr);

            $script = $this->phel('./tool.phel', 'a');
            self::assertSame("a\n", $script->stdout, $cache . ': ' . $script->stderr);

            self::assertSame(['tool.phel'], $this->filesInWork(), $cache);
        }

        self::assertNotSame([], $this->compiledFiles(), 'the state is kept somewhere else');

        $clear = $this->phel('cache:clear');
        self::assertSame(0, $clear->exitCode, $clear->stderr . $clear->stdout);
        self::assertSame([], $this->compiledFiles());
        self::assertSame(['tool.phel'], $this->filesInWork());
    }

    /**
     * A `.phel/` one of them left would keep the state of `phel eval` here.
     */
    public function test_a_command_with_nothing_to_keep_leaves_nothing(): void
    {
        foreach ([['--version'], ['list'], ['test', '--help'], ['repl', '--help'], ['explain', 'PHEL001'], ['doc', 'map']] as $arguments) {
            $result = $this->phel(...$arguments);

            self::assertSame(0, $result->exitCode, implode(' ', $arguments) . ': ' . $result->stderr . $result->stdout);
            self::assertSame(['tool.phel'], $this->filesInWork(), implode(' ', $arguments));
        }
    }

    /**
     * What a script starts can work in a project, which has its own `.phel/`.
     */
    public function test_a_script_does_not_pass_its_state_directory_on(): void
    {
        $project = $this->root . '/project';
        mkdir($project);
        file_put_contents($project . '/phel-config.php', "<?php\nreturn new \\Phel\\Config\\PhelConfig();\n");
        file_put_contents($this->work . '/tool.phel', "(ns tool)\n(php/chdir (first *argv*))\n(php/passthru (second *argv*))\n");

        $result = $this->phel(
            './tool.phel',
            $project,
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/bin/phel') . ' eval 42',
        );

        self::assertSame("42\n", $result->stdout, $result->stderr);
        self::assertDirectoryExists($project . '/.phel/cache');
        self::assertSame(['tool.phel'], $this->filesInWork());
    }

    /**
     * `phel build` copies the library, of its own version, into a project. And
     * without a config a `src/` counts as a source directory by its name.
     */
    #[TestWith(['other'])]
    #[TestWith(['src/other'])]
    public function test_another_project_in_the_directory_is_left_alone(string $project): void
    {
        mkdir($this->work . '/' . $project . '/out/phel', 0755, true);
        foreach (['core', 'html', 'repl', 'string'] as $name) {
            file_put_contents($this->work . '/' . $project . '/out/phel/' . $name . '.phel', '(ns phel.' . $name . ') (throw (new \\Exception "of another project"))');
        }

        foreach ([
            '"A"' => $this->phel('eval', '(phel.string/upper-case "a")'),
            'a' => $this->phel('./tool.phel', 'a'),
            'core/inc' => $this->phel('doc', 'inc', '--ns=phel.core'),
            "\n3\n" => $this->phelWithInput("(+ 1 2)\n", 'repl'),
        ] as $expected => $result) {
            self::assertSame(0, $result->exitCode, $expected . ': ' . $result->stderr . $result->stdout);
            self::assertStringContainsString($expected, $result->stdout);
            self::assertStringNotContainsString('WARNING', $result->stderr . $result->stdout, $expected);
        }

        file_put_contents($this->work . '/page.phel', '(ns page (:require phel.html :as h)) (defn text [] (h/html [:b "x"]))');
        $result = $this->phel('eval', "(require 'page) (page/text)");
        self::assertStringContainsString('"<b>x</b>"', $result->stdout, $result->stderr);
    }

    public function test_a_script_finds_the_files_beside_it_by_their_names(): void
    {
        mkdir($this->work . '/a');
        file_put_contents($this->work . '/my_helper.phel', '(ns my-helper (:require a.b :as b)) (defn text [] (str "helped " (b/text)))');
        file_put_contents($this->work . '/a/b.cljc', '(ns a.b) (defn text [] "by b")');
        file_put_contents($this->work . '/run.phel', '(ns run (:require my-helper :as h)) (println (h/text))');
        // Reading the directory would say that these two are the same.
        foreach (['one', 'two'] as $project) {
            mkdir($this->work . '/' . $project);
            file_put_contents($this->work . '/' . $project . '/main.phel', '(ns app.main)');
        }

        foreach ([$this->phel('run', 'run.phel'), $this->phel('eval', "(require 'my-helper) (println (my-helper/text))")] as $result) {
            self::assertStringContainsString("helped by b\n", $result->stdout, $result->stderr);
            self::assertStringNotContainsString('WARNING', $result->stderr . $result->stdout);
        }

        file_put_contents($this->work . '/named.phel', '(ns not.named) (println "not this one")');
        file_put_contents($this->work . '/other.phel', '(ns named) (defn text [] "in other.phel")');
        file_put_contents($this->work . '/run.phel', '(ns run (:require named)) (println (named/text))');
        self::assertSame("in other.phel\n", $this->phel('run', 'run.phel')->stdout);
    }

    public function test_a_folder_without_a_config_is_a_project_as_before(): void
    {
        mkdir($this->work . '/src/phel', 0755, true);
        mkdir($this->work . '/tests');
        file_put_contents($this->work . '/src/phel/edn.phel', '(ns phel.edn) (defn owner [] "this project")');
        file_put_contents($this->work . '/src/phel/app.phel', '(ns app (:require phel.edn :as e)) (defn text [] (e/owner)) (println (text))');

        self::assertStringEndsWith("this project\n", $this->phel('run', 'src/phel/app.phel')->stdout);
        self::assertStringEndsWith("\"this project\"\n", $this->phel('eval', '(phel.edn/owner)')->stdout);
        self::assertStringEndsWith("\"this project\"\n", $this->phel('eval', "(require 'app) (app/text)")->stdout);
    }

    public function test_a_project_with_its_sources_in_the_directory_can_replace_a_library_namespace(): void
    {
        file_put_contents($this->work . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['.'])->withTestDirs([]);\n");
        file_put_contents($this->work . '/edn.phel', '(ns phel.edn) (defn owner [] "this project")');
        file_put_contents($this->work . '/app.phel', '(ns app (:require phel.edn :as e)) (println (e/owner))');

        self::assertStringEndsWith("this project\n", $this->phel('run', 'app.phel')->stdout);
        self::assertStringEndsWith("\"this project\"\n", $this->phel('eval', '(phel.edn/owner)')->stdout);
    }

    /**
     * The second file is written after the first one was looked for.
     */
    public function test_a_prompt_finds_a_file_in_the_directory_and_one_that_is_new(): void
    {
        file_put_contents($this->work . '/helper.phel', '(ns helper) (defn text [] "helped")');
        mkdir($this->work . '/src');

        foreach (['new-one.phel', 'src/new-two.phel'] as $file) {
            $name = basename($file, '.phel');
            $result = $this->phel('eval', <<<PHEL
                (require 'helper)
                (php/file_put_contents "{$file}" "(ns {$name}) (defn text [] (helper/text))")
                (require '{$name})
                ({$name}/text)
                PHEL);

            self::assertStringEndsWith("\"helped\"\n", $result->stdout, $result->stderr);
        }
    }

    private function phel(string ...$arguments): Subprocess
    {
        return $this->phelWithInput(null, ...$arguments);
    }

    private function phelWithInput(?string $input, string ...$arguments): Subprocess
    {
        return Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 4) . '/bin/phel', ...$arguments],
            $this->work,
            stdin: $input,
            env: $this->environment(),
        );
    }

    /**
     * Without what `tests/bootstrap.php` sets: it moves the very caches these
     * tests look for.
     *
     * @return array<string, string>
     */
    private function environment(): array
    {
        return ['XDG_CACHE_HOME' => $this->root . '/cache']
            + array_diff_key(getenv(), array_flip(['PHEL_DIR', 'PHEL_CACHE_DIR', 'GACELA_CACHE_DIR']));
    }

    /**
     * @return list<string>
     */
    private function compiledFiles(): array
    {
        return glob($this->root . '/cache/phel/*/cache/compiled/*.php') ?: [];
    }

    /**
     * @return list<string>
     */
    private function filesInWork(): array
    {
        return array_values(array_diff((array) scandir($this->work), ['.', '..']));
    }
}
