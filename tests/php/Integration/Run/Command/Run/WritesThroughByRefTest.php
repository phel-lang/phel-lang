<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Run;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * What a function writes to a `^:by-ref` parameter reaches the caller, however
 * the program runs: a call goes another way in a built app, and through a proxy
 * under `phel profile` (#4271, #4272).
 */
final class WritesThroughByRefTest extends TestCase
{
    use RemoveDirTrait;

    private const string OUTPUT = "one arity: 1\ntwo arities: 2\nmore: 3\nvalue: 5\npop: 1\nmixed: 0 11\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-by-ref-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', 0o700, true);
        mkdir($this->directory . '/vendor');
        file_put_contents($this->directory . '/vendor/autoload.php', "<?php return require '" . dirname(__DIR__, 6) . "/vendor/autoload.php';");
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
        file_put_contents($this->directory . '/src/app/main.phel', <<<'PHEL'
            (ns app.main)
            (defn one! [^:by-ref a] (php/apush a 1) nil)
            (defn two! ([^:by-ref a] (php/apush a 1) nil) ([^:by-ref a n] (php/apush a n) nil))
            (defn more! ([^:by-ref a] (php/apush a 1) nil) ([^:by-ref a x & xs] (php/apush a (+ x (count xs))) (+ (php/count a) (count xs))))
            (defn mixed! ([^:by-ref a] (php/apush a 1) nil) ([a n] (+ a n)))
            (defn run []
              (let [a (php/array)] (one! a) (println "one arity:" (php/count a)))
              (let [a (php/array)] (two! a) (two! a 5) (println "two arities:" (php/count a)))
              (let [a (php/array)] (more! a) (more! a 2) (more! a 3 4 5) (println "more:" (php/count a)))
              (println "value:" (more! (php/array 1 2) 3 4 5))
              (let [a (php/array 1 2)] (pop a) (println "pop:" (php/count a)))
              (let [a (php/array)] (mixed! a) (println "mixed:" (php/count a) (mixed! 5 6))))
            (run)
            PHEL);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_the_caller_sees_them_however_the_program_runs(): void
    {
        $first = $this->phel('run', 'app.main');
        self::assertSame(self::OUTPUT, $first->stdout, 'compiled');
        self::assertStringContainsString('Writes to the ^:by-ref parameter a are lost (at ', $first->stderr);
        self::assertSame(1, substr_count($first->stderr, '^:by-ref parameter'), $first->stderr);
        self::assertStringContainsString('src/app/main.phel:5)', $first->stderr);

        self::assertSame(self::OUTPUT, $this->phel('run', 'app.main')->stdout, 'from the cache');

        $profiled = $this->phel('profile', 'src/app/main.phel', '--top=1000')->stdout;
        self::assertStringStartsWith(self::OUTPUT, $profiled, $profiled);
        self::assertMatchesRegularExpression('#app\.main/two! +2 #', $profiled);

        self::assertSame(0, $this->phel('build')->exitCode);
        self::assertSame(self::OUTPUT, Subprocess::run([PHP_BINARY, 'out/index.php'], $this->directory)->stdout, 'a built app');
    }

    private function phel(string ...$arguments): Subprocess
    {
        return Subprocess::run([PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', ...$arguments], $this->directory);
    }
}
