<?php

declare(strict_types=1);

namespace PhelTest\Integration\Phar;

use FilesystemIterator;
use Phar;
use PharFileInfo;
use Phel\Shared\CurrentUser;
use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function dirname;
use function extension_loaded;
use function function_exists;
use function ini_get;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;

use function substr;

use const ARRAY_FILTER_USE_KEY;

/**
 * End-to-end test that runs the built `phel.phar` against a minimal user
 * project. Guards against two regressions:
 *
 *   1. Duplicate namespace warnings caused by the same phel core file being
 *      reached via both a `..`-prefixed and a clean path string inside the PHAR.
 *   2. Cache write failures caused by the cache dir resolving to a `phar://`
 *      location (which is read-only under `phar.readonly=1`).
 *
 * The test is skipped when the PHAR has not been built, or when a file it is
 * made of changed since. Run `build/phar.sh` first to generate it.
 */
final class PharExecutionTest extends TestCase
{
    use RemoveDirTrait;

    private const string PHAR_RELATIVE_PATH = '/build/out/phel.phar';

    private string $pharPath;

    private string $tempProjectDir;

    public static function setUpBeforeClass(): void
    {
        $repoRoot = dirname(__DIR__, 4);
        $archive = $repoRoot . self::PHAR_RELATIVE_PATH;
        if (!is_file($archive)) {
            self::markTestSkipped(sprintf('phel.phar not found at %s; run build/phar.sh to generate it', $archive));
        }

        $newer = self::sourceNewerThan($archive, $repoRoot);
        if ($newer !== null) {
            $reason = sprintf('%s changed after phel.phar was built; run build/phar.sh to test it', $newer);
            // CI builds the archive right before these tests, so there it is a fault of the job.
            filter_var(getenv('CI'), FILTER_VALIDATE_BOOLEAN) ? self::fail($reason) : self::markTestSkipped($reason);
        }
    }

    protected function setUp(): void
    {
        $this->pharPath = dirname(__DIR__, 4) . self::PHAR_RELATIVE_PATH;
        $this->tempProjectDir = sys_get_temp_dir() . '/phel-phar-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempProjectDir, 0755, true);
        file_put_contents(
            $this->tempProjectDir . '/main.phel',
            "(ns local\\main)\n(println \"phar works\")\n",
        );
    }

    protected function tearDown(): void
    {
        // PHPUnit 13 runs tearDown even when setUp skipped the test (before
        // $tempProjectDir was set), so guard against the uninitialized property.
        if (isset($this->tempProjectDir) && is_dir($this->tempProjectDir)) {
            $this->removeDir($this->tempProjectDir);
        }
    }

    public function test_phar_runs_from_directory_shadowing_bundled_namespaces_without_warnings(): void
    {
        // Shadow a bundled stdlib namespace with an empty local copy so the
        // NamespaceExtractor sees the same `phel\html` namespace both inside
        // the PHAR and on disk. main.phel does not touch phel\html, so the
        // shadow is harmless for execution.
        $shadowed = $this->tempProjectDir . '/src/phel';
        mkdir($shadowed, 0755, true);
        file_put_contents($shadowed . '/html.phel', "(ns phel\\html)\n");

        $result = $this->runPhar(['run', 'main.phel']);

        self::assertSame(
            0,
            $result['exit'],
            sprintf("Non-zero exit.\nstdout:\n%s\nstderr:\n%s", $result['stdout'], $result['stderr']),
        );

        self::assertStringNotContainsString(
            'defined in multiple locations',
            $result['stderr'],
            'PHAR-bundled stdlib must not warn when the user project shadows it on disk',
        );
    }

    public function test_phar_ignores_a_vendored_phel_without_warning(): void
    {
        $vendored = $this->tempProjectDir . '/vendor/phel-lang/phel-lang';
        mkdir($vendored . '/src/phel', 0755, true);
        file_put_contents($vendored . '/phel-config.php', "<?php return ['src-dirs' => ['src/phel']];\n");
        file_put_contents($vendored . '/src/phel/core.phel', "(ns phel.core)\n(println \"vendored core loaded\")\n");

        $result = $this->runPhar(['run', 'main.phel']);

        self::assertSame(0, $result['exit'], sprintf("stdout:\n%s\nstderr:\n%s", $result['stdout'], $result['stderr']));
        self::assertStringContainsString('phar works', $result['stdout']);
        self::assertStringNotContainsString('vendored core loaded', $result['stdout']);
        self::assertStringNotContainsString('phel-lang/phel-lang', $result['stderr']);
    }

