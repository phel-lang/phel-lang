#!/usr/bin/env php
<?php

declare(strict_types=1);

// ============================================================================
// PharBuilder Class - Encapsulates PHAR building logic
// ============================================================================
final class PharBuilder
{
    /**
     * Stdlib namespaces precompiled into `.php` siblings shipped next to their
     * `.phel` sources inside the PHAR. `phel.core` is the universal cold-start
     * cost paid by every command and is fully self-contained (it only `:use`s
     * PHP classes and `(load ...)`s its own secondaries), so shipping it adds
     * no transitive-dependency requirements.
     *
     * Other modules compile on demand into the user's cache on first use, so
     * they are left out to keep the PHAR within its size budget. A module may
     * only be added here together with its full transitive `(:require ...)`
     * closure, because a FILE-mode compiled namespace `require_once`s its
     * dependency siblings directly.
     *
     * Each entry matches the source path relative to `src/phel`: an exact file
     * or a directory prefix (covering all `(in-ns ...)` secondaries).
     */
    private const array BUNDLED_STDLIB_PATHS = [
        'core.phel',
        'core/',
        'json.phel',
        'string.phel',
        'test/selector.phel',
        'test.phel',
        // What the REPL and `phel eval` start with, per resources/repl/startup.phel.
        'ai.phel',
        'http.phel',
        'http-client.phel',
        'pprint.phel',
        'repl.phel',
        'walk.phel',
    ];
    private string $root;
    private string $pharFile;
    private string $releaseConfigFile;
    private bool $isOfficialRelease;
    private readonly int $sourceDateEpoch;
    private array $stats = [
        'start_time' => 0,
        'files_added' => 0,
        'total_size' => 0,
        'errors' => [],
    ];

    /**
     * Basenames skipped at any depth. phar.sh already prunes top-level
     * dev dirs via rsync; the ones listed here catch the same names inside
     * vendor packages (e.g. vendor/foo/tests, vendor/foo/docs).
     */
    private array $excludeDirs = [
        '', '.', '..',
        '.git', '.github', '.idea', '.claude', '.codex', '.vscode', '.agents', '.phpbench',
        'docs', 'Doc', 'doc',
        'tests', 'Tests', 'test', 'Test',
        'docker', 'benchmarks', 'bench',
        'local', 'build', 'tools', 'resources', 'examples', 'fixtures', 'out',
        '.phel-cache', '.phpunit.cache',
    ];

    /**
     * Directories excluded only when they sit at the workdir root. Used for
     * names that legitimately appear inside vendor packages — `data` (e.g.
     * symfony/string/Resources/data) is the canonical example.
     */
    private array $excludeDirsAtRoot = [
        'data', 'node_modules', 'var',
        // Release automation, run by .github/workflows/announce-release*.yml
        // against the repository. Nothing in the shipped runtime references it.
        'scripts',
    ];

    /**
     * Dependency paths that cannot be used from the standalone Phel PHAR.
     * Keep this path-specific so similarly named first-party runtime code is
     * still bundled.
     */
    private array $excludeDependencyDirs = [
        '/vendor/bin' => true,
        '/vendor/gacela-project/container/bin' => true,
        '/vendor/gacela-project/container/src/Container/Console' => true,
        '/vendor/gacela-project/gacela/bin' => true,
        // For a Symfony or Laravel application, and the templates of `make:*`.
        '/vendor/gacela-project/gacela/bridges' => true,
        '/vendor/gacela-project/gacela/stubs' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Template' => true,
        '/vendor/gacela-project/gacela/src/Console/Application/DebugPlugins' => true,
        '/vendor/gacela-project/gacela/src/Console/Application/Doctor/Check' => true,
        '/vendor/gacela-project/gacela/src/Console/Application/DtoGenerate' => true,
        '/vendor/gacela-project/gacela/src/Console/Application/IdeMeta' => true,
        // Only the module-graph tooling and the two analyser hosts read the
        // shared analysers, and none of the gacela commands `phel` registers
        // (`FrameworkCommands`, `CacheClearCommand`) is one of them.
        '/vendor/gacela-project/gacela/src/StaticAnalysis' => true,
        '/vendor/gacela-project/gacela/src/Console/Domain/DtoGenerate' => true,
        '/vendor/gacela-project/gacela/src/Console/Domain/IdeMeta' => true,
        '/vendor/gacela-project/gacela/src/Console/Domain/PublicApi' => true,
        '/vendor/gacela-project/gacela/src/Console/Domain/ServiceMapMigration' => true,
        '/vendor/gacela-project/gacela/src/Console/Testing' => true,
        '/vendor/gacela-project/gacela/src/Framework/Testing' => true,
        '/vendor/gacela-project/gacela/src/PHPStan' => true,
        '/vendor/gacela-project/gacela/src/Psalm' => true,
        // These need the Symfony framework, which is not in the archive.
        '/vendor/symfony/console/DataCollector' => true,
        '/vendor/symfony/console/Debug' => true,
        '/vendor/symfony/console/DependencyInjection' => true,
        '/vendor/symfony/console/Messenger' => true,
        '/vendor/symfony/console/Resources/config' => true,
        '/vendor/symfony/routing/CacheWarmer' => true,
        '/vendor/symfony/routing/Controller' => true,
        '/vendor/symfony/routing/DependencyInjection' => true,
        '/vendor/symfony/routing/Resources/config' => true,
    ];

