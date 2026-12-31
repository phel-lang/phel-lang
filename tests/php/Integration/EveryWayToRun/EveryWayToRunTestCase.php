<?php

declare(strict_types=1);

namespace PhelTest\Integration\EveryWayToRun;

use FilesystemIterator;
use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function array_fill_keys;
use function array_keys;
use function basename;
use function bin2hex;
use function copy;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function str_contains;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function var_export;

use const PHP_BINARY;

/**
 * One program gives one result: with `phel run`, from its cache, as a built app,
 * and at each optimization level. Each directory in `programs/` is a project:
 *
 * - `src/`, with the main namespace `app.main`. The files end in `.phel.txt`:
 *   a scan of `tests/` would take them for one project.
 * - `expected.txt`: what it prints. Or `expected-error.txt`: a part of the
 *   report with which it has to stop, in the build or later.
 * - `edit/` and `expected-after-edit.txt`: files that replace those in `src/`
 *   once the program ran, and what it prints then.
 * - `config.php`: a function that changes the configuration.
 */
abstract class EveryWayToRunTestCase extends TestCase
{
    use RemoveDirTrait;

    private const string PROGRAMS = __DIR__ . '/programs';

    private string $program;

    private string $directory;

    private string $level;

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            $this->removeDir($this->directory);
        }
    }

    #[DataProvider('providePrograms')]
    public function test_a_program_gives_the_same_result_every_way(string $name, string $level): void
    {
        $this->program = self::PROGRAMS . '/' . $name;
        $this->level = $level;
        $this->createProject();

        $error = $this->expectation('expected-error.txt');
        if ($error !== null) {
            $this->assertEveryWayStopsWith(trim($error));

            return;
        }

        $expected = (string) $this->expectation('expected.txt');
        $this->assertEveryWayPrints($expected, [
            'phel run' => $this->phel('run', 'src/main.phel', 'one', 'two'),
            'phel run, from the cache' => $this->phel('run', 'src/main.phel', 'one', 'two'),
        ]);

        // The first build comes after the edit: it finds the cache of the old code.
        $edited = $this->expectation('expected-after-edit.txt');
        if ($edited !== null) {
            $this->copyFiles($this->program . '/edit', $this->directory . '/src');
            $this->assertEveryWayPrints($edited, [
                'built app, after an edit' => $this->builtApp(),
                'phel run, after an edit' => $this->phel('run', 'src/main.phel', 'one', 'two'),
            ]);
            $this->copyFiles($this->program . '/src', $this->directory . '/src');
        }

        $this->assertEveryWayPrints($expected, [
            'built app' => $this->builtApp(),
            'phel run, after the build' => $this->phel('run', 'src/main.phel', 'one', 'two'),
        ]);

        self::assertStringContainsString('No changes detected', $this->phel('build')->stdout, 'the cache takes part');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePrograms(): iterable
    {
        foreach ((array) glob(self::PROGRAMS . '/*', GLOB_ONLYDIR) as $directory) {
            $name = basename((string) $directory);
            foreach (['0', '2'] as $level) {
                yield sprintf('%s at level %s', $name, $level) => [$name, $level];
            }
        }
    }

    /**
     * The `phel` that runs and builds the programs.
     */
    abstract protected function launcher(): string;

    /**
     * @param array<string, Subprocess> $results by the way to run
     */
    private function assertEveryWayPrints(string $expected, array $results): void
    {
        $printed = [];
        foreach ($results as $way => $result) {
            $printed[$way] = ['exit code' => $result->exitCode, 'stdout' => $result->stdout, 'stderr' => $result->stderr];
        }

        self::assertSame(
            array_fill_keys(array_keys($results), ['exit code' => 0, 'stdout' => $expected, 'stderr' => '']),
            $printed,
        );
    }

    private function assertEveryWayStopsWith(string $error): void
    {
        $results = [
            'phel run' => $this->phel('run', 'src/main.phel'),
            'phel run, again' => $this->phel('run', 'src/main.phel'),
            'built app' => $this->builtApp(),
            'phel run, after the build' => $this->phel('run', 'src/main.phel'),
        ];

        $stopped = [];
        foreach ($results as $way => $result) {
            $report = $result->stdout . $result->stderr;
            $stopped[$way] = $result->exitCode !== 0 && str_contains($report, $error)
                ? $error
                : sprintf("exit code %d\n%s", $result->exitCode, $report);
        }

        self::assertSame(array_fill_keys(array_keys($results), $error), $stopped);
    }

    /**
     * What the app prints, or the build when it fails.
     */
    private function builtApp(): Subprocess
    {
        $build = $this->phel('build');

        return $build->exitCode === 0 ? $this->php('out/index.php', 'one', 'two') : $build;
    }

    private function phel(string ...$arguments): Subprocess
    {
        return $this->php($this->launcher(), ...$arguments);
    }

    private function php(string ...$arguments): Subprocess
    {
        return Subprocess::run(
            // An error of a built app shows with any php.ini.
            [PHP_BINARY, '-d', 'display_errors=1', ...$arguments],
            $this->directory,
            env: [...Subprocess::ownStateEnvironment(), 'PHEL_OPTIMIZATION_LEVEL' => $this->level],
        );
    }

    private function createProject(): void
    {
        $directory = sys_get_temp_dir() . '/phel-every-way-' . bin2hex(random_bytes(6));
        mkdir($directory . '/vendor', 0o700, true);
        $this->directory = (string) realpath($directory);

        $this->copyFiles($this->program . '/src', $this->directory . '/src');
        file_put_contents(
            $this->directory . '/vendor/autoload.php',
            sprintf('<?php return require %s;', var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true)),
        );
        $change = is_file($this->program . '/config.php') ? sprintf('(require %s)', var_export($this->program . '/config.php', true)) : '';
        file_put_contents($this->directory . '/phel-config.php', sprintf(
            "<?php\nreturn %s((new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([])->withMainPhelNamespace('app.main'));\n",
            $change,
        ));
    }

    private function expectation(string $file): ?string
    {
        $path = $this->program . '/' . $file;

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    private function copyFiles(string $from, string $to): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $file) {
            $target = $to . substr((string) $file, strlen($from), -strlen('.txt'));
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o700, true);
            }

            copy((string) $file, $target);
        }
    }
}
