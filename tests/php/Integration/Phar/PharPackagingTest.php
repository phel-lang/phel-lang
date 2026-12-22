<?php

declare(strict_types=1);

namespace PhelTest\Integration\Phar;

use Phar;
use Phel\Shared\VersionFinder;
use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveIteratorIterator;

use function dirname;
use function json_encode;
use function sprintf;
use function strlen;
use function substr_count;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_VERSION;

final class PharPackagingTest extends TestCase
{
    use RemoveDirTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phel-packaging-' . bin2hex(random_bytes(6));
        foreach (['build', 'bin', 'src/phel', 'stubs'] as $directory) {
            mkdir($this->root . '/' . $directory, 0755, true);
        }

        foreach (['phar.sh', 'build-phar.php'] as $file) {
            copy(dirname(__DIR__, 4) . '/build/' . $file, $this->root . '/build/' . $file);
        }

        file_put_contents($this->root . '/composer.json', '{"autoload":{"exclude-from-classmap":["/local/"]}}');
        file_put_contents($this->root . '/composer.lock', '{}');
        file_put_contents($this->root . '/runtime.txt', 'tracked original');
        file_put_contents($this->root . '/src/phel/core.phel', '');
        file_put_contents($this->root . '/bin/phel', '<?php');
        mkdir($this->root . '/src/php/Shared', 0755, true);
        copy(dirname(__DIR__, 4) . '/src/php/Shared/VersionFinder.php', $this->root . '/src/php/Shared/VersionFinder.php');
        file_put_contents($this->root . '/stubs/composer', <<<'BASH'
            #!/usr/bin/env bash
            if [[ "$1" == --version ]]; then
                echo 'Composer version 2.11.4 2026-12-09 16:36:26'
                exit
            fi
            mkdir -p vendor
            cp composer.json vendor/build-config.txt
            printf '<?php' > vendor/autoload.php
            if [[ "$1" == install ]]; then
                printf '%s' "${COMPOSER_ROOT_VERSION-unset}" > vendor/root-version.txt
            fi

            BASH);
        chmod($this->root . '/stubs/composer', 0755);
        $this->command(['git', 'init', '--quiet']);
        $this->command(['git', 'add', 'build', 'bin', 'src', 'composer.json', 'composer.lock', 'runtime.txt']);
        $this->command(['git', '-c', 'user.name=Packaging test', '-c', 'user.email=packaging@example.test', 'commit', '--quiet', '-m', 'fixture']);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_untracked_files_are_excluded_without_discarding_tracked_working_edits(): void
    {
        file_put_contents($this->root . '/secret.txt', 'must not ship');
        file_put_contents($this->root . '/runtime.txt', 'tracked working edit');
        $this->build();

        $phar = new Phar($this->root . '/build/out/phel.phar');
        self::assertFalse(isset($phar['secret.txt']));
        self::assertSame('tracked working edit', $phar['runtime.txt']->getContent());
        self::assertTrue(isset($phar['vendor/autoload.php']));
    }

    public function test_archive_entries_use_the_source_epoch(): void
    {
        $this->build();

        $phar = new Phar($this->root . '/build/out/phel.phar');
        foreach (new RecursiveIteratorIterator($phar) as $entry) {
            self::assertSame(1700000000, $entry->getMTime(), $entry->getPathname());
        }
    }

    /**
     * PHP adds a byte to a manifest whose length starts with a line break, so
     * one file more or less can change how the archive has to be read.
     */
    #[DataProvider('manifestLengths')]
    public function test_a_manifest_length_near_a_line_break_builds(int $firstByte, int $writtenByte): void
    {
        $this->build();
        $path = $this->root . '/build/out/phel.phar';
        $length = $this->manifestLength($path);

        // One more entry takes 28 bytes and its name.
        $nameLength = ($firstByte - $length - 28) % 256;
        $nameLength += $nameLength < 1 ? 256 : 0;
        $name = str_repeat('a', $nameLength);
        if ($nameLength > 200) {
            $name[100] = '/';
            mkdir($this->root . '/' . dirname($name));
        }

        file_put_contents($this->root . '/' . $name, 'padding');
        $this->command(['git', 'add', $name]);
        $this->build();

        self::assertSame($writtenByte, $this->manifestLength($path) & 0xFF);
        self::assertContains($name, $this->manifestPaths($path));
    }