    private array $excludeDependencyFiles = [
        '/vendor/gacela-project/gacela/allowed-module-cycles.json' => true,
        '/vendor/gacela-project/gacela/gacela.php' => true,
        '/vendor/gacela-project/gacela/phpstan-gacela.neon' => true,
        // Gacela commands `phel` does not register (see `FrameworkCommands`):
        // scaffolding, doctor, graph, events, migration and generation tools
        // for a project's own gacela.php, none of which a PHAR user reaches.
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/AgentsInstallCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugConfigCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugEventsCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugGraphCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugModuleCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugPluginsCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DebugProvidesCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DoctorCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/DtoGenerateCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/IdeMetaCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/InitCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/MakeFileCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/MakeModuleCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/MigrateServiceMapCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/ProfileReportCommand.php' => true,
        '/vendor/gacela-project/gacela/src/Console/Infrastructure/Command/StubsPublishCommand.php' => true,
        '/vendor/symfony/console/ConsoleBundle.php' => true,
        '/vendor/symfony/routing/RouterBundle.php' => true,
    ];

    private array $excludeFiles = [
        'composer.lock' => true,
        'composer.json' => true,
        'phpstan.neon' => true,
        '.env' => true,
        'phel-debug.log' => true,
        'phpbench.json' => true,
        'phel-config-local.php' => true,
        'php-cs-fixer.php' => true,
        'psalm.xml' => true,
        'psalm-gacela.xml' => true,
        'rector.php' => true,
        'phpunit.xml.dist' => true,
        'infection.json5' => true,
        'logo_readme.svg' => true,
        'logo.svg' => true,
        'README.md' => true,
        'CHANGELOG.md' => true,
        'AGENTS.md' => true,
        'CONTRIBUTING.md' => true,
        'CLAUDE.md' => true,
        'AUTHORS.md' => true,
        'SECURITY.md' => true,
        'CODE_OF_CONDUCT.md' => true,
        'HISTORY.md' => true,
    ];

    private array $excludeExtensions = [
        '.log' => true,
        '.svg' => true,
    ];

    /**
     * Matches versioned doc files like UPGRADE-5.4.md or CHANGELOG-7.0.md
     * shipped by some vendor packages.
     */
    private string $versionedDocPattern = '/^(README|CHANGELOG|CHANGES|UPGRADE|HISTORY)(-[\w.]+)?\.(md|rst|txt)$/i';

    public function __construct(string $root)
    {
        $epoch = getenv('SOURCE_DATE_EPOCH');
        $epoch = $epoch === false || $epoch === '' ? '0' : $epoch;
        if (preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $epoch) !== 1 || $epoch > '4294967295') {
            throw new InvalidArgumentException('SOURCE_DATE_EPOCH must be an integer between 0 and 4294967295');
        }

