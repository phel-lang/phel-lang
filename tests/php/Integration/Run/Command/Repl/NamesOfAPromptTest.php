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
use function random_bytes;
use function realpath;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * A prompt offers `source`, `require` and others, and a file that it loads can
 * have its own (#4310).
 */
final class NamesOfAPromptTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/phel-prompt-names-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', recursive: true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn new \\Phel\\Config\\PhelConfig();\n");
        foreach ([
            'defines' => '(ns app.defines) (defn source [] :own) (println :defines (source))',
            'imports' => '(ns app.imports (:require app.defines :refer [source])) (println :imports (source))',
            'aliases' => '(ns app.aliases (:require app.defines :as repl)) (println :aliases (repl/source))',
            'forgets' => '(ns app.forgets) (println :forgets (string? (first (ns-list))))',
        ] as $name => $source) {
            file_put_contents($this->directory . '/src/app/' . $name . '.phel', $source);
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_a_file_keeps_its_own_names_at_a_prompt(): void
    {
        $output = $this->phel(['repl'], ["(require 'app.imports)", "(require 'app.aliases)", '(exit)']);

        self::assertStringContainsString(":defines :own\n:imports :own\n", $output);
        self::assertStringContainsString(':aliases :own', $output);
        self::assertStringNotContainsString('already refers to', $output);
    }

    /**
     * A prompt has always been lenient there. What it compiled must not make
     * the program pass.
     */
    public function test_a_file_without_the_import_works_at_a_prompt_and_not_as_a_program(): void
    {
        self::assertStringContainsString(':forgets true', $this->phel(['repl'], ["(require 'app.forgets)", '(exit)']));
        self::assertStringContainsString("Cannot resolve symbol 'ns-list'", $this->phel(['run', 'src/app/forgets.phel']));
    }

    public function test_they_work_in_each_namespace(): void
    {
        $output = $this->phel(['repl'], ['(ns app.fresh)', '(doc nil?)', '(dir phel.walk)', '(repl/ns-list)', '(def doc :mine)', 'doc', '(exit)']);

        self::assertStringContainsString('(nil? x)', $output);
        self::assertStringContainsString('postwalk-replace', $output);
        self::assertStringContainsString('"phel.walk"', $output);
        self::assertStringContainsString("#'app.fresh/doc\n", $output);
        self::assertStringContainsString("\n:mine\n", $output);
        self::assertStringNotContainsString('already refers to', $output);
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $lines
     */
    private function phel(array $arguments, array $lines = []): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', ...$arguments],
            $this->directory,
            stdin: implode("\n", $lines) . "\n",
            env: Subprocess::ownStateEnvironment(),
        );

        return $result->stdout . $result->stderr;
    }
}
