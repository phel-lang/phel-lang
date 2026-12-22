<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_put_contents;
use function getenv;
use function mkdir;
use function random_bytes;
use function sprintf;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function touch;
use function var_export;

use const PHP_BINARY;

/**
 * A part that changed takes the others of its namespace out of the cache, also
 * those the same build ran before it.
 */
final class BuildChangedPartTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-parts-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/main', 0o700, true);
        mkdir($this->directory . '/vendor');
        file_put_contents($this->directory . '/vendor/autoload.php', sprintf('<?php return require %s;', var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true)));
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
        file_put_contents($this->directory . '/src/main.phel', '(ns app.main) (load "main/first") (load "main/second") (load "main/third") (println (first-part) (second-part) (third-part))');
        $this->writePart('first', 1);
        $this->writePart('second', 1);
        file_put_contents($this->directory . '/src/main/third.phel', '(in-ns app.main) (defn third-part [] (second-macro))');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_a_build_ships_every_part_that_it_ran(): void
    {
        self::assertSame("first1 second1 second1\n", $this->phel('run', 'src/main.phel'));

        $this->writePart('second', 2);
        $this->phel('build');
        self::assertSame("first1 second2 second2\n", $this->runArtifact());

        $this->removeDir($this->directory . '/out');
        $this->phel('build', '-O2');
        $this->removeDir($this->directory . '/out');
        $this->writePart('second', 3);
        $this->phel('build', '-O2');
        self::assertSame("first1 second3 second3\n", $this->runArtifact());
    }

    /**
     * The second build keeps the compiled file of the namespace and compiles
     * the part, which uses an alias of that namespace.
     */
    public function test_a_part_is_compiled_for_a_namespace_that_did_not_change(): void
    {
        file_put_contents($this->directory . '/src/main.phel', '(ns app.main (:require phel.string :as s)) (load "main/first") (println (first-part))');
        $part = $this->directory . '/src/main/first.phel';
        file_put_contents($part, '(in-ns app.main) (defn first-part [] (s/upper-case "one"))');
        foreach ([$this->directory . '/src/main.phel', $part] as $file) {
            // A target is kept only when its source is older than the build.
            touch($file, time() - 60);
        }

        $this->phel('build');
        self::assertSame("ONE\n", $this->runArtifact());

        file_put_contents($part, '(in-ns app.main) (defn first-part [] (s/upper-case "two"))');
        self::assertStringContainsString('reused from cache', $this->phel('build'));
        self::assertSame("TWO\n", $this->runArtifact());

        $this->removeDir($this->directory . '/.phel');
        $this->phel('build');
        self::assertSame("TWO\n", $this->runArtifact());
    }

    public function test_a_part_that_nothing_loads_any_more_is_not_in_the_output(): void
    {
        $this->phel('run', 'src/main.phel');
        file_put_contents($this->directory . '/src/main.phel', '(ns app.main) (load "main/first") (println (first-part))');

        $this->phel('build');

        self::assertSame("first1\n", $this->runArtifact());
        self::assertFileExists($this->directory . '/out/app/main/first.php');
        self::assertFileDoesNotExist($this->directory . '/out/app/main/second.php');
    }

    /**
     * What `(load ...)` runs and what the build finds in the source directories
     * have different paths here.
     */
    public function test_the_part_of_a_linked_package_is_in_the_output(): void
    {
        $package = $this->directory . '/packages/lib';
        mkdir($package . '/src/acme/lib', 0o700, true);
        file_put_contents($package . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src/']);\n");
        file_put_contents($package . '/src/acme/lib.phel', '(ns acme.lib) (load "lib/part") (defn text [] (str "lib " (part)))');
        file_put_contents($package . '/src/acme/lib/part.phel', '(in-ns acme.lib) (defn part [] "part")');
        mkdir($this->directory . '/vendor/acme');
        self::assertTrue(symlink($package, $this->directory . '/vendor/acme/lib'));
        file_put_contents($this->directory . '/src/main.phel', '(ns app.main (:require acme.lib)) (load "main/../main//first") (println (first-part) (acme.lib/text))');

        $this->phel('build');

        self::assertSame("first1 lib part\n", $this->runArtifact());
    }

    private function writePart(string $name, int $version): void
    {
        file_put_contents(
            $this->directory . '/src/main/' . $name . '.phel',
            sprintf('(in-ns app.main) (defn %1$s-part [] "%1$s%2$d") (defmacro %1$s-macro [] "%1$s%2$d")', $name, $version),
        );
    }

    private function phel(string ...$arguments): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', ...$arguments],
            $this->directory,
            // A cache of its own, since the tests share one otherwise.
            env: array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']),
        );
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);

        return $result->stdout;
    }

    private function runArtifact(): string
    {
        $result = Subprocess::run([PHP_BINARY, 'out/index.php'], $this->directory);

        return $result->stdout . $result->stderr;
    }
}
