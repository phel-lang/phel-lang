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
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rename;
use function sprintf;
use function symlink;
use function sys_get_temp_dir;
use function var_export;

use const PHP_BINARY;

/**
 * A built app finds each file that `phel run` finds with `(load ...)`, or it is
 * not built.
 */
final class BuiltAppLoadsTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-app-loads-' . bin2hex(random_bytes(6));
        $this->write('vendor/autoload.php', sprintf('<?php return require %s;', var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true)));
        $this->configure('');
        SharedCompiledLibrary::copyTo($this->directory . '/.phel/cache');
    }

    protected function tearDown(): void
    {
        SharedCompiledLibrary::keepFrom($this->directory . '/.phel/cache');
        $this->removeDir($this->directory);
    }

    public function test_it_finds_what_the_loaded_files_load(): void
    {
        $this->write('src/main.phel', '(ns app.main) (load "main/a") (load "x/one") (load "y/one") (println below root (x) (y) (late))');
        $this->write('src/main/a.phel', '(in-ns app.main) (load "main/below") (load "/shared/root") (declare later) (defn late [] (load "main/later") (later))');
        $this->write('src/main/below.phel', '(in-ns app.main) (def below "below")');
        $this->write('src/main/later.phel', '(in-ns app.main) (defn later [] "later")');
        $this->write('src/shared/root.phel', '(in-ns app.main) (def root "root")');
        foreach (['x', 'y'] as $name) {
            $this->write(sprintf('src/%s/one.phel', $name), sprintf('(in-ns app.main) (load "beside") (defn %s [] beside-%1$s)', $name));
            $this->write(sprintf('src/%s/beside.phel', $name), sprintf('(in-ns app.main) (def beside-%s "%1$s")', $name));
        }

        self::assertSame("below root x y later\n", $this->php($this->phel(), 'run', 'src/main.phel'));
        $this->php($this->phel(), 'build');
        self::assertSame("below root x y later\n", $this->php('out/index.php'));

        rename($this->directory . '/src', $this->directory . '/gone');
        rename($this->directory . '/out', $this->directory . '/moved');
        self::assertSame("below root x y later\n", $this->php('moved/index.php'));
    }

    /**
     * The scan of the sources has other names for these files.
     */
    public function test_it_finds_a_file_by_the_name_in_the_load(): void
    {
        $this->write('src/main/linked.phel', '(in-ns app.main) (def linked "linked")');
        if (!@symlink('linked.phel', $this->directory . '/src/main/link.phel')) {
            self::markTestSkipped('No permission to create links.');
        }

        $this->write('src/main/letters.phel', '(in-ns app.main) (def letters "letters")');
        $name = is_file($this->directory . '/src/MAIN/LETTERS.phel') ? 'MAIN/LETTERS' : 'main/letters';
        $this->write('src/main.phel', sprintf('(ns app.main) (load "main/link") (load "%s") (println linked letters)', $name));

        $this->php($this->phel(), 'build');

        self::assertSame("linked letters\n", $this->php('out/index.php'));
    }

    public function test_a_loaded_file_that_stops_with_an_error_is_not_left_out_silently(): void
    {
        $this->write('src/main.phel', '(ns app.main) (try (load "main/part") (catch \Throwable e nil)) (println "without the part")');
        $this->write('src/main/part.phel', '(in-ns app.main) (throw (\Exception. "no such extension"))');

        $build = $this->execute($this->phel(), 'build');
        self::assertNotSame(0, $build->exitCode);
        self::assertStringContainsString('Cannot build app.main', $build->stdout . $build->stderr);
        self::assertStringContainsString('src/main/part.phel', $build->stdout . $build->stderr);

        $this->configure("->withIgnoreWhenBuilding(['src/main/part.phel'])");
        $this->php($this->phel(), 'build');
        self::assertSame("without the part\n", $this->php('out/index.php'));
    }

    /**
     * It would compile in production, or stop where the sources are not there.
     */
    public function test_it_does_not_run_the_sources_beside_it(): void
    {
        $this->configure("->withIgnoreWhenBuilding(['src/main/dev.phel'])");
        $this->write('src/main.phel', '(ns app.main) (try (load "main/dev") (catch \Throwable e (println (.getMessage e))))');
        $this->write('src/main/dev.phel', '(in-ns app.main) (println "a source")');

        $this->php($this->phel(), 'build');

        self::assertSame("Cannot locate main/dev for (load ...)\n", $this->php('out/index.php'));
    }

    private function configure(string $more): void
    {
        $this->write('phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main'){$more};\n");
    }

    private function phel(): string
    {
        return dirname(__DIR__, 5) . '/bin/phel';
    }

    private function php(string ...$arguments): string
    {
        $result = $this->execute(...$arguments);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);

        return $result->stdout;
    }

    private function execute(string ...$arguments): Subprocess
    {
        return Subprocess::run([PHP_BINARY, ...$arguments], $this->directory, env: Subprocess::ownStateEnvironment());
    }

    private function write(string $path, string $content): void
    {
        $file = $this->directory . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o755, true);
        }

        file_put_contents($file, $content);
    }
}