    public function test_phar_runs_scripts_and_one_liners_without_leaving_state_behind(): void
    {
        $anywhere = $this->tempProjectDir . '/anywhere';
        mkdir($anywhere);
        file_put_contents($anywhere . '/tool.phel', "(ns tool)\n(println (apply str *argv*))\n");
        // Without what `tests/bootstrap.php` sets: it moves the caches this looks for.
        $environment = ['XDG_CACHE_HOME' => $this->tempProjectDir . '/cache']
            + array_diff_key(getenv(), ['GACELA_CACHE_DIR' => '', 'PHEL_CACHE_DIR' => '']);

        foreach ([['eval', '(+ 1 2)', "3\n"], ['./tool.phel', 'a', "a\n"]] as [$command, $argument, $output]) {
            $result = Subprocess::run([PHP_BINARY, $this->pharPath, $command, $argument], $anywhere, env: $environment);

            self::assertSame($output, $result->stdout, $command . ': ' . $result->stderr);
            self::assertSame(['.', '..', 'tool.phel'], scandir($anywhere), $command);
        }
    }

    public function test_phar_runs_from_external_directory_without_warnings(): void
    {
        $result = $this->runPhar(['run', 'main.phel']);

        self::assertSame(
            0,
            $result['exit'],
            sprintf("Non-zero exit.\nstdout:\n%s\nstderr:\n%s", $result['stdout'], $result['stderr']),
        );
        self::assertStringContainsString('phar works', $result['stdout']);

        self::assertStringNotContainsString(
            'defined in multiple locations',
            $result['stderr'],
            'PHAR should not emit duplicate-namespace warnings for phel core files',
        );

        self::assertStringNotContainsString(
            'phar.readonly',
            $result['stderr'],
            'Compiled-code cache must not be written inside the (read-only) PHAR',
        );
        self::assertStringNotContainsString(
            'Phel cache: failed to write',
            $result['stderr'],
            'atomicWrite must succeed (cache dir must resolve to a writable location)',
        );
    }

