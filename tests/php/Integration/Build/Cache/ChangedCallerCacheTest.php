<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Cache;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const FILE_APPEND;
use const PHP_BINARY;

/**
 * When only the caller changes, the file it uses comes from the cache. The
 * compiler has to know about it what it knows when it compiles both.
 */
final class ChangedCallerCacheTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-changed-caller-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([]);\n");
        file_put_contents($this->directory . '/src/app/my-lib.phel', <<<'PHEL'
            (ns app.my-lib)
            (definterface Greets (greet [this]))
            (defenum Suit :hearts "h" :spades "s")
            (defn twice [^string s] (str s s))
            PHEL);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_an_edit_of_the_caller_keeps_the_interfaces_enums_and_types_of_the_other_file(): void
    {
        $this->writeMain(<<<'PHEL'
            (ns app.main (:require app.my-lib :as l :refer [Suit]))
            (defstruct dog [name] l/Greets (greet [this] (str "wuff " name)))
            (defn typed-by-its-call [x] (l/twice x) x)
            (println (.greet (dog "x")) (instance? l/Greets (dog "x")) (.-value Suit/spades))
            (println (php/gettype (typed-by-its-call (php/intval "5"))))
            PHEL);

        self::assertSame("wuff x true s\ninteger\n", $this->runMain(), 'both compiled');
        $this->editMain();
        self::assertSame("wuff x true s\ninteger\n", $this->runMain(), 'only the caller compiled');
    }

    public function test_a_literal_of_the_wrong_type_is_reported_on_every_run(): void
    {
        $this->writeMain('(ns app.main (:require app.my-lib :as l)) (println (l/twice 5))');

        foreach (['both compiled', 'the other file from the cache', 'after an edit'] as $run) {
            self::assertStringContainsString("Arg #1 to 'twice' has type 'int' but param is tagged 'string'", $this->runMain(), $run);
        }
    }

    public function test_a_literal_for_a_function_of_the_library_is_converted_on_every_run(): void
    {
        $this->writeMain('(ns app.main (:require phel.string :as s)) (println (s/repeat 5 3))');

        self::assertSame("555\n", $this->runMain(), 'with the library');
        $this->editMain();
        self::assertSame("555\n", $this->runMain(), 'with the library from the cache');
    }

    private function writeMain(string $code): void
    {
        file_put_contents($this->directory . '/src/app/main.phel', $code . "\n");
    }

    private function editMain(): void
    {
        file_put_contents($this->directory . '/src/app/main.phel', ";; edited\n", FILE_APPEND);
    }

    private function runMain(): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', 'run', 'app.main'],
            $this->directory,
            env: Subprocess::ownStateEnvironment(),
        );

        return $result->stdout . $result->stderr;
    }
}
