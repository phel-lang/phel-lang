<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Cache;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * Two types of a namespace whose names differ only in case are one class for
 * PHP. That is an error, also when one of them comes from the cache.
 */
final class TypesOfOnePhpClassCacheTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-one-php-class-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app/lib', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main');\n");
        $this->write('main', '(ns app.main (:require app.lib :as lib)) (println (lib/make))');
        $this->write('lib', '(ns app.lib) (load "lib/first") (load "lib/second")');
        $this->write('lib/second', '(in-ns app.lib) (defn make [] 1)');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function provideTypes(): iterable
    {
        $run = ['run', 'src/app/main.phel'];

        yield 'run, struct' => [$run, '(defstruct point [x])', '(defstruct Point [x])'];
        yield 'run, interface and exception' => [$run, '(definterface point (at [this]))', '(defexception Point)'];
        yield 'run, enum' => [$run, '(defstruct point [x])', '(defenum Point :a "a")'];
        yield 'build, struct' => [['build'], '(defstruct point [x])', '(defstruct Point [x])'];
    }

    /**
     * @param list<string> $command
     */
    #[DataProvider('provideTypes')]
    public function test_a_type_from_the_cache_collides_with_one_of_an_edited_part(array $command, string $first, string $second): void
    {
        $this->write('lib/first', '(in-ns app.lib) ' . $first);
        $this->assertSucceeds($command);

        $this->write('lib/second', '(in-ns app.lib) (defn make [] 1) ' . $second);

        $this->assertReportsOnePhpClass($command, 'second.phel:1');
        $this->assertReportsOnePhpClass($command, 'second.phel:1');
    }

    /**
     * @param list<string> $command
     */
    #[DataProvider('provideCommands')]
    public function test_a_type_can_get_a_name_that_differs_only_in_case(array $command): void
    {
        $this->write('lib/first', '(in-ns app.lib) (defstruct point [x])');
        $this->assertSucceeds($command);

        $this->write('lib/first', '(in-ns app.lib) (defstruct Point [x])');
        $this->write('lib/second', '(in-ns app.lib) (defn make [] (Point 1))');
        $this->assertSucceeds($command);

        $this->write('lib/first', '(in-ns app.lib)');
        $this->write('lib/second', '(in-ns app.lib) (defstruct point [x]) (defn make [] (point 1))');
        $this->assertSucceeds($command);
        $this->assertSucceeds($command);
    }

    public function test_a_part_compiled_for_a_file_from_the_cache_sees_no_type_declared_after_it(): void
    {
        $this->write('main', '(ns app.main (:require app.lib :as lib)) (println (lib/year (DateTime. "2020-01-01")))');
        $this->write('lib', '(ns app.lib) (if (php/getenv "OTHER_PART") (load "lib/second") (load "lib/first")) (defexception DateTime)');
        $this->write('lib/first', '(in-ns app.lib) (defn year [^DateTime x] (.format x "Y"))');
        $this->write('lib/second', '(in-ns app.lib) (defn year [^DateTime x] (str "other " (.format x "Y")))');
        $run = ['run', 'src/app/main.phel'];

        self::assertSame("2020\n", $this->phel($run)->stdout);
        self::assertSame("other 2020\n", $this->phel($run, ['OTHER_PART' => '1'])->stdout);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideCommands(): iterable
    {
        yield 'run' => [['run', 'src/app/main.phel']];
        yield 'build' => [['build']];
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->directory . '/src/app/' . $name . '.phel', $code . "\n");
    }

    /**
     * @param list<string> $command
     */
    private function assertSucceeds(array $command): void
    {
        $result = $this->phel($command);

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
    }

    /**
     * @param list<string> $command
     */
    private function assertReportsOnePhpClass(array $command, string $place): void
    {
        $result = $this->phel($command);
        $report = $result->stdout . $result->stderr;

        self::assertNotSame(0, $result->exitCode, $report);
        self::assertStringContainsString("[PHEL004] 'point' and 'Point' compile to the same PHP class in namespace 'app.lib'", $report);
        self::assertStringContainsString($place, $report);
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     */
    private function phel(array $command, array $environment = []): Subprocess
    {
        return Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 5) . '/bin/phel', ...$command],
            $this->directory,
            env: [...Subprocess::ownStateEnvironment(), ...$environment],
        );
    }
}