    public function test_phar_init_and_test_on_fresh_project(): void
    {
        $projectDir = $this->tempProjectDir . '/fresh';
        mkdir($projectDir, 0755, true);

        $init = $this->runPharInDir($projectDir, ['init', '--no-interaction']);
        self::assertSame(
            0,
            $init['exit'],
            sprintf("phel init failed.\nstdout:\n%s\nstderr:\n%s", $init['stdout'], $init['stderr']),
        );
        self::assertFileExists($projectDir . '/phel-config.php');
        self::assertDirectoryExists($projectDir . '/src');
        self::assertDirectoryExists($projectDir . '/tests');
        self::assertFileDoesNotExist($projectDir . '/composer.json', 'a PHAR project must not require a second Phel');
        self::assertMatchesRegularExpression('/php .*phel\\.phar\\S* test/', $init['stdout']);
        self::assertStringNotContainsString('vendor/bin/phel', $init['stdout']);

        // `tests/bootstrap.php` can move the compiled files this looks at.
        $test = Subprocess::run(
            [PHP_BINARY, $this->pharPath, 'test'],
            $projectDir,
            env: array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '']),
        );
        self::assertSame(
            0,
            $test->exitCode,
            sprintf("phel test from PHAR must pass on scaffolded project.\nstdout:\n%s\nstderr:\n%s", $test->stdout, $test->stderr),
        );

        // `phel init` writes optimization level 2.
        $compiled = array_map(basename(...), glob($projectDir . '/.phel/cache/O2/compiled/*.php') ?: []);
        self::assertNotSame([], $compiled, 'the files of the project are compiled');
        self::assertSame([], preg_grep('/^phel\./', $compiled), 'a new project must not compile any of the bundled library');

        self::assertStringNotContainsString(
            'TestCommandOptions',
            $test->stderr,
            'PHAR must bundle src/php/Run/Domain/Test/ classes (classmap regression guard)',
        );
    }

    public function test_both_composer_maps_resolve_only_bundled_files(): void
    {
        $probe = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
$root = 'phar://' . $argv[1];
$loader = require $root . '/vendor/autoload.php';
$map = require $root . '/vendor/composer/autoload_classmap.php';
foreach ([$map, $loader->getClassMap()] as $classes) {
    foreach ($classes as $class => $file) {
        if (!str_starts_with($file, $root . '/') || !is_file($file)) {
            fwrite(STDERR, "$class points to $file");
            exit(1);
        }
    }
}
PHP, $this->pharPath], $this->tempProjectDir);
        self::assertSame(0, $probe->exitCode, $probe->stderr);

        $excluded = $this->runPhar(['eval', '(php/class_exists "Gacela\\\\Console\\\\Domain\\\\DtoGenerate\\\\DtoClassBuilder")']);
        self::assertSame(0, $excluded['exit']);
        self::assertSame('false', trim($excluded['stdout']));
        self::assertSame('', $excluded['stderr']);
    }

    public function test_a_phar_build_runs_after_moving_without_composer(): void
    {
        $app = $this->tempProjectDir . '/app';
        mkdir($app);
        self::assertSame(0, $this->runPharInDir($app, ['init', '--no-interaction'])['exit']);
        $build = $this->runPharInDir($app, ['build']);
        self::assertSame(0, $build['exit'], $build['stderr']);

        foreach (['json.php', 'string.php', 'test/selector.php', 'test.php'] as $file) {
            self::assertFileExists($app . '/out/phel/' . $file);
        }

        $moved = $this->tempProjectDir . '/moved';
        rename($app, $moved);
        file_put_contents($this->tempProjectDir . '/phel-config.php', '<?php throw new RuntimeException("Wrong project");');
        $run = Subprocess::run([PHP_BINARY, $moved . '/out/index.php'], $this->tempProjectDir);
        self::assertSame(0, $run->exitCode, $run->stderr);
        self::assertSame('Hello, Phel!', trim($run->stdout));

        $archives = glob($moved . '/out/phel-runtime-*.phar');
        self::assertCount(1, $archives);
        unlink($archives[0]);
        $missing = Subprocess::run([PHP_BINARY, 'out/index.php'], $moved);
        self::assertNotSame(0, $missing->exitCode);
        self::assertStringContainsString('phel build', $missing->stderr);
        self::assertStringNotContainsString('Failed to open stream', $missing->stderr);
    }

    public function test_replacing_the_archive_separates_both_opcode_caches(): void
    {
        if (!extension_loaded('Zend OPcache') || !function_exists('pcntl_exec') || ini_get('opcache.file_cache') !== '') {
            self::markTestSkipped('Requires CLI re-execution and a Phel-managed OPcache.');
        }

        $archive = $this->tempProjectDir . '/cli.phar';
        copy($this->pharPath, $archive);
        $this->pharPath = $archive;
        file_put_contents($this->tempProjectDir . '/cache_test.phel', <<<'PHEL_WRAP'
        (ns cache-test (:require phel.test :refer [deftest is]))
        (deftest cache
          (is (pos? (php/file_put_contents "worker.txt" (str (php/ini_get "opcache.file_cache") "|" (if (php/defined "PHEL_REPLACED") "new" "old"))))))
        PHEL_WRAP);
        $before = $this->opcodeCachePaths('old');
        $replace = Subprocess::run([
            PHP_BINARY, '-d', 'phar.readonly=0', '-r',
            <<<'PHP'
$p = new Phar($argv[1]);
$p['bin/phel'] = str_replace('declare(strict_types=1);', 'declare(strict_types=1); define("PHEL_REPLACED", true);', $p['bin/phel']->getContent());
PHP,
            $archive,
        ], $this->tempProjectDir);
        self::assertSame(0, $replace->exitCode, $replace->stderr);
        $after = $this->opcodeCachePaths('new');
        self::assertNotSame($before[0], $after[0]);
        self::assertNotSame($before[1], $after[1]);
        self::assertSame($after, $this->opcodeCachePaths('new'));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideTestModes(): iterable
    {
        yield 'serial' => [[]];
        yield 'parallel' => [['--parallel=2']];
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('provideTestModes')]
    public function test_bundled_reporter_preserves_assertions_and_source_locations(array $options): void
    {
        $app = $this->tempProjectDir . '/app';
        mkdir($app);
        $init = $this->runPharInDir($app, ['init', '--no-interaction']);
        self::assertSame(0, $init['exit'], $init['stderr']);

        for ($run = 0; $run < 2; ++$run) {
            $test = $this->runPharInDir($app, ['test', ...$options]);
            $output = $test['stdout'] . $test['stderr'];
            self::assertSame(0, $test['exit'], $output);
            self::assertStringNotContainsString('__invoke() on null', $output);
            self::assertMatchesRegularExpression('/Passed:\s+2\b/', $test['stdout']);
            self::assertMatchesRegularExpression('/Error:\s+0\b/', $test['stdout']);
            if ($options !== []) {
                self::assertStringContainsString('across 2 parallel worker(s)', $test['stdout']);
            }
        }

        file_put_contents($app . '/tests/failure_test.phel', <<<'PHEL'
(ns app.failure-test (:require phel.test :refer [deftest is]))
(deftest expected-failure (is (= 1 2)))
PHEL);
        $failure = $this->runPharInDir($app, ['test', ...$options]);
        self::assertSame(1, $failure['exit'], $failure['stderr']);
        self::assertStringContainsString('FAIL expected-failure (tests/failure_test.phel:2)', $failure['stdout']);
        self::assertMatchesRegularExpression('/Passed:\s+2\b/', $failure['stdout']);
        self::assertMatchesRegularExpression('/Failed:\s+1\b/', $failure['stdout']);
    }

    public function test_phar_asks_for_what_the_packed_code_needs(): void
    {
        self::assertStringContainsString(
            "}, '8.6', array(array('filter'), array('phar'), array('tokenizer'), array('zlib'), array('mbstring', 'iconv')));",
            new Phar($this->pharPath)->getStub(),
        );
    }

    public function test_phar_bundles_the_test_reporter_and_its_dependencies(): void
    {
        $archive = new Phar($this->pharPath);
        foreach (['string.php', 'test/selector.php', 'test.php'] as $file) {
            self::assertTrue(isset($archive['src/phel/' . $file]), $file);
        }
    }

    public function test_phar_stdlib_names_its_sources_inside_the_phar(): void
    {
        // The stdlib is compiled in `build/workdir` (build/phar.sh). A path to
        // it would leak the builder's home directory and, matching no bundled
        // path on the user's machine, let deprecations raised inside the
        // stdlib through to the user.
        $leaking = [];
        /** @var PharFileInfo $file */
        foreach (new RecursiveIteratorIterator(new Phar($this->pharPath)) as $file) {
            $path = (string) $file;
            if (str_contains($path, '/src/phel/') && str_ends_with($path, '.php')
                && str_contains((string) file_get_contents($path), '/build/workdir/src/phel/')) {
                $leaking[] = $path;
            }
        }

        self::assertSame([], $leaking);
    }

    public function test_phar_ships_no_warmed_gacela_cache(): void
    {
        // Gacela serves a cache that `cache:warm` wrote without checking any
        // source, until the next warm or `cache:clear`. One shipped in the
        // PHAR would answer for every user's config.
        $shipped = [];
        /** @var PharFileInfo $file */
        foreach (new RecursiveIteratorIterator(new Phar($this->pharPath)) as $file) {
            if (str_starts_with($file->getFilename(), 'gacela-')) {
                $shipped[] = (string) $file;
            }
        }

        self::assertSame([], $shipped);
    }

    public function test_phar_eval_prints_no_deprecation_from_bundled_code(): void
    {
        // A deprecated spelling inside phel.core reaches the user through the
        // stdlib that expands its macros, and the PHAR does not recognise its
        // own precompiled paths as bundled code (v1.0.0-rc1 printed three).
        $result = $this->runPhar(['eval', '(+ 1 2)']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringNotContainsString('deprecated', $result['stdout'] . $result['stderr']);
    }

    public function test_phar_lints_stdlib_without_separator_deprecations(): void
    {
        $result = $this->runPharInDir(dirname(__DIR__, 4), ['lint', '--no-cache', 'src/phel']);

        self::assertSame(0, $result['exit'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('No lint issues found.', $result['stdout']);
        self::assertStringNotContainsString('namespace separator in symbol', $result['stderr']);
    }

    public function test_phar_ships_shell_completion_scripts(): void
    {
        // Regression: the PHAR build must not exclude Symfony's
        // Resources/completion.{bash,zsh,fish} (e.g. via a `.bash`/`.zsh`/`.fish`
        // extension filter), or `phel completion <shell>` reports
        // "supported shells: ''" and tab-completion is dead for PHAR installs.
        $bash = $this->runPhar(['completion', 'bash']);
        self::assertSame(
            0,
            $bash['exit'],
            sprintf("completion bash failed.\nstdout:\n%s\nstderr:\n%s", $bash['stdout'], $bash['stderr']),
        );
        self::assertStringNotContainsString('not supported', $bash['stdout'] . $bash['stderr']);
        self::assertStringContainsString('complete', $bash['stdout']);

        $zsh = $this->runPhar(['completion', 'zsh']);
        self::assertSame(0, $zsh['exit']);
        self::assertStringContainsString('#compdef', $zsh['stdout']);
    }

    public function test_agent_install_writes_what_a_composer_install_writes(): void
    {
        $fromPhar = $this->tempProjectDir . '/from-phar';
        $fromSource = $this->tempProjectDir . '/from-source';
        mkdir($fromPhar);
        mkdir($fromSource);
        $arguments = ['agent-install', '--all', '--with-examples'];

        $install = $this->runPharInDir($fromPhar, $arguments);
        self::assertSame(0, $install['exit'], $install['stdout'] . $install['stderr']);
        $source = Subprocess::run([PHP_BINARY, dirname(__DIR__, 4) . '/bin/phel', ...$arguments], $fromSource);
        self::assertSame(0, $source->exitCode, $source->stdout . $source->stderr);

        $files = $this->filesIn($fromPhar);
        self::assertArrayHasKey('/.claude/skills/phel-lang/SKILL.md', $files);
        self::assertArrayHasKey('/.agents/examples/http-json-api/src/entry.phel', $files);
        self::assertSame($this->trackedFilesOnly($this->filesIn($fromSource)), $files);
        self::assertSame(0, $this->runPharInDir($fromPhar, ['agent-install', '--check'])['exit']);
        self::assertStringNotContainsString('phel completion', $install['stdout'], 'it completes a `phel` on PATH only');
    }

    public function test_a_template_project_works_with_the_commands_init_prints(): void
    {
        $dir = $this->tempProjectDir . '/demo';
        mkdir($dir);

        $init = $this->runPharInDir($dir, ['init', 'demo', '--template', 'http-json-api']);
        self::assertSame(0, $init['exit'], $init['stdout'] . $init['stderr']);
        self::assertMatchesRegularExpression('/php .*phel\.phar\S* test/', $init['stdout']);
        self::assertStringNotContainsString('vendor/bin/phel', $init['stdout']);

        $test = $this->runPharInDir($dir, ['test']);
        self::assertSame(0, $test['exit'], $test['stdout'] . $test['stderr']);
    }

    public function test_phar_eval_stdin(): void
    {
        $result = $this->runPharWithStdin(['eval', '-'], "(println (+ 1 2 3))\n");

        self::assertSame(
            0,
            $result['exit'],
            sprintf("phel eval - failed.\nstdout:\n%s\nstderr:\n%s", $result['stdout'], $result['stderr']),
        );
        self::assertStringContainsString('6', $result['stdout']);
    }

    public function test_the_repl_of_the_phar_has_its_helpers(): void
    {
        $input = "(require 'phel.json :as j)\n(println (j/encode [1 2]))\n(pprint {:a 1})\n(doc inc)\n(find-ns 'phel.core)\n";
        $result = $this->runPharWithStdin(['repl'], $input);

        $output = $result['stdout'] . $result['stderr'];
        self::assertStringNotContainsString('[PHEL', $output);
        foreach (["phel.json\n", '[1,2]', '{:a 1}', 'Increments `x` by one', '"phel.core"'] as $printed) {
            self::assertStringContainsString($printed, $output);
        }
    }

    public function test_the_phar_completes_names_and_keeps_what_the_session_defined(): void
    {
        $result = $this->runPhar(['eval', '(def map :mine) (println (php/implode " " (.replComplete (new Phel.Api.ApiFacade) "pprint")) map *ns*)']);

        self::assertStringContainsString('pprint pprint-str :mine user', $result['stdout'] . $result['stderr']);
    }

    public function test_phar_config_reports_the_cwd_project_root_not_the_phar_dir(): void
    {
        // Regression #2640: a PHAR must root at the user's project (the CWD),
        // not the directory the phar/binary lives in.
        file_put_contents(
            $this->tempProjectDir . '/phel-config.php',
            "<?php\n\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src']);\n",
        );

        $result = $this->runPhar(['config']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString(
            ' - project root: ' . realpath($this->tempProjectDir),
            $result['stdout'],
            'PHAR must root at the CWD project, not the phar/binary location',
        );
    }

    public function test_phar_config_walks_up_to_the_project_root_from_a_subdirectory(): void
    {
        file_put_contents(
            $this->tempProjectDir . '/phel-config.php',
            "<?php\n\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src']);\n",
        );
        $subdir = $this->tempProjectDir . '/src';
        mkdir($subdir, 0755, true);

        $result = $this->runPharInDir($subdir, ['config']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString(
            ' - project root: ' . realpath($this->tempProjectDir),
            $result['stdout'],
            'running a PHAR from a subdirectory must resolve up to the nearest phel-config.php',
        );
    }

    public function test_phar_doctor_does_not_point_to_an_unusable_phar_ini(): void
    {
        // Regression: `phel doctor`'s OPcache tip must not suggest
        // `php -c phar://…/phel.ini`, which PHP cannot load from inside a
        // PHAR. The generic tips still show; only the broken pointer is gone.
        $result = $this->runPhar(['doctor']);

        self::assertStringNotContainsString('phar://', $result['stdout']);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function projectLoaders(): iterable
    {
        yield 'default' => ['vendor', null];
        yield 'configured directory' => ['deps', null];
        yield 'named loader' => ['vendor', 'PhelDemo'];
        yield 'disabled directory' => ['', null];
    }

    #[DataProvider('projectLoaders')]
    public function test_phar_uses_the_configured_project_autoloader(string $vendor, ?string $suffix): void
    {
        $src = $this->tempProjectDir . '/src';
        mkdir($src);
        file_put_contents($src . '/Sample.php', '<?php namespace Host; final class Sample {public static function get(): int {return 42;}}');
        file_put_contents(
            $this->tempProjectDir . '/phel-config.php',
            "<?php return new \\Phel\\Config\\PhelConfig()->withVendorDir('{$vendor}')->withMainPhelNamespace('app.main')->withBuildDestDir('dist/app');",
        );
        $config = ['vendor-dir' => $vendor === '' ? 'vendor' : $vendor];
        if ($suffix !== null) {
            $config['autoloader-suffix'] = $suffix;
        }

        file_put_contents($this->tempProjectDir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Host\\' => 'src/']],
            'config' => $config,
        ], JSON_THROW_ON_ERROR));
        $dump = Subprocess::run(['composer', 'dump-autoload', '--no-plugins', '--no-scripts'], $this->tempProjectDir);
        self::assertSame(0, $dump->exitCode, $dump->stderr);

        if ($vendor === '') {
            $eval = $this->runPharInDir($src, ['eval', '(php/class_exists "Host\\\\Sample")']);
            self::assertSame(0, $eval['exit'], $eval['stderr']);
            self::assertSame('false', trim($eval['stdout']));
            self::assertStringContainsString('Project vendor directory: disabled', $this->runPharInDir($src, ['doctor'])['stdout']);
            return;
        }

        $eval = $this->runPharInDir($src, ['eval', '(Host.Sample/get)']);
        self::assertSame(0, $eval['exit'], $eval['stderr']);
        self::assertSame('42', trim($eval['stdout']));
        $doctor = $this->runPharInDir($src, ['doctor']);
        self::assertStringContainsString("{$vendor}/autoload.php loaded", $doctor['stdout']);

        if ($vendor === 'deps') {
            file_put_contents($src . '/main.phel', "(ns app.main)\n(println (Host.Sample/get))\n");
            $build = $this->runPhar(['build']);
            self::assertSame(0, $build['exit'], $build['stderr']);
            $run = Subprocess::run([PHP_BINARY, '../dist/app/index.php'], $src);
            self::assertSame(0, $run->exitCode, $run->stderr);
            self::assertSame('42', trim($run->stdout));
        }
    }

    public function test_project_startup_cannot_silently_replace_a_bundled_class(): void
    {
        $root = $this->tempProjectDir;
        file_put_contents($root . '/RouteNotFoundException.php', <<<'PHP'
<?php namespace Symfony\Component\Routing\Exception;
final class RouteNotFoundException extends \RuntimeException {}
PHP);
        file_put_contents($root . '/startup.php', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/starts', '1', FILE_APPEND);
class_exists(\Symfony\Component\Routing\Exception\RouteNotFoundException::class);
PHP);
        $probe = '(.getFileName (ReflectionClass. "Symfony\\\\Component\\\\Routing\\\\Exception\\\\RouteNotFoundException"))';
        foreach ([true, false] as $prepend) {
            file_put_contents($root . '/composer.json', json_encode([
                'autoload' => [
                    'files' => ['startup.php'],
                    'psr-4' => ['Symfony\\Component\\Routing\\Exception\\' => './'],
                ],
                'config' => ['prepend-autoloader' => $prepend],
            ], JSON_THROW_ON_ERROR));
            $dump = Subprocess::run(['composer', 'dump-autoload', '--no-plugins', '--no-scripts'], $root);
            self::assertSame(0, $dump->exitCode, $dump->stderr);
            $eval = $this->runPhar(['eval', $probe]);
            self::assertSame(0, $eval['exit'], $eval['stderr']);
            if ($prepend) {
                self::assertStringNotContainsString('phar://', $eval['stdout']);
                self::assertStringContainsString('RouteNotFoundException', $eval['stderr']);
                self::assertStringContainsString('composer config prepend-autoloader false', $eval['stderr']);
                self::assertStringContainsString('composer dump-autoload', $eval['stderr']);
                $doctor = $this->runPhar(['doctor']);
                self::assertStringContainsString('RouteNotFoundException', $doctor['stderr']);
            } else {
                self::assertStringContainsString('phar://', $eval['stdout']);
                self::assertStringNotContainsString('RouteNotFoundException', $eval['stderr']);
            }
        }

        self::assertSame('111', file_get_contents($root . '/starts'));

        file_put_contents($root . '/startup.php', <<<'PHP'
<?php class_alias(RuntimeException::class, \Symfony\Component\Routing\Exception\RouteNotFoundException::class);
PHP);
        $alias = $this->runPhar(['eval', '(+ 1 2)']);
        self::assertSame('3', trim($alias['stdout']));
        self::assertStringContainsString('RouteNotFoundException', $alias['stderr']);
        self::assertStringContainsString('autoload.files', $alias['stderr']);
    }

    public function test_phar_doctor_reports_the_install_and_vendored_libraries(): void
    {
        $vendor = $this->tempProjectDir . '/vendor';
        mkdir($vendor . '/acme/lib/src', 0755, true);
        mkdir($vendor . '/phel-lang/phel-lang/src/phel', 0755, true);
        mkdir($vendor . '/composer', 0755, true);
        file_put_contents($vendor . '/acme/lib/phel-config.php', "<?php return ['src-dirs' => ['src']];\n");
        file_put_contents($vendor . '/phel-lang/phel-lang/phel-config.php', "<?php return ['src-dirs' => ['src/phel']];\n");
        file_put_contents(
            $vendor . '/composer/installed.json',
            '{"packages":[{"name":"acme/lib","version":"1.0.0"},{"name":"phel-lang/phel-lang","version":"v0.1.0"},{"name":"symfony/console","version":"v2.0.0"}]}',
        );

        $result = $this->runPhar(['doctor']);

        self::assertSame(0, $result['exit'], sprintf("stdout:\n%s\nstderr:\n%s", $result['stdout'], $result['stderr']));
        self::assertStringContainsString(sprintf('from phel.phar (%s)', $this->pharPath), $result['stdout']);
        self::assertStringContainsString('- acme/lib (vendor/acme/lib/src)', $result['stdout']);
        self::assertStringContainsString('vendor/ also holds phel-lang/phel-lang 0.1.0', $result['stdout']);
        self::assertStringNotContainsString('- phel-lang/phel-lang (', $result['stdout']);
        self::assertMatchesRegularExpression('#symfony/console 2\.0\.0 in vendor/ differs from the \S+ bundled in phel\.phar#', $result['stdout']);
    }

    public function test_phar_reports_a_broken_config_file_cleanly(): void
    {
        // A phel-config.php that does not return a PhelConfig must produce the
        // actionable message and a clean exit 1 — not an uncaught-fatal dump.
        file_put_contents(
            $this->tempProjectDir . '/phel-config.php',
            "<?php\n\nreturn 'not a config';\n",
        );

        $result = $this->runPhar(['config']);
        $combined = $result['stdout'] . $result['stderr'];

        self::assertSame(1, $result['exit'], 'a broken config must exit 1, not 255');
        self::assertStringContainsString('phel-config.php', $combined);
        self::assertStringContainsString('must `return` a PhelConfig', $combined);
        // No raw PHP fatal / stack-trace noise.
        self::assertStringNotContainsString('Uncaught', $combined);
        self::assertStringNotContainsString('Stack trace', $combined);
    }

    /**
     * PHP reads a class of a running PHAR from its path. Once the file there is
     * another one, loading a class fails, so nothing may load after the swap.
     */
    public function test_replacing_the_running_archive_ends_cleanly(): void
    {
        $phar = $this->tempProjectDir . '/phel.phar';
        $earlier = '<?php echo "Phel v0.0.1\n";';
        copy($this->pharPath, $phar);
        file_put_contents($phar . '.old', $earlier);

        $result = Subprocess::run([PHP_BINARY, $phar, 'self-update', '--rollback'], $this->tempProjectDir);

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertStringEndsWith(" to v0.0.1.\n", $result->stdout);
        self::assertSame('', $result->stderr);
        self::assertSame($earlier, file_get_contents($phar));
    }

    /**
     * The archive reads the version of the other one from its output, and what
     * the environment says about output reaches both.
     *
     * @param list<string>          $options
     * @param array<string, string> $env
     */
    #[DataProvider('provideOutputSettings')]
    public function test_replacing_the_running_archive_works_with_any_output_setting(array $options, array $env, string $printed): void
    {
        $phar = $this->tempProjectDir . '/phel.phar';
        copy($this->pharPath, $phar);
        copy($this->pharPath, $phar . '.old');

        $result = Subprocess::run(
            [PHP_BINARY, $phar, 'self-update', '--rollback', ...$options],
            $this->tempProjectDir,
            env: $env + getenv(),
        );

        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertMatchesRegularExpression($printed, $result->stdout);
        self::assertFileDoesNotExist($phar . '.old');
    }

    public static function provideOutputSettings(): iterable
    {
        yield 'colours forced' => [[], ['FORCE_COLOR' => '1'], '/^Went back from Phel v/'];
        yield 'quiet' => [['-q'], [], '/^$/'];
    }

    public function test_an_archive_that_cannot_be_replaced_stays_and_says_so(): void
    {
        if (CurrentUser::id() === 0) {
            self::markTestSkipped('The permission does not bind root.');
        }

        $dir = $this->tempProjectDir . '/bin';
        mkdir($dir);
        copy($this->pharPath, $dir . '/phel.phar');
        file_put_contents($dir . '/phel.phar.old', '<?php echo "Phel v0.0.1\n";');
        chmod($dir, 0o555);

        $result = Subprocess::run([PHP_BINARY, $dir . '/phel.phar', 'self-update', '--rollback'], $this->tempProjectDir);
        chmod($dir, 0o755);

        self::assertSame(1, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame('', $result->stdout);
        self::assertStringEndsWith("phel.phar.old: move it there yourself.\n", $result->stderr);
        self::assertFileEquals($this->pharPath, $dir . '/phel.phar');
    }

    /**
     * Without what working in an example leaves in a checkout.
     *
     * @param array<string, string> $files what a source install wrote, by path
     *
     * @return array<string, string>
     */
    private function trackedFilesOnly(array $files): array
    {
        $listing = Subprocess::run(['git', 'ls-files', '--', 'resources/agents'], dirname(__DIR__, 4));
        self::assertSame(0, $listing->exitCode, $listing->stderr);
        $tracked = array_flip(explode("\n", str_replace('resources/agents/', '/.agents/', $listing->stdout)));

        return array_filter(
            $files,
            static fn(string $path): bool => !str_starts_with($path, '/.agents/') || isset($tracked[$path]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return array<string, string> hash by path, without the state Phel keeps in `.phel/`
     */
    private function filesIn(string $dir): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr((string) $file, strlen($dir));
            if (!str_contains($relative, '/.phel/') && !str_ends_with($relative, '/.phel-agent-manifest.json')) {
                $files[$relative] = (string) md5_file((string) $file);
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * @return array{string, string}
     */
    private function opcodeCachePaths(string $expected): array
    {
        $cli = Subprocess::run(
            [PHP_BINARY, $this->pharPath, 'eval', '(str (php/ini_get "opcache.file_cache") "|" (if (php/defined "PHEL_REPLACED") "new" "old"))'],
            $this->tempProjectDir,
            env: ['PHEL_OPCACHE_REEXEC' => '1', 'PHEL_NO_OPCACHE_REEXEC' => '0'] + getenv(),
        );
        self::assertSame(0, $cli->exitCode, $cli->stderr);
        $test = Subprocess::run([PHP_BINARY, $this->pharPath, 'test', '--parallel=2', 'cache_test.phel'], $this->tempProjectDir);
        self::assertSame(0, $test->exitCode, $test->stderr . $test->stdout);
        $worker = $this->tempProjectDir . '/worker.txt';
        $workerPath = (string) file_get_contents($worker);
        unlink($worker);
        [$cliPath, $cliMarker] = explode('|', trim(trim($cli->stdout), '"'));
        [$workerPath, $workerMarker] = explode('|', $workerPath);
        self::assertSame($expected, $cliMarker);
        self::assertSame($expected, $workerMarker);
        self::assertNotSame('', $workerPath);
        self::assertNotSame('', $cliPath);
        return [$cliPath, $workerPath];
    }

    /**
     * An old archive fails on whatever changed since, which says nothing about
     * the code. The files here are the ones that decide what the archive does:
     * `build/phar.sh` packs tracked files only, and no agent notes.
     */
    private static function sourceNewerThan(string $archive, string $repoRoot): ?string
    {
        $built = filemtime($archive);
        $sources = Subprocess::run(
            [
                'git', 'ls-files', '--',
                'bin', 'resources', 'src', 'build/*.php', 'build/*.sh',
                'composer.json', 'composer.lock', 'phel-config.php', 'phel.ini',
                ':(exclude,glob)src/**/AGENTS.md',
            ],
            $repoRoot,
        );

        return array_find(
            explode("\n", trim($sources->stdout)),
            static fn(string $file): bool => is_file($repoRoot . '/' . $file) && filemtime($repoRoot . '/' . $file) > $built,
        );
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runPhar(array $args): array
    {
        return $this->runPharInDir($this->tempProjectDir, $args);
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runPharInDir(string $cwd, array $args): array
    {
        $cmd = sprintf(
            '%s %s',
            escapeshellarg($this->pharPath),
            implode(' ', array_map(escapeshellarg(...), $args)),
        );

        $process = Subprocess::run($cmd, $cwd);

        return ['exit' => $process->exitCode, 'stdout' => $process->stdout, 'stderr' => $process->stderr];
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runPharWithStdin(array $args, string $stdin): array
    {
        $cmd = sprintf(
            '%s %s',
            escapeshellarg($this->pharPath),
            implode(' ', array_map(escapeshellarg(...), $args)),
        );

        $process = Subprocess::run($cmd, $this->tempProjectDir, $stdin);

        return ['exit' => $process->exitCode, 'stdout' => $process->stdout, 'stderr' => $process->stderr];
    }

}
