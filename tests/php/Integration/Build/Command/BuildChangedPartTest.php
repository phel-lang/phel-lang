<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\SharedCompiledLibrary;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function var_export;

use const PHP_BINARY;

/**
 * An artifact has what the sources say, also in the files that `(load ...)`
 * pulls in.
 */
final class BuildChangedPartTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-build-part-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app/main', 0o700, true);
        mkdir($this->directory . '/vendor');
        file_put_contents($this->directory . '/vendor/autoload.php', sprintf('<?php return require %s;', var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true)));
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
        file_put_contents($this->directory . '/src/app/main.phel', '(ns app.main (:require app.lib)) (load "main/part") (println (text))');
        file_put_contents($this->directory . '/src/app/main/part.phel', '(in-ns app.main) (defn text [] (app.lib/version))');
        SharedCompiledLibrary::copyTo($this->directory . '/.phel/cache');
    }

    protected function tearDown(): void
    {
        SharedCompiledLibrary::keepFrom($this->directory . '/.phel/cache');
        $this->removeDir($this->directory);
    }

    public function test_a_macro_that_changed_reaches_a_part_that_did_not(): void
    {
        foreach (['v1', 'v2', 'v1'] as $version) {
            file_put_contents($this->directory . '/src/app/lib.phel', sprintf('(ns app.lib) (defmacro version [] "%s")', $version));

            $this->php(dirname(__DIR__, 5) . '/bin/phel', 'build');
            self::assertSame($version . "\n", $this->php('out/index.php'));
        }
    }

    private function php(string ...$arguments): string
    {
        $result = Subprocess::run([PHP_BINARY, ...$arguments], $this->directory, env: Subprocess::ownStateEnvironment());
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);

        return $result->stdout;
    }
}
