<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Run;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * A call in a file that `(load ...)` pulls in sees the function that is there
 * when it runs, as a call in the primary file does (#4279).
 */
final class RedefinitionInLoadedPartTest extends TestCase
{
    use RemoveDirTrait;

    private const string OUTPUT = "[:real :real]\n[:fake :fake]\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-redefinition-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app/main', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
        file_put_contents($this->directory . '/src/app/lib.phel', '(ns app.lib) (defn value [] :real)');
        file_put_contents($this->directory . '/src/app/main/part.phel', '(in-ns app.main) (defn in-part [] (l/value))');
        file_put_contents($this->directory . '/src/app/main.phel', <<<'PHEL'
            (ns app.main (:require app.lib :as l))
            (defn in-primary [] (l/value))
            (load "main/part")
            (println [(in-primary) (in-part)])
            (println (with-redefs [l/value (fn [] :fake)] [(in-primary) (in-part)]))
            PHEL);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_a_call_in_a_loaded_file_sees_a_redefinition(): void
    {
        self::assertSame(self::OUTPUT, $this->phel('run', 'app.main'), 'compiled');
        self::assertSame(self::OUTPUT, $this->phel('run', 'app.main'), 'from the cache');
    }

    /**
     * In an artifact nothing is redefined, and a call keeps what it found.
     */
    public function test_a_program_does_not_run_what_a_build_compiled(): void
    {
        $this->phel('build');

        self::assertStringContainsString('$__phel_call_0 ??=', (string) file_get_contents($this->directory . '/out/app/main/part.php'));
        self::assertSame(self::OUTPUT, $this->phel('run', 'app.main'));
    }

    /**
     * Nobody replaces what the library calls inside, and some of its functions
     * take twice as long without this.
     */
    public function test_the_loaded_files_of_the_library_keep_what_their_calls_found(): void
    {
        $this->phel('run', 'app.main');

        $compiled = array_map(file_get_contents(...), (array) glob($this->directory . '/.phel/cache/build/compiled/phel.core__*.php'));
        self::assertStringContainsString('$__phel_call_0 ??=', implode('', $compiled));
    }

    private function phel(string ...$arguments): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', ...$arguments],
            $this->directory,
            env: Subprocess::ownStateEnvironment(),
        );
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);

        return $result->stdout;
    }
}
