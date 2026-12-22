<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Command;

use Phel\Build\Infrastructure\Command\BuildCommand;
use Phel\Shared\OptimizationLevel;
use PhelTest\Integration\Util\DirectoryUtil;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;

use function dirname;
use function escapeshellarg;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function getenv;
use function ob_end_clean;
use function ob_start;
use function rename;
use function rewind;
use function shell_exec;
use function sprintf;
use function stream_get_contents;
use function trim;

use const FILE_APPEND;

/**
 * End-to-end guarantees for `bin/phel build` when a namespace is split
 * across multiple files with `(load ...)` / `(in-ns ...)`.
 *
 * Fixture tree under `src-load-e2e/`:
 *   loade2e/core.phel            ; primary, loads the two secondaries
 *   loade2e/core/util.phel       ; (in-ns loade2e\core), defines format-name
 *   loade2e/core/greet.phel      ; (in-ns loade2e\core), defines greet (uses format-name)
 */
final class BuildCommandLoadE2ETest extends TestCase
{
    private const string DEST_DIR = 'out-load-e2e';

    private BuildCommandWorkspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = new BuildCommandWorkspace('load-e2e');
        $this->workspace
            ->import('phel-config-load-e2e.php')
            ->import('src-load-e2e');
        // The compile-code cache persists across separate-process phpunit
        // tests via the shared system tmp dir; wipe it so each test starts
        // from a guaranteed cold state.
        DirectoryUtil::removeDir(sys_get_temp_dir() . '/phel');
    }

    protected function tearDown(): void
    {
        $this->workspace->remove();
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_build_compiles_every_loaded_sub_file(): void
    {
        $this->runBuild();

        self::assertFileExists($this->destDir() . '/loade2e/core.php');
        self::assertFileExists($this->destDir() . '/loade2e/core/util.php');
        self::assertFileExists($this->destDir() . '/loade2e/core/greet.php');
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_built_artifact_does_not_bake_absolute_require_paths(): void
    {
        $this->runBuild();

        $srcDir = $this->srcDir();
        $forbidden = [
            'require ' . var_export($srcDir, true),
            'require_once ' . var_export($srcDir, true),
            "require '" . $srcDir,
            "require_once '" . $srcDir,
            'require "' . $srcDir,
            'require_once "' . $srcDir,
        ];

        foreach ($this->workspace->compiledPhpFiles(self::DEST_DIR) as $file) {
            $content = (string) file_get_contents($file);
            foreach ($forbidden as $pattern) {
                self::assertStringNotContainsString(
                    $pattern,
                    $content,
                    sprintf('Compiled artifact %s bakes a runtime require of the source tree; the artifact would not run outside the build machine.', $file),
                );
            }
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_built_artifact_omits_absolute_source_paths(): void
    {
        $this->runBuild();
        $paths = [$this->workspace->root(), dirname(__DIR__, 5) . '/src/phel'];

        foreach ($this->workspace->compiledPhpFiles(self::DEST_DIR) as $file) {
            $content = (string) file_get_contents($file);
            foreach ($paths as $path) {
                self::assertStringNotContainsString($path, $content, $file);
                self::assertStringNotContainsString(str_replace('\\', '\\\\', $path), $content, $file);
            }
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_built_main_runs_without_the_source_tree(): void
    {
        $this->runBuild();

        $this->hideSrcDir();

        $runner = $this->writeRunner();
        $output = trim((string) shell_exec('php ' . escapeshellarg($runner) . ' 2>&1'));

        self::assertStringContainsString('>> Hello, world!', $output);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_cached_rebuild_still_works(): void
    {
        $this->runBuild();
        // Second build: cache hits for every sub-file, output must still be consistent.
        $this->runBuild(noCache: false);

        self::assertFileExists($this->destDir() . '/loade2e/core.php');
        self::assertFileExists($this->destDir() . '/loade2e/core/util.php');
        self::assertFileExists($this->destDir() . '/loade2e/core/greet.php');
    }

    /**
     * The namespace that loads the file compiles it, not the build itself.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_the_level_of_the_command_line_reaches_a_loaded_file(): void
    {
        file_put_contents(
            $this->srcDir() . '/loade2e/core/util.phel',
            "\n(defn add2 [a b] (+ a b))\n(def folded (add2 1 2))\n",
            FILE_APPEND,
        );
        $folded = '/"folded",\s+3,/';
        $environment = getenv(OptimizationLevel::PIN_ENV);

        $this->runBuild(options: ['--optimization-level' => '0']);
        self::assertDoesNotMatchRegularExpression($folded, $this->builtLoadedFile());

        $this->runBuild(options: ['--optimization-level' => '2']);
        self::assertMatchesRegularExpression($folded, $this->builtLoadedFile());

        self::assertSame($environment, getenv(OptimizationLevel::PIN_ENV), 'the level holds for one build only');
    }

    private function builtLoadedFile(): string
    {
        return (string) file_get_contents($this->destDir() . '/loade2e/core/util.php');
    }

    private function writeRunner(): string
    {
        return $this->workspace->writeRunner(self::DEST_DIR, 'loade2e/core.php');
    }

    /**
     * @param array<string, string> $options
     */
    private function runBuild(bool $noCache = true, array $options = []): void
    {
        $this->workspace->bootstrapGacela('phel-config-load-e2e.php');

        $args = ['--no-source-map' => true, ...$options];
        if ($noCache) {
            $args['--no-cache'] = true;
        }

        ob_start();
        $output = new StreamOutput(fopen('php://memory', 'w+') ?: throw new RuntimeException('Cannot open memory stream'));
        $exit = new BuildCommand()->run(new ArrayInput($args), $output);
        ob_end_clean();

        if ($exit !== 0) {
            rewind($output->getStream());
            self::fail('Build command failed (exit=' . $exit . "):\n" . stream_get_contents($output->getStream()));
        }
    }

    private function hideSrcDir(): void
    {
        if (is_dir($this->srcDir())) {
            rename($this->srcDir(), $this->srcDir() . '.bak');
        }
    }

    private function destDir(): string
    {
        return $this->workspace->path(self::DEST_DIR);
    }

    private function srcDir(): string
    {
        return $this->workspace->path('src-load-e2e');
    }
}