        $this->sourceDateEpoch = (int) $epoch;
        $this->root = realpath($root) ?: $root;
        $this->pharFile = $this->root . '/phel.phar';
        $this->releaseConfigFile = $this->root . '/.phel-release.php';
        $this->stats['start_time'] = microtime(true);
        $this->isOfficialRelease = $this->checkOfficialRelease();
    }

    public function composerConfig(): string
    {
        $config = json_decode(file_get_contents($this->root . '/composer.json'), false, flags: JSON_THROW_ON_ERROR);
        $config->autoload ??= new stdClass();
        $config->autoload->{'exclude-from-classmap'} = [
            ...($config->autoload->{'exclude-from-classmap'} ?? []),
            ...array_map(static fn(string $dir): string => $dir . '/', array_keys($this->excludeDependencyDirs)),
            ...array_keys($this->excludeDependencyFiles),
        ];

        return json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function validate(): void
    {
        if (\ini_get('phar.readonly') === '1') {
            throw new RuntimeException(
                "phar.readonly is enabled.\n"
                . 'Run this script with: php -d phar.readonly=0 build/build-phar.php [path]',
            );
        }

        if (!is_dir($this->root)) {
            throw new RuntimeException("Root directory not found: {$this->root}");
        }

        if (!is_readable($this->root)) {
            throw new RuntimeException("Root directory is not readable: {$this->root}");
        }

        $requiredFiles = [
            'vendor/autoload.php',
            'bin/phel',
            'composer.json',
            'composer.lock',
        ];

        foreach ($requiredFiles as $file) {
            $fullPath = $this->root . '/' . $file;
            if (!file_exists($fullPath)) {
                throw new RuntimeException("Required file not found: {$file}");
            }
        }

        // A path that moved in an update would ship again, and nobody would notice.
        foreach ([...array_keys($this->excludeDependencyDirs), ...array_keys($this->excludeDependencyFiles)] as $path) {
            $package = implode('/', \array_slice(explode('/', $path), 0, 4));
            if (is_dir($this->root . $package) && !file_exists($this->root . $path)) {
                throw new RuntimeException("The build leaves out {$path}, which does not exist. Did it move in an update?");
            }
        }
    }

    /**
     * Prepare the release configuration
     */
    public function prepareReleaseConfig(): void
    {
        if ($this->isOfficialRelease) {
            file_put_contents($this->releaseConfigFile, "<?php\nreturn true;\n");
        } else {
            if (file_exists($this->releaseConfigFile)) {
                unlink($this->releaseConfigFile);
            }
        }
    }

    /**
     * Clean up any existing PHAR file
     */
    public function cleanup(): void
    {
        if (file_exists($this->pharFile)) {
            if (!unlink($this->pharFile)) {
                throw new RuntimeException("Failed to remove existing PHAR file: {$this->pharFile}");
            }
        }
    }

    /**
     * Compile the bundled stdlib modules to PHP ahead of time. The output is
     * a path-structured tree of compiled `.php` under `out/phel/` (the normal
     * `phel build` deployment layout): primaries plus every `(in-ns ...)`
     * secondary, each with the runtime `(load ...)` sibling resolution baked
     * in. `addPrecompiledStdlibSiblings()` later ships the bundled subset of
     * these next to their `.phel` sources inside the PHAR.
     */
    public function preCompileStdlib(): void
    {
        $outDir = $this->root . '/out';

        // rsync excludes out/, so phel build has nowhere to write. Create it
        // up front; otherwise build aborts with a file_put_contents warning.
        if (!is_dir($outDir) && !mkdir($outDir, 0o755, true) && !is_dir($outDir)) {
            throw new RuntimeException("Failed to create build output dir: {$outDir}");
        }

        // Build the project using Phel's build command — this compiles every
        // stdlib module through the normal FILE-mode pipeline into out/phel/.
        $exitCode = 0;
        passthru(
            \sprintf('cd %s && php bin/phel build --quiet 2>&1', escapeshellarg($this->root)),
            $exitCode,
        );

        if ($exitCode !== 0) {
            throw new RuntimeException("phel build failed with exit code {$exitCode}");
        }
    }

    /**
     * Build the PHAR archive
     */
    public function build(): void
    {
        $this->validate();
        $this->prepareReleaseConfig();
        $this->preCompileStdlib();
        $this->cleanup();

        try {
            $phar = new Phar($this->pharFile);
            $phar->startBuffering();

            $this->addFiles($phar);
            $this->addPrecompiledStdlibSiblings($phar);
            $this->addReplStartupFile($phar);
            $this->addAgentResources($phar);
            $this->setStub($phar);
            $this->noteComposer($phar);
            $this->compressPhar($phar);
            $phar->setSignatureAlgorithm(Phar::SHA256);

            $phar->stopBuffering();
            $stubLength = \strlen($phar->getStub());
            unset($phar);
            $this->normalizeArchiveTimestamps($stubLength);

            if (!chmod($this->pharFile, 0755)) {
                throw new RuntimeException('Failed to set executable permissions on PHAR');
            }
        } catch (Exception $e) {
            throw new RuntimeException("Failed to build PHAR: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Generate a summary report
     */
    public function report(): string
    {
        $duration = microtime(true) - $this->stats['start_time'];
        $sizeKb = round($this->stats['total_size'] / 1024, 2);
        $sizeMb = round($this->stats['total_size'] / (1024 * 1024), 3);
        $pharSizeMb = round(filesize($this->pharFile) / (1024 * 1024), 3);
        $compressionRatio = round((1 - filesize($this->pharFile) / $this->stats['total_size']) * 100, 1);

        $durationStr = $this->formatDuration($duration);
        $typeEmoji = $this->isOfficialRelease ? '🚀' : '🧪';
        $typeLabel = $this->isOfficialRelease ? 'Official Release' : 'Beta';

        $report = "{$typeEmoji}  PHAR Build Complete\n\n";
        $report .= "📦  Release Type:    {$typeLabel}\n";
        $report .= "\n";
        $report .= "📊  Build Metrics:\n";
        $report .= "   • Files Added:      {$this->stats['files_added']}\n";
        $report .= "   • Source Size:      {$sizeMb} MB ({$sizeKb} KB)\n";
        $report .= "   • PHAR Size:        {$pharSizeMb} MB\n";
        $report .= "   • Compression:      {$compressionRatio}%\n";
        $report .= "\n";
        $report .= "⏱️  Build Duration:     {$durationStr}\n";

        if (!empty($this->stats['errors'])) {
            $report .= '⚠️  Warnings:           ' . \count($this->stats['errors']) . "\n";
            foreach ($this->stats['errors'] as $message) {
                $report .= "   • {$message}\n";
            }
        }

        return $report;
    }

    public function isSuccessful(): bool
    {
        return file_exists($this->pharFile) && is_executable($this->pharFile);
    }

    /**
     * Ship the precompiled stdlib `.php` next to their `.phel` sources inside
     * the PHAR, so a cold `phel run`/`phel test` reuses them directly
     * (FileEvaluator's precompiled-sibling fast path) instead of recompiling
     * core on first use.
     *
     * Compiled outputs are matched back to their canonical (kebab-case) source
     * path by content hash, so the namespace munging `phel build` applies to
     * primary filenames (e.g. `http-client` -> `http_client.php`) never causes
     * a sibling to land at the wrong path.
     */
    private function addPrecompiledStdlibSiblings(Phar $phar): void
    {
        $srcPhelDir = $this->root . '/src/phel';
        $outPhelDir = $this->root . '/out/phel';

        if (!is_dir($outPhelDir)) {
            $this->stats['errors'][] = "No precompiled stdlib found at {$outPhelDir}";
            return;
        }

        // Map source content hash -> relative kebab path (e.g. 'core/meta.phel')
        // for the bundled subset only.
        $byHash = [];
        foreach ($this->iteratePhpFiles($srcPhelDir, 'phel') as $absSrc) {
            $relative = str_replace('\\', '/', substr($absSrc, \strlen($srcPhelDir) + 1));
            if ($this->isBundledStdlibSource($relative)) {
                $byHash[md5((string) file_get_contents($absSrc))] = $relative;
            }
        }

        $count = 0;
        foreach ($this->iteratePhpFiles($outPhelDir, 'php') as $compiled) {
            $sourceSibling = preg_replace('/\.php$/', '.phel', $compiled);
            if ($sourceSibling === null || !is_file($sourceSibling)) {
                continue;
            }

            $relative = $byHash[md5((string) file_get_contents($sourceSibling))] ?? null;
            if ($relative === null) {
                continue;
            }

            $code = $this->relocateSourcePaths(
                $this->stripInlineSourceMap((string) file_get_contents($compiled)),
                $srcPhelDir,
                substr_count($relative, '/'),
            );

            // Compiled files require each other by their PHP name, and the
            // evaluator looks for one next to its source: `http-client.phel` is
            // `http_client.php` for the first and `http-client.php` for the other.
            $directory = 'src/phel/' . substr($relative, 0, -\strlen(basename($relative)));
            $files = [$directory . basename($compiled) => $code];
            $files[$directory . preg_replace('/\.(phel|cljc)$/i', '.php', basename($relative))] ??=
                strstr($code, "\n", true) . "\nrequire_once __DIR__ . '/" . basename($compiled) . "';\n";
            foreach ($files as $pharPath => $content) {
                $phar->addFromString($pharPath, $content);
                ++$this->stats['files_added'];
                $this->stats['total_size'] += \strlen($content);
                ++$count;
            }
        }

        echo "📦  Bundled {$count} precompiled stdlib file(s) as PHAR siblings\n";
    }

    /**
     * Points the source paths baked into a compiled stdlib file at the copy
     * inside the PHAR. They name the build's work dir, which leaks the
     * builder's home directory and does not exist on the user's machine, so
     * nothing at runtime recognised them as the bundled stdlib: a deprecation
     * raised inside it reached the user. `dirname(__DIR__, n)` rather than
     * `/..`, since `realpath()` does not resolve a `phar://` path.
     */
    private function relocateSourcePaths(string $php, string $srcPhelDir, int $depth): string
    {
        $root = $depth === 0 ? '__DIR__' : "\\dirname(__DIR__, {$depth})";

        return (string) preg_replace_callback(
            '~"' . preg_quote($srcPhelDir . '/', '~') . '([^"]*)"~',
            static fn(array $match): string => $root . ' . "/' . $match[1] . '"',
            $php,
        );
    }

    private function isBundledStdlibSource(string $relativePath): bool
    {
        foreach (self::BUNDLED_STDLIB_PATHS as $entry) {
            if (str_ends_with($entry, '/')) {
                if (str_starts_with($relativePath, $entry)) {
                    return true;
                }
            } elseif ($relativePath === $entry) {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes the leading inline source-map comment lines a cache-mode
     * compile prepends (`// <file>` then `// ;;<mappings>`) right after the
     * `<?php` opener. Keeps the shipped siblings lean; runtime errors in the
     * stdlib are rare and still resolve via the on-disk `.phel` source.
     */
    private function stripInlineSourceMap(string $php): string
    {
        $lines = explode("\n", $php);
        $result = [];
        $inHeader = true;

        foreach ($lines as $line) {
            if ($inHeader) {
                $trimmed = ltrim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '<?php')) {
                    $result[] = $line;
                    continue;
                }

                if (str_starts_with($trimmed, '// ')) {
                    continue;
                }

                $inHeader = false;
            }

            $result[] = $line;
        }

        return implode("\n", $result);
    }

    /**
     * Yields every file with the given extension under $dir (recursive).
     *
     * @return iterable<string>
     */
    private function iteratePhpFiles(string $dir, string $extension): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        $suffix = '.' . $extension;
        foreach ($this->sortedFiles($iterator) as $fileInfo) {
            if ($fileInfo->isFile() && str_ends_with($fileInfo->getFilename(), $suffix)) {
                yield $fileInfo->getPathname();
            }
        }
    }

    /**
     * Determine if this is an official release build
     */
    private function checkOfficialRelease(): bool
    {
        $officialRelease = getenv('OFFICIAL_RELEASE');
        return $officialRelease !== false && \in_array(
            strtolower($officialRelease),
            ['1', 'true', 'yes'],
            true,
        );
    }

    private function addFiles(Phar $phar): void
    {
        $excludeDirMap = array_fill_keys($this->excludeDirs, true);
        $excludeRootDirMap = array_fill_keys($this->excludeDirsAtRoot, true);
        $excludeDependencyDirs = $this->excludeDependencyDirs;
        $excludeDependencyFiles = $this->excludeDependencyFiles;
        $excludeFiles = $this->excludeFiles;
        $excludeExtensions = $this->excludeExtensions;
        $versionedDocPattern = $this->versionedDocPattern;
        $rootLen = \strlen($this->root);

        $filter = static function ($current) use (
            $excludeDirMap,
            $excludeRootDirMap,
            $excludeDependencyDirs,
            $excludeDependencyFiles,
            $excludeFiles,
            $excludeExtensions,
            $versionedDocPattern,
            $rootLen,
        ): bool {
            $basename = $current->getBasename();
            $relative = str_replace('\\', '/', substr($current->getPathname(), $rootLen));

            if ($current->isDir()) {
                if (isset($excludeDependencyDirs[$relative])) {
                    return false;
                }

                // Root-only excludes — match `data` at the workdir top level
                // without breaking nested vendor dirs like
                // vendor/symfony/string/Resources/data.
                if (isset($excludeRootDirMap[$basename]) && $relative === '/' . $basename) {
                    return false;
                }

                if (isset($excludeDirMap[$basename])) {
                    // Directories under /src/ are first-party source trees and must
                    // never be filtered out by generic excludes like 'test'/'Test'.
                    // Examples: src/phel/test/ (stdlib), src/php/Run/Domain/Test/ (PHP classes).
                    return str_starts_with($relative, '/src/');
                }

                // Default-deny unknown hidden directories anywhere outside /src/
                // and /vendor/ to stop tooling caches (e.g. /.foo, /var/folders/.../T)
                // from leaking into the PHAR.
                if ($basename !== '' && $basename[0] === '.'
                    && !str_starts_with($relative, '/src/')
                    && !str_starts_with($relative, '/vendor/')
                ) {
                    return false;
                }

                return true;
            }

            if (isset($excludeDependencyFiles[$relative])) {
                return false;
            }

            if (isset($excludeFiles[$basename])) {
                return false;
            }

            $ext = strrchr($basename, '.');
            if ($ext !== false && isset($excludeExtensions[$ext])) {
                return false;
            }

            if ($basename[0] === '.' && $basename !== '.phel-release.php') {
                return false;
            }

            if (preg_match($versionedDocPattern, $basename) === 1) {
                return false;
            }

            return true;
        };

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                $filter,
            ),
        );

        try {
            $added = $phar->buildFromIterator($this->sortedFiles($iterator), $this->root);
        } catch (Exception $e) {
            $this->stats['errors'][] = "buildFromIterator failed: {$e->getMessage()}";
            return;
        }

        $totalSize = 0;
        foreach ($added as $pharPath => $sourcePath) {
            $size = @filesize($sourcePath);
            if ($size !== false) {
                $totalSize += $size;
            }
        }

        $this->stats['files_added'] = \count($added);
        $this->stats['total_size'] = $totalSize;
    }

    /**
     * `resources/` is excluded from the generic walker, but the REPL
     * bootstrap must ship inside the PHAR for `phel repl` to find it.
     */
    private function addReplStartupFile(Phar $phar): void
    {
        $startup = $this->root . '/resources/repl/startup.phel';
        if (!is_file($startup)) {
            return;
        }

        $phar->addFile($startup, 'resources/repl/startup.phel');
        ++$this->stats['files_added'];

        $size = @filesize($startup);
        if ($size !== false) {
            $this->stats['total_size'] += $size;
        }
    }

    /**
     * `resources/` is excluded from the generic walker, but `phel agent-install`
     * copies the agent docs and `phel init --template` the example apps under
     * them, so both must ship inside the PHAR.
     */
    private function addAgentResources(Phar $phar): void
    {
        $agentsRoot = $this->root . '/resources/agents';
        if (!is_dir($agentsRoot)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($agentsRoot, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($this->sortedFiles($iterator) as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }

            $absolute = $fileInfo->getPathname();
            $relative = ltrim(str_replace('\\', '/', substr($absolute, \strlen($this->root))), '/');

            // Ship template SOURCES only. Running an example locally leaves
            // gitignored build junk behind (`.phel/` opcache+compiled cache,
            // an installed `vendor/`); bundling it verbatim ballooned the
            // release from ~2 MB to ~14 MB (#2678).
            if ($this->isExampleBuildArtifact($relative)) {
                continue;
            }

            $phar->addFile($absolute, $relative);
            ++$this->stats['files_added'];

            $size = @filesize($absolute);
            if ($size !== false) {
                $this->stats['total_size'] += $size;
            }
        }
    }

    /**
     * A path inside an example template that is a local build artifact rather
     * than a shipped source: the `.phel/` cache/opcache dir or an installed
     * `vendor/`. Users regenerate both with `composer install` + first run.
     */
    private function isExampleBuildArtifact(string $relative): bool
    {
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '.phel' || $segment === 'vendor') {
                return true;
            }
        }

        return false;
    }

    /**
     * Set the PHAR stub (entry point)
     */
    private function setStub(Phar $phar): void
    {
        $stub = <<<'EOF'
#!/usr/bin/env php
<?php
%s
Phar::mapPhar('phel.phar');
require_once 'phar://phel.phar/vendor/autoload.php';
require 'phar://phel.phar/bin/phel';
__HALT_COMPILER();
EOF;

        $phar->setStub(\sprintf($stub, $this->platformCheck()));
    }

    /**
     * The files in `vendor/composer/` depend on the Composer that wrote them.
     * Who rebuilds a release to check it takes the same one: see
     * `.github/workflows/attest-release.yml`.
     */
    private function noteComposer(Phar $phar): void
    {
        $version = getenv('PHAR_COMPOSER_VERSION');
        if (\is_string($version) && $version !== '') {
            $phar->setMetadata(['composer' => $version]);
        }
    }

    /**
     * Runs before the archive is opened, so it can report what keeps the
     * archive from opening. It must parse on any PHP a user may have (CI runs
     * it on PHP 5.6), and cannot read a packed file: without
     * ext-phar PHP runs the stub as a plain script, and every read of a
     * compressed file needs the temporary directory.
     */
    private function platformCheck(): string
    {
        [$minimumPhp, $extensions] = $this->platformRequirements();

        $check = <<<'EOF'
call_user_func(function ($minimumPhp, $extensions) {
    $php = 'PHP ' . PHP_VERSION . ' (' . PHP_BINARY . ')';
    $missing = array();
    foreach ($extensions as $alternatives) {
        foreach ($alternatives as $extension) {
            if (extension_loaded($extension)) {
                continue 2;
            }
        }
        $missing[$alternatives[0]] = $alternatives[0];
    }
    if (version_compare(PHP_VERSION, $minimumPhp, '<')) {
        $problem = 'Phel needs PHP ' . $minimumPhp . ' or later. This is ' . $php . '.';
    } elseif ($missing) {
        $problem = 'Phel needs the PHP extension' . (count($missing) > 1 ? 's ' : ' ')
            . implode(', ', $missing) . '. Enable ' . (count($missing) > 1 ? 'them' : 'it') . ' for ' . $php . '.';
    } else {
        $probe = function_exists('tmpfile') ? @tmpfile() : null;
        if ($probe === null || ($probe !== false && @fwrite($probe, str_repeat(' ', 8192)) === 8192)) {
            return;
        }
        $problem = 'Phel needs a temporary directory with free space, and ' . addcslashes(sys_get_temp_dir(), "\0..\37")
            . ' is missing, read-only or full. Set TMPDIR (TMP on Windows, sys_temp_dir in php.ini)'
            . ' to another directory, or start the container with --tmpfs /tmp.';
    }
    file_put_contents('php://stderr', $problem . PHP_EOL);
    exit(2);
}, %s, array(%s));
EOF;

        return \sprintf(
            $check,
            var_export($minimumPhp, true),
            implode(', ', array_map(
                static fn(array $alternatives): string => 'array(' . implode(', ', array_map(
                    static fn(string $name): string => var_export($name, true),
                    $alternatives,
                )) . ')',
                $extensions,
            )),
        );
    }

    /**
     * What `composer.json` and the packed packages need. Each extension is a
     * list of alternatives: a polyfill package needs its own extension only
     * where the one it provides is missing. An extension that a polyfill
     * provides is not needed for itself.
     *
     * @return array{string, list<non-empty-list<string>>} the lowest PHP version and the extensions
     */
    private function platformRequirements(): array
    {
        $config = json_decode((string) file_get_contents($this->root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $require = $config['require'] ?? [];

        $php = $require['php'] ?? '>=0';
        if (preg_match('/\A>=(\d+(?:\.\d+)*)\z/', $php, $match) !== 1) {
            throw new RuntimeException("Cannot read the lowest PHP version from the constraint \"{$php}\"");
        }

        $extensions = array_map(static fn(string $name): array => [$name], $this->extensionsIn($require));
        $provided = [];
        $lock = json_decode((string) file_get_contents($this->root . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($lock['packages'] ?? [] as $package) {
            $replaced = $this->extensionsIn($package['provide'] ?? []);
            $provided = [...$provided, ...$replaced];
            foreach ($this->extensionsIn($package['require'] ?? []) as $extension) {
                foreach ($replaced === [] ? [[]] : array_chunk($replaced, 1) as $native) {
                    $extensions[] = [...$native, $extension];
                }
            }
        }

        $extensions = array_filter(
            $extensions,
            static fn(array $alternatives): bool => \count($alternatives) > 1 || !\in_array($alternatives[0], $provided, true),
        );

        return [$match[1], array_values(array_unique($extensions, SORT_REGULAR))];
    }

    /**
     * @param array<string, string> $links a `require` or `provide` map
     *
     * @return list<string>
     */
    private function extensionsIn(array $links): array
    {
        $extensions = [];
        foreach (array_keys($links) as $name) {
            if (str_starts_with($name, 'ext-')) {
                $extensions[] = substr($name, 4);
            }
        }

        return $extensions;
    }

    /**
     * Compress the PHAR archive. Compression is optional, but record the
     * failure in stats.errors so the build report surfaces the warning
     * instead of silently shipping an uncompressed PHAR.
     */
    private function compressPhar(Phar $phar): void
    {
        try {
            $phar->compressFiles(Phar::GZ);
        } catch (Throwable $e) {
            // Catch Throwable, not just Exception, because PHP 8.x can raise
            // BadMethodCallException, ValueError, or PharException variants
            // depending on the underlying gzip support.
            $this->stats['errors'][] = "compressFiles failed: {$e->getMessage()}";
        }
    }

    private function sortedFiles(Iterator $iterator): ArrayIterator
    {
        $files = iterator_to_array($iterator);
        ksort($files, SORT_STRING);

        return new ArrayIterator($files);
    }

    private function normalizeArchiveTimestamps(int $stubLength): void
    {
        // PHP exposes no timestamp setter; preserve the documented native manifest and SHA256 format.
        $archive = file_get_contents($this->pharFile);
        if ($archive === false || substr($archive, -8) !== pack('V', Phar::SHA256) . 'GBMB') {
            throw new RuntimeException('Expected a native PHAR with a SHA256 signature');
        }

        $bodyLength = \strlen($archive) - 40;
        if (!hash_equals(hash('sha256', substr($archive, 0, $bodyLength), true), substr($archive, -40, 32))) {
            throw new RuntimeException('PHAR signature is invalid before timestamp normalization');
        }

        $manifestLength = $this->readManifestUint32($archive, $stubLength, $bodyLength);
        $offset = $stubLength + 4;
        $manifestEnd = $offset + $manifestLength;
        if ($manifestEnd > $bodyLength) {
            throw new RuntimeException('PHAR manifest exceeds the archive bounds');
        }

        $entries = $this->readManifestUint32($archive, $offset, $manifestEnd);
        $offset += 10;
        $aliasLength = $this->readManifestUint32($archive, $offset, $manifestEnd);
        $offset += 4 + $aliasLength;
        $metadataLength = $this->readManifestUint32($archive, $offset, $manifestEnd);
        $offset += 4 + $metadataLength;
        if ($offset > $manifestEnd || $entries > intdiv($manifestEnd - $offset, 28)) {
            throw new RuntimeException('PHAR manifest entry count is invalid');
        }

        for ($entry = 0; $entry < $entries; ++$entry) {
            $nameLength = $this->readManifestUint32($archive, $offset, $manifestEnd);
            $offset += 4 + $nameLength + 4;
            $this->readManifestUint32($archive, $offset, $manifestEnd);
            $archive = substr_replace($archive, pack('V', $this->sourceDateEpoch), $offset, 4);
            $offset += 16;
            $metadataLength = $this->readManifestUint32($archive, $offset, $manifestEnd);
            $offset += 4 + $metadataLength;
        }

        // PHP pads the manifest with one byte when its length would start with
        // a line break, which readers skip after the stub (PHP bug #65028).
        $isPadded = $offset === $manifestEnd - 1 && \in_array(($manifestLength - 1) & 0xFF, [0x0A, 0x0D], true);
        if ($offset !== $manifestEnd && !$isPadded) {
            throw new RuntimeException('PHAR manifest entry bounds are invalid');
        }

        $body = substr($archive, 0, $bodyLength);
        $normalized = $body . hash('sha256', $body, true) . pack('V', Phar::SHA256) . 'GBMB';
        if (file_put_contents($this->pharFile, $normalized) !== \strlen($normalized)) {
            throw new RuntimeException('Failed to write normalized PHAR');
        }
    }

    private function readManifestUint32(string $archive, int $offset, int $limit): int
    {
        if ($offset < 0 || $offset + 4 > $limit) {
            throw new RuntimeException('PHAR manifest field exceeds its bounds');
        }

        $field = unpack('Vvalue', substr($archive, $offset, 4));
        if ($field === false || !isset($field['value']) || !\is_int($field['value'])) {
            throw new RuntimeException('Invalid PHAR manifest integer');
        }

        return $field['value'];
    }

    private function formatDuration(float $seconds): string
    {
        if ($seconds < 60) {
            return round($seconds, 2) . 's';
        }

        $minutes = intdiv((int) $seconds, 60);
        $secs = $seconds % 60;

        return $minutes . 'm ' . round($secs, 1) . 's';
    }
}

// ============================================================================
// Main Execution
// ============================================================================
try {
    $root = $argv[1] ?? \dirname(__DIR__);
    if (!is_dir($root)) {
        throw new InvalidArgumentException("Invalid root directory: {$root}");
    }

    $builder = new PharBuilder($root);
    if (($argv[2] ?? '') === '--composer-config') {
        echo $builder->composerConfig();
        exit(0);
    }

    $builder->build();

    if (!$builder->isSuccessful()) {
        throw new RuntimeException('PHAR build completed but file is not executable');
    }

    echo $builder->report();
} catch (Exception $e) {
    throw new RuntimeException($e->getMessage());
}