    /**
     * The length the archive needs, and the one PHP writes.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function manifestLengths(): iterable
    {
        yield 'line feed, padded' => [0x0A, 0x0B];
        yield 'one more, as long as the padded one' => [0x0B, 0x0B];
        yield 'carriage return, padded' => [0x0D, 0x0E];
        yield 'one more than a carriage return' => [0x0E, 0x0E];
    }

    public function test_repeated_builds_are_byte_identical(): void
    {
        $this->build();
        $firstHash = hash_file('sha256', $this->root . '/build/out/phel.phar');
        sleep(1);
        touch($this->root . '/runtime.txt', 1800000000);
        $this->build();

        self::assertSame($firstHash, hash_file('sha256', $this->root . '/build/out/phel.phar'));
    }

    public function test_equivalent_trees_created_in_reverse_orders_have_identical_canonical_archives(): void
    {
        $compiler = <<<'PHP'
            <?php
            $files = ['core', 'core/z', 'core/a'];
            if (getenv('FIXTURE_REVERSE') === '1') {
                $files = array_reverse($files);
            }
            foreach ($files as $file) {
                $target = dirname(__DIR__) . '/out/phel/' . $file;
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0755, true);
                }
                file_put_contents($target . '.phel', $file);
                file_put_contents($target . '.php', '<?php /* ' . $file . ' */');
            }
            PHP;
        $files = [
            'vendor/z/data.txt' => 'dependency z',
            'vendor/a/data.txt' => 'dependency a',
            'vendor/autoload.php' => '<?php',
            'bin/phel' => $compiler,
            'composer.json' => '{}',
            'composer.lock' => '{}',
            'src/phel/core.phel' => 'core',
            'src/phel/core/z.phel' => 'core/z',
            'src/phel/core/a.phel' => 'core/a',
            'resources/agents/examples/z/main.phel' => 'template z',
            'resources/agents/examples/a/main.phel' => 'template a',
        ];
        $hashes = [];
        foreach ([false, true] as $reverse) {
            $root = $this->root . ($reverse ? '/reverse' : '/forward');
            foreach ($reverse ? array_reverse($files, true) : $files as $path => $content) {
                if (!is_dir(dirname($root . '/' . $path))) {
                    mkdir(dirname($root . '/' . $path), 0755, true);
                }

                file_put_contents($root . '/' . $path, $content);
            }

            $environment = getenv();
            $environment['SOURCE_DATE_EPOCH'] = '1700000000';
            $environment['FIXTURE_REVERSE'] = $reverse ? '1' : '0';
            $process = Subprocess::run([
                PHP_BINARY, '-d', 'phar.readonly=0', $this->root . '/build/build-phar.php', $root,
            ], $root, env: $environment);
            self::assertSame(0, $process->exitCode, $process->stdout . $process->stderr);
            $archive = $root . '/phel.phar';
            $hashes[] = hash_file('sha256', $archive);

            $mainPaths = array_values(array_filter(array_keys($files), static fn(string $path): bool => !str_starts_with($path, 'resources/') && !str_starts_with($path, 'composer.')));
            sort($mainPaths, SORT_STRING);
            $expectedPaths = [...$mainPaths, 'src/phel/core.php', 'src/phel/core/a.php', 'src/phel/core/z.php', 'resources/agents/examples/a/main.phel', 'resources/agents/examples/z/main.phel'];
            self::assertSame($expectedPaths, $this->manifestPaths($archive));
        }

        self::assertSame($hashes[0], $hashes[1]);
    }

    public function test_invalid_source_epoch_is_rejected(): void
    {
        $environment = getenv();
        $environment['SOURCE_DATE_EPOCH'] = '4294967296';
        $environment['PATH'] = $this->root . '/stubs:' . $environment['PATH'];
        $process = Subprocess::run(['bash', 'build/phar.sh'], $this->root, env: $environment);

        self::assertNotSame(0, $process->exitCode);
        self::assertStringContainsString('SOURCE_DATE_EPOCH must be an integer between 0 and 4294967295', $process->stderr);
        self::assertFileDoesNotExist($this->root . '/build/out/phel.phar');
    }

    public function test_source_epoch_defaults_to_the_commit_time(): void
    {
        $environment = getenv();
        unset($environment['SOURCE_DATE_EPOCH']);
        $environment['PATH'] = $this->root . '/stubs:' . $environment['PATH'];
        $process = Subprocess::run(['bash', 'build/phar.sh'], $this->root, env: $environment);
        self::assertSame(0, $process->exitCode, $process->stdout . $process->stderr);
        $commit = Subprocess::run(['git', 'log', '-1', '--format=%ct'], $this->root);

        $phar = new Phar($this->root . '/build/out/phel.phar');
        self::assertSame(trim($commit->stdout), (string) $phar['runtime.txt']->getMTime());
    }

    public function test_composer_exclusions_apply_only_in_the_build_directory(): void
    {
        $original = file_get_contents($this->root . '/composer.json');
        $this->build();

        $phar = new Phar($this->root . '/build/out/phel.phar');
        $config = json_decode($phar['vendor/build-config.txt']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $excluded = $config['autoload']['exclude-from-classmap'];
        self::assertContains('/local/', $excluded);
        self::assertContains('/vendor/gacela-project/gacela/src/StaticAnalysis/', $excluded);
        self::assertContains('/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugConfigCommand.php', $excluded);
        self::assertSame($original, file_get_contents($this->root . '/composer.json'));
    }

    public function test_a_path_to_leave_out_that_moved_stops_the_build(): void
    {
        file_put_contents($this->root . '/stubs/composer', "\nmkdir -p vendor/symfony/console\n", FILE_APPEND);
        $environment = getenv();
        $environment['PATH'] = $this->root . '/stubs:' . $environment['PATH'];
        $process = Subprocess::run(['bash', 'build/phar.sh'], $this->root, env: $environment);

        self::assertNotSame(0, $process->exitCode);
        self::assertStringContainsString('The build leaves out /vendor/symfony/console/', $process->stdout . $process->stderr);
    }

    public function test_release_build_pins_the_composer_root_version(): void
    {
        $this->build(['OFFICIAL_RELEASE' => 'true']);

        self::assertSame(VersionFinder::LATEST_VERSION, $this->rootVersionInPhar());
    }

    /**
     * `attest-release.yml` rebuilds the archive with it.
     */
    public function test_the_archive_names_the_composer_that_it_was_built_with(): void
    {
        $this->build();

        self::assertSame(['composer' => '2.11.4'], new Phar($this->root . '/build/out/phel.phar')->getMetadata());
    }

    public function test_development_build_leaves_the_root_version_to_composer(): void
    {
        $this->build();

        self::assertSame('unset', $this->rootVersionInPhar());
    }

    public function test_vendor_cache_is_refilled_when_the_root_version_changes(): void
    {
        $this->build();
        $this->build(['OFFICIAL_RELEASE' => 'true']);
        self::assertSame(VersionFinder::LATEST_VERSION, $this->rootVersionInPhar());

        $this->build();
        self::assertSame('unset', $this->rootVersionInPhar());
    }

    public function test_an_older_php_gets_one_line_instead_of_a_stack_trace(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=99.1']);

        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertSame(
            sprintf("Phel needs PHP 99.1 or later. This is PHP %s (%s).\n", PHP_VERSION, PHP_BINARY),
            $result->stderr,
        );
    }

    public function test_every_missing_extension_is_named(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=8.0', 'ext-phar' => '*', 'ext-nope' => '*', 'ext-nada' => '*']);

        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertSame(
            sprintf("Phel needs the PHP extensions nope, nada. Enable them for PHP %s (%s).\n", PHP_VERSION, PHP_BINARY),
            $result->stderr,
        );
    }

    public function test_an_unusable_temporary_directory_is_named(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=8.0'], ['TMPDIR' => $this->root . "/go\nne"]);

        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString($this->root . '/go\nne is missing', $result->stderr);
        self::assertStringContainsString('--tmpfs /tmp', $result->stderr);
        self::assertSame(1, substr_count($result->stderr, "\n"));
    }

    public function test_a_polyfill_needs_its_extension_only_without_the_one_it_replaces(): void
    {
        $polyfill = static fn(string $replaced): array => [
            'name' => 'acme/polyfill',
            'require' => ['php' => '>=8.0', 'ext-nope' => '*'],
            'provide' => ['ext-' . $replaced => '*'],
        ];

        $native = $this->runArchiveRequiring(['php' => '>=8.0'], packages: [$polyfill('phar')]);
        self::assertSame(0, $native->exitCode, $native->stderr);

        $neither = $this->runArchiveRequiring(['php' => '>=8.0'], packages: [$polyfill('nada')]);
        self::assertSame(2, $neither->exitCode);
        self::assertStringStartsWith('Phel needs the PHP extension nada. Enable it for PHP ', $neither->stderr);
    }

    public function test_an_extension_a_packed_polyfill_provides_is_not_needed(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=8.0', 'ext-nope' => '*'], packages: [
            ['name' => 'acme/polyfill', 'provide' => ['ext-nope' => '*']],
            ['name' => 'acme/user', 'require' => ['ext-nope' => '*']],
        ]);

        self::assertSame(0, $result->exitCode, $result->stderr);
    }

    public function test_an_extension_is_named_once_and_only_where_it_helps(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=8.0', 'ext-nope' => '*'], packages: [
            ['name' => 'acme/polyfill', 'provide' => ['ext-phar' => '*', 'ext-nope' => '*'], 'require' => ['ext-nada' => '*']],
            ['name' => 'acme/other', 'provide' => ['ext-nope' => '*'], 'require' => ['ext-rien' => '*']],
        ]);

        self::assertStringStartsWith('Phel needs the PHP extension nope. Enable it for PHP ', $result->stderr);
    }

    public function test_a_host_that_disables_tmpfile_still_starts(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=8.0'], flags: ['-d', 'disable_functions=tmpfile']);

        self::assertSame(0, $result->exitCode, $result->stderr);
    }

    public function test_a_supported_platform_starts_without_output(): void
    {
        $result = $this->runArchiveRequiring(['php' => '>=8.0', 'ext-phar' => '*']);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stdout . $result->stderr);
    }

    /**
     * @param array<string, string>      $require
     * @param array<string, string>      $environment
     * @param list<array<string, mixed>> $packages    locked packages
     * @param list<string>               $flags       for the PHP that runs the archive
     */
    private function runArchiveRequiring(array $require, array $environment = [], array $packages = [], array $flags = []): Subprocess
    {
        file_put_contents($this->root . '/composer.lock', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/composer.json', json_encode(['require' => $require], JSON_THROW_ON_ERROR));
        $this->build();

        return Subprocess::run(
            // A sys_temp_dir in the local php.ini would win over TMPDIR.
            [PHP_BINARY, '-d', 'sys_temp_dir=', ...$flags, $this->root . '/build/out/phel.phar'],
            $this->root,
            env: [...getenv(), ...$environment],
        );
    }

    /**
     * @param array<string, string> $environment
     */
    private function build(array $environment = []): void
    {
        $this->command(['bash', 'build/phar.sh'], $environment);
    }

    /**
     * Reads a copy: PHP caches an opened archive by path, so reopening the
     * rebuilt file would return the previous build's entries.
     */
    private function rootVersionInPhar(): string
    {
        $copy = $this->root . '/inspect-' . bin2hex(random_bytes(4)) . '.phar';
        copy($this->root . '/build/out/phel.phar', $copy);

        return new Phar($copy)['vendor/root-version.txt']->getContent();
    }

    private function manifestLength(string $path): int
    {
        return unpack('V', substr((string) file_get_contents($path), strlen(new Phar($path)->getStub()), 4))[1];
    }

    /**
     * @return list<string>
     */
    private function manifestPaths(string $path): array
    {
        $archive = file_get_contents($path);
        $offset = strlen(new Phar($path)->getStub()) + 4;
        $header = unpack('Vfiles/vapi/Vflags/ValiasLength', substr($archive, $offset, 14));
        $offset += 14 + $header['aliasLength'];
        $offset += 4 + unpack('V', substr($archive, $offset, 4))[1];
        $paths = [];
        for ($entry = 0; $entry < $header['files']; ++$entry) {
            $length = unpack('V', substr($archive, $offset, 4))[1];
            $paths[] = substr($archive, $offset + 4, $length);
            $offset += 4 + $length + 20;
            $offset += 4 + unpack('V', substr($archive, $offset, 4))[1];
        }

        return $paths;
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $extraEnvironment
     */
    private function command(array $command, array $extraEnvironment = []): void
    {
        $environment = [...getenv(), ...$extraEnvironment];
        unset($environment['COMPOSER_ROOT_VERSION']);
        if (!isset($extraEnvironment['OFFICIAL_RELEASE'])) {
            unset($environment['OFFICIAL_RELEASE']);
        }

        $environment['PATH'] = $this->root . '/stubs:' . $environment['PATH'];
        $environment['PHEL_NO_OPCACHE_REEXEC'] = '1';
        $environment['SOURCE_DATE_EPOCH'] = '1700000000';
        $process = Subprocess::run($command, $this->root, env: $environment);
        self::assertSame(0, $process->exitCode, $process->stdout . $process->stderr);
    }
}
