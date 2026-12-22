<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Cache;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_put_contents;
use function getenv;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * `phel test` goes on after a file that throws, and compiles those that
 * require it. They hold macros of a version that did not load to its end.
 */
final class FailedLoadCacheTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-failed-load-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', 0o700, true);
        mkdir($this->directory . '/tests/app', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs(['tests']);\n");
        file_put_contents($this->directory . '/src/app/page.phel', '(ns app.page (:require app.lib :as l)) (defn text [] (l/version))');
        file_put_contents($this->directory . '/tests/app/page-test.phel', <<<'PHEL'
            (ns app.page-test
              (:require app.page :as p)
              (:require phel.test :refer [deftest is]))
            (deftest text (is (= (php/getenv "EXPECTED") (p/text))))
            PHEL);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    /**
     * @param list<array{0: string, 1: bool}> $runs the version of the macro, and whether its file throws after it
     */
    #[DataProvider('provideRuns')]
    public function test_what_depends_on_a_file_that_threw_is_compiled_again(array $runs): void
    {
        foreach ($runs as [$version, $throws]) {
            file_put_contents($this->directory . '/src/app/lib.phel', sprintf('(ns app.lib) (defmacro version [] "%s") (when (= "1" (php/getenv "THROW")) (throw (new \\Exception "stop")))', $version));
            $result = Subprocess::run(
                [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', 'test'],
                $this->directory,
                env: [
                    // A cache of its own, since the tests share one otherwise.
                    ...array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']),
                    'THROW' => $throws ? '1' : '0',
                    'EXPECTED' => $version,
                ],
            );

            self::assertSame($throws, $result->exitCode !== 0, $version . ': ' . $result->stdout . $result->stderr);
        }
    }

    /**
     * @return iterable<string, array{list<array{0: string, 1: bool}>}>
     */
    public static function provideRuns(): iterable
    {
        yield 'from the cache, then another version' => [[['v1', false], ['v1', true], ['v2', false]]];
        yield 'a new version, then the old one again' => [[['v1', false], ['v2', true], ['v1', false]]];
        yield 'the first version, then another one' => [[['v1', true], ['v2', false]]];
    }
}
