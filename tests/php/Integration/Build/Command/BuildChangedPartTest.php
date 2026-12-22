<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\SharedCompiledLibrary;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function glob;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;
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

    #[DataProvider('provideOptions')]
    public function test_a_macro_that_changed_reaches_a_part_that_did_not(string ...$options): void
    {
        foreach (['v1', 'v2', 'v1'] as $version) {
            $this->writeLib($version);
            $this->assertBuilds($version, ...$options);
        }
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideOptions(): iterable
    {
        yield 'from the cache' => [];
        yield 'compiled each time' => ['--no-cache'];
        yield 'optimized' => ['-O2'];
    }

    /**
     * The code of the primary file has the macros of its parts in it.
     */
    public function test_a_part_that_changed_reaches_the_file_that_loads_it(): void
    {
        $this->writeLib('v1');
        $this->write('main', '(ns app.main (:require app.lib)) (load "main/part") (println (text) (part-version))');
        foreach (['p1', 'p2'] as $version) {
            $this->write('main/part', sprintf('(in-ns app.main) (defmacro part-version [] "%s") (defn text [] (app.lib/version))', $version));
            $this->assertBuilds('v1 ' . $version);
        }

        self::assertStringContainsString('No changes detected', $this->build());
    }

    public function test_what_is_not_part_of_the_program_any_more_leaves_the_artifact(): void
    {
        $this->writeLib('v1');
        $this->write('unused', '(ns app.unused)');
        $this->assertBuilds('v1');
        self::assertFileExists($this->directory . '/out/app/main/part.php');
        self::assertFileExists($this->directory . '/out/app/unused.php');

        unlink($this->directory . '/src/app/unused.phel');
        $this->write('main', '(ns app.main (:require app.lib)) (println (app.lib/version))');
        $this->assertBuilds('v1');
        self::assertFileDoesNotExist($this->directory . '/out/app/main/part.php');
        self::assertFileDoesNotExist($this->directory . '/out/app/main/part.phel');
        self::assertFileDoesNotExist($this->directory . '/out/app/unused.php');
    }

    /**
     * Only the output directory is gone, so nothing is compiled.
     */
    public function test_a_new_output_directory_is_filled_from_the_cache(): void
    {
        $this->writeLib('v1');
        $this->assertBuilds('v1');

        $this->removeDir($this->directory . '/out');
        self::assertStringContainsString('No changes detected', $this->build());
        self::assertSame("v1\n", $this->php('out/index.php'));
    }

    public function test_a_damaged_cache_file_is_compiled_again(): void
    {
        $this->writeLib('v1');
        $this->assertBuilds('v1');
        $cached = glob($this->directory . '/.phel/cache/build/compiled/*') ?: [];
        self::assertNotSame([], $cached);
        foreach ($cached as $file) {
            file_put_contents($file, '(((', FILE_APPEND);
        }

        $this->assertBuilds('v1');
    }

    /**
     * The sources are the same, but the macro comes from another file.
     */
    public function test_a_condition_that_changed_takes_the_other_part(): void
    {
        $this->writeLib('v1');
        $this->write('main', '(ns app.main (:require app.lib)) (if (php/is_file "take-other") (load "main/other") (load "main/part")) (println (text))');
        $this->write('main/other', '(in-ns app.main) (defmacro text [] "other")');
        $this->write('main/part', '(in-ns app.main) (defmacro text [] "part")');
        $this->assertBuilds('part');

        file_put_contents($this->directory . '/take-other', '');
        $this->assertBuilds('other');
        $this->assertBuilds('other');

        unlink($this->directory . '/take-other');
        $this->assertBuilds('part');
    }

    /**
     * Without its meta a definition does not say that it is a macro: not to the
     * files that are compiled after it, and not to `eval` in the app.
     */
    public function test_a_stripped_build_from_the_cache_knows_its_macros(): void
    {
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main')->withStripSymbolMeta();\n");
        $this->writeLib('v1');
        $this->write('other', '(ns app.other (:require app.lib)) (defn text [] (app.lib/version))');
        foreach (['one', 'two'] as $text) {
            $this->write('main', sprintf('(ns app.main (:require app.lib) (:require app.other)) (declare later) (load "main/part") (defn later [] "%s") (println (text) (app.other/text) (later) (eval \'(when true 1)))', $text));
            $this->assertBuilds('v1 v1 ' . $text . ' 1');
        }
    }

    private function writeLib(string $version): void
    {
        $this->write('lib', sprintf('(ns app.lib) (defmacro version [] "%s")', $version));
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->directory . '/src/app/' . $name . '.phel', $code);
    }

    private function assertBuilds(string $output, string ...$options): void
    {
        $this->build(...$options);
        self::assertSame($output . "\n", $this->php('out/index.php'));
    }

    private function build(string ...$options): string
    {
        return $this->php(dirname(__DIR__, 5) . '/bin/phel', 'build', ...$options);
    }

    private function php(string ...$arguments): string
    {
        $result = Subprocess::run([PHP_BINARY, ...$arguments], $this->directory, env: Subprocess::ownStateEnvironment());
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);

        return $result->stdout;
    }
}
