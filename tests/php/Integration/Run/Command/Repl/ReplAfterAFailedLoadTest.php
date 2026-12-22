<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Repl;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function implode;
use function mkdir;
use function preg_match_all;
use function random_bytes;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * A prompt goes on after an error, and the file can be fixed by then (#4313).
 */
final class ReplAfterAFailedLoadTest extends TestCase
{
    use RemoveDirTrait;

    private const string BROKEN = '(ns app.page) (defn first-one [] :broken) (println :runs) (throw (new \RuntimeException "stop"))';

    private const string FIXED = '(ns app.page) (defn first-one [] :fixed) (println :runs) (defn second-one [] :new)';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/phel-failed-load-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', recursive: true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn new \\Phel\\Config\\PhelConfig();\n");
        file_put_contents($this->directory . '/src/app/page.phel', self::BROKEN);
        file_put_contents($this->directory . '/src/app/typo.phel', '(ns app.typo) (defn typo [] (nope))');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_the_prompt_stays_in_its_namespace(): void
    {
        $output = $this->repl([
            '(ns mine.app)',
            "(require 'app.page)",
            '[:in *ns*]',
            "(require 'app.typo)",
            '[:in *ns*]',
            '(ns mine.other (:require app.typo))',
            '[:in *ns*]',
            "(repl/run-tests 'app.typo)",
            '[:in *ns*]',
            "(try (require 'app.typo) (catch \\Throwable e :caught))",
            '[:in *ns*]',
            '(defn landed [] 1)',
        ]);

        preg_match_all('/\[:in "([^"]+)"\]/', $output, $namespaces);
        self::assertSame(['mine.app', 'mine.app', 'mine.app', 'mine.app', 'mine.app'], $namespaces[1], $output);
        self::assertStringContainsString("#'mine.app/landed", $output);
    }

    public function test_require_runs_the_file_again_until_it_loads(): void
    {
        $fix = sprintf('(spit "%s/src/app/page.phel" %s)', $this->directory, $this->quoted(self::FIXED));

        $output = $this->repl([
            "(require 'app.page)",
            "(require 'app.page)",
            '(ns mine.app (:require app.page))',
            $fix,
            "(require 'app.page)",
            '[(app.page/first-one) (app.page/second-one)]',
            "(require 'app.page)",
        ]);

        self::assertSame(3, preg_match_all('/^stop$/m', $output), $output);
        self::assertStringContainsString('[:fixed :new]', $output);
        self::assertSame(4, preg_match_all('/^:runs$/m', $output), 'and once it has loaded, it does not run again: ' . $output);
    }

    public function test_the_ns_form_of_another_file_loads_the_fixed_one(): void
    {
        file_put_contents($this->directory . '/src/app/main.phel', '(ns app.main (:require app.page)) (println (app.page/second-one))');

        $output = $this->repl([
            "(require 'app.main)",
            sprintf('(spit "%s/src/app/page.phel" %s)', $this->directory, $this->quoted(self::FIXED)),
            "(require 'app.main)",
        ]);

        self::assertStringContainsString("\n:new\n", $output);
    }

    /**
     * It has its earlier definitions, and `reload!` is there for the change.
     */
    public function test_a_failed_reload_leaves_a_loaded_namespace_loaded(): void
    {
        file_put_contents($this->directory . '/src/app/page.phel', self::FIXED);

        $output = $this->repl([
            "(require 'app.page)",
            sprintf('(spit "%s/src/app/page.phel" %s)', $this->directory, $this->quoted(self::BROKEN)),
            '(repl/reload!)',
            '[:in *ns*]',
            "(require 'app.page)",
            '(app.page/second-one)',
        ]);

        self::assertSame(1, preg_match_all('/^stop$/m', $output), $output);
        self::assertStringContainsString('[:in "user"]', $output);
        self::assertStringContainsString("\n:new\n", $output);
    }

    private function quoted(string $code): string
    {
        return '"' . strtr($code, ['\\' => '\\\\', '"' => '\\"']) . '"';
    }

    /**
     * @param list<string> $lines
     */
    private function repl(array $lines): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', 'repl'],
            $this->directory,
            stdin: implode("\n", $lines) . "\n",
            env: Subprocess::ownStateEnvironment(),
        );

        return $result->stdout . $result->stderr;
    }
}
