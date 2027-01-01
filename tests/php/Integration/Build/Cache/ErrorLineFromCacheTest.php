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

use const PHP_BINARY;

final class ErrorLineFromCacheTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-error-line-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([]);\n");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    /**
     * Such a type is declared in an `eval()` with a `namespace` line of its own.
     */
    public function test_the_line_is_right_after_types_of_another_namespace_and_types_in_a_function(): void
    {
        file_put_contents($this->directory . '/src/app/shapes.phel', "(ns app.shapes)\n");
        file_put_contents($this->directory . '/src/app/main.phel', "(ns app.main (:require app.lib :as lib))\n(lib/fail)\n");
        file_put_contents($this->directory . '/src/app/lib.phel', <<<'PHEL'
            (ns app.lib (:require app.shapes))
            (in-ns app.shapes)
            (defstruct first-type [x])
            (defenum Second :a "a")
            (in-ns app.lib)
            (defn declare-inside [] (defstruct third-type [x]) nil)
            (defn fail []
              (throw (Exception. "after the types")))
            PHEL);

        foreach (['compiled', 'from the cache'] as $run) {
            self::assertStringContainsString('/lib.phel:8', $this->runMain(), $run);
        }
    }

    private function runMain(): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', 'run', 'src/app/main.phel'],
            $this->directory,
            env: Subprocess::ownStateEnvironment(),
        );

        return $result->stdout . $result->stderr;
    }
}
