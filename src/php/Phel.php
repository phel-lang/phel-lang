<?php

declare(strict_types=1);

namespace Phel;

use Closure;
use Composer\Autoload\ClassLoader;
use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Config\Config;
use Gacela\Framework\Gacela;
use Phel\Command\CommandFacade;
use Phel\Config\ConfigLoadException;
use Phel\Config\PhelConfig;
use Phel\Config\ProjectLayout;
use Phel\Config\StrictPhpConfigReader;
use Phel\Filesystem\FilesystemFacade;
use Phel\Run\RunFacade;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\ScalarCoercion;
use Phel\Shared\VersionResolver;
use ReflectionClass;
use RuntimeException;
use Throwable;

use function defined;
use function dirname;
use function in_array;
use function ini_get;
use function is_array;
use function sprintf;

/**
 * @internal use \Phel instead
 */
class Phel
{
    public const string PHEL_CONFIG_FILE_NAME = 'phel-config.php';

    private const string PHEL_CONFIG_LOCAL_FILE_NAME = 'phel-config-local.php';

    /**
     * Project-relative cache dir for Gacela's config/class caches.
     *
     * Gacela resolves it against the app root. Its own default there would be
     * `.gacela/cache`, a second state directory beside `.phel/`.
     *
     * Can be overridden with the env variable: GACELA_CACHE_DIR=/tmp...
     */
    private const string FILE_CACHE_DIR = '.phel/cache';

    private static ?PhelConfig $autoDetectedConfig = null;

    public static function assertBuiltWith(string $version): void
    {
        $runningVersion = VersionResolver::current();

        if ($version !== $runningVersion) {
            throw new RuntimeException(
                'built with ' . $version . ', running ' . $runningVersion
                . ': run phel build (or phel export for exported wrappers)',
            );
        }
    }

    /**
     * Set up Phel runtime argv and program globals.
     * This normalizes argument handling so argv contains only user arguments.
     *
     * @param string       $program The script path or namespace being executed
     * @param list<string> $argv    User arguments (without script name)
     */
    public static function setupRuntimeArgs(string $program, array $argv): void
    {
        $GLOBALS['__phel_program'] = $program;
        $GLOBALS['__phel_argv'] = $argv;
    }

    public static function getProgram(): string
    {
        return ScalarCoercion::toString($GLOBALS['__phel_program'] ?? null);
    }

    /**
     * @return list<string>
     */
    public static function getArgv(): array
    {
        return ScalarCoercion::toStringList($GLOBALS['__phel_argv'] ?? null);
    }

    /**
     * @param list<string>|null $argv
     */
    public static function bootstrap(string $projectRootDir, ?array $argv = null): void
    {
        if ($argv !== null && $argv !== []) {
            self::updateGlobalArgv($argv);
        }

        $configPath = $projectRootDir . '/' . self::PHEL_CONFIG_FILE_NAME;
        self::$autoDetectedConfig = file_exists($configPath) ? null : self::detectProjectStructure($projectRootDir);

        try {
            $configure = self::configFn(self::readAppModulePaths($configPath));
            $isCacheInProject = (getenv('GACELA_CACHE_DIR') ?: '') === '';
            // Gacela caches below the project root only, and its files alone
            // are no reason for a `.phel/` there.
            $isWithoutCache = $isCacheInProject && PhelProjectDirectory::staysClean($projectRootDir);
            if ($isCacheInProject && !$isWithoutCache) {
                self::createCacheDirectory($projectRootDir . '/' . self::FILE_CACHE_DIR);
            }

            Gacela::bootstrap($projectRootDir, static function (GacelaConfig $config) use ($configure, $isWithoutCache): void {
                $configure($config);
                if ($isWithoutCache) {
                    $config->setFileCache(false);
                }
            });

            // Forces the merged app config to materialize, so a broken
            // phel-config.php fails here (inside the guard) rather than later.
            self::mirrorPhelDirToEnv();
            // A command that wrote under `.phel/` makes it ignore itself. Only
            // an existing dir: creating it changes the project root's mtime,
            // so Gacela drops the config cache it just stamped, and an app
            // that keeps its caches elsewhere gets no `.phel/` at all.
            if (is_dir(PhelProjectDirectory::path($projectRootDir))) {
                PhelProjectDirectory::ensure($projectRootDir);
            }
        } catch (Throwable $throwable) {
            throw ConfigLoadException::wrapIfConfigError($throwable, $configPath);
        }

        if (str_starts_with(__FILE__, 'phar://')) {
            self::loadProjectAutoloader($projectRootDir);
        }
    }

    /**
     * Auto-detect project structure and return a sensible default configuration.
     * This enables zero-config usage for projects following conventional layouts.
     */
    public static function detectProjectStructure(string $projectRootDir): PhelConfig
    {
        $config = new PhelConfig();

        // Single scan of top-level directory to minimize syscalls
        $topLevel = @scandir($projectRootDir) ?: [];
        $hasSrc = in_array('src', $topLevel, true);
        $hasTests = in_array('tests', $topLevel, true);
        $hasVendor = in_array('vendor', $topLevel, true);

        $hasSrcPhel = $hasSrc && is_dir($projectRootDir . '/src/phel');
        $hasTestsPhel = $hasTests && is_dir($projectRootDir . '/tests/phel');

        if ($hasSrcPhel || $hasTestsPhel) {
            $config = $config->withLayout(ProjectLayout::Nested);
        } elseif ($hasSrc || $hasTests) {
            $config = $config->withLayout(ProjectLayout::Flat);
        }

        if ($hasVendor) {
            return $config->withVendorDir('vendor');
        }

        return $config;
    }

    /**
     * Get the auto-detected config (for use by Gacela config provider).
     */
    public static function getAutoDetectedConfig(): ?PhelConfig
    {
        return self::$autoDetectedConfig;
    }

    /**
     * This function helps to unify the running execution for a custom phel project.
     *
     * @param list<string>|null $argv User arguments (not including program name)
     */
    public static function run(string $projectRootDir, string $namespace, ?array $argv = null): void
    {
        self::setupRuntimeArgs($namespace, $argv ?? []);

        self::bootstrap($projectRootDir);

        $runFacade = new RunFacade();
        $runFacade->runNamespace($namespace);

        Gacela::getRequired(FilesystemFacade::class)->clearAll();
    }

    /**
     * Reports an uncaught throwable through Phel's source maps, so a deployed
     * build names the `.phel` file, line and call form instead of the generated
     * PHP and its anonymous closures (#2922).
     *
     * Reporting follows PHP's own rules rather than inventing new ones: the
     * report goes to the error log when `log_errors` is on and to output only
     * when `display_errors` is on, which is what keeps a stack trace out of a
     * production response body. The process still exits `255`, the code PHP
     * uses for an uncaught exception.
     *
     * The reporter never replaces the exception it is reporting: if the trace
     * cannot be mapped, for any reason, the plain PHP rendering goes out
     * instead.
     */
    public static function installExceptionHandler(string $projectRootDir): void
    {
        set_exception_handler(static function (Throwable $throwable) use ($projectRootDir): void {
            $report = self::renderUncaught($throwable, $projectRootDir);

            if (self::iniEnabled('log_errors')) {
                // The log is a machine sink, so it gets the text without the
                // escapes a terminal would render. The `display_errors` write
                // below keeps them, and honours `NO_COLOR` like the rest.
                error_log(self::withoutAnsi($report));
            }

            if (self::iniEnabled('display_errors')) {
                // `php://stderr` rather than the `STDERR` constant, which only
                // the CLI SAPI defines, and rather than the response body,
                // which is where a web SAPI would put it.
                $stderr = fopen('php://stderr', 'w');
                if ($stderr !== false) {
                    fwrite($stderr, $report . PHP_EOL);
                    fclose($stderr);
                }
            }

            exit(255);
        });
    }

    /**
     * @param list<string> $appModulePaths
     *
     * @return Closure(GacelaConfig):void
     */
    public static function configFn(array $appModulePaths = []): callable
    {
        return static function (GacelaConfig $config) use ($appModulePaths): void {
            // Left unset when empty so Gacela keeps its own default rather than
            // us pinning an equivalent-but-explicit value (#2787).
            if ($appModulePaths !== []) {
                $config->setAppModulePaths($appModulePaths);
            }

            // Gacela >= 1.16 keeps this cache in-memory when the dir is not
            // writable (read-only sandboxes) instead of fataling on `mkdir`,
            // and still serves reads from a pre-warmed cache dir.
            $config->enableFileCache(self::FILE_CACHE_DIR);

            // The merged config cache holds what these classes serialized, so a
            // Phel upgrade that changes them must rebuild it. Named one by one:
            // a glob does not expand inside a PHAR. `phel cache:warm` writes a
            // checked cache, since users warm it while they still edit config.
            $config->addConfigCacheWatch(
                __DIR__ . '/Config/PhelConfig.php',
                __DIR__ . '/Config/PhelBuildConfig.php',
                __DIR__ . '/Config/PhelExportConfig.php',
                __DIR__ . '/Config/StrictPhpConfigReader.php',
            );
            $config->enableVerifiedConfigCacheWarm();

            // Phel registers no Gacela event listener, so the dispatch
            // machinery on the class-resolution hot path is skipped entirely
            // (gacela's production checklist, step 5). A host that wants the
            // events back can pass its own dispatcher through
            // `GacelaConfig::setEventDispatcher()`, which takes precedence.
            $config->disableEventListeners();

            $autoConfig = self::getAutoDetectedConfig();
            if ($autoConfig instanceof PhelConfig) {
                $config->addAppConfigKeyValues($autoConfig->jsonSerialize());
            } else {
                // Normal config file loading. The strict reader rejects a
                // null-returning phel-config.php instead of letting Gacela
                // silently treat it as an empty config (#2642).
                $config->addAppConfig(
                    self::PHEL_CONFIG_FILE_NAME,
                    self::PHEL_CONFIG_LOCAL_FILE_NAME,
                    new StrictPhpConfigReader(),
                );
            }
        };
    }

    /**
     * Reset the auto-detected config (useful for testing).
     */
    public static function resetAutoDetectedConfig(): void
    {
        self::$autoDetectedConfig = null;
    }

    /**
     * Gacela would make it private to its owner, and the compiled code of Phel
     * is in it, too. Before the bootstrap, because a new directory changes the
     * time of the project root, and Gacela drops its config cache then.
     */
    private static function createCacheDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            @mkdir($directory, 0o755, true);
        }
    }

    private static function loadProjectAutoloader(string $projectRoot): void
    {
        $directory = ScalarCoercion::toString(Config::getInstance()->get(PhelConfig::VENDOR_DIR, 'vendor'), 'vendor');
        if ($directory === '') {
            return;
        }

        $vendor = $projectRoot . '/' . $directory;
        $autoload = $vendor . '/autoload.php';
        $initializer = $vendor . '/composer/autoload_real.php';
        if (!is_file($autoload) || !is_file($initializer)) {
            return;
        }

        // A checkout of the same Phel revision can have the PHAR's own initializer.
        $source = file_get_contents($initializer);
        if ($source === false || !preg_match('/^\s*class\s+(ComposerAutoloaderInit[a-zA-Z0-9_\x80-\xff]+)\s*\{/m', $source, $matches)
            || class_exists($matches[1], false)) {
            return;
        }

        $before = self::declaredTypes();
        $loader = require $autoload;
        if ($loader instanceof ClassLoader) {
            $loader->unregister();
            $loader->register(false);
        }

        // Composer runs autoload.files before we can restore the bundled loader's priority.
        $root = dirname(__DIR__, 2);
        $bundled = ClassLoader::getRegisteredLoaders()[$root . '/vendor'] ?? null;
        if (!$bundled instanceof ClassLoader) {
            return;
        }

        $added = array_diff(self::declaredTypes(), $before);
        $names = array_change_key_case(array_flip($added));
        foreach ($bundled->getClassMap() as $type => $_) {
            $index = $names[strtolower($type)] ?? null;
            if ($index === null) {
                continue;
            }

            $reflection = new ReflectionClass($added[$index]);
            $file = $reflection->getFileName();
            if ($file !== false && str_starts_with($file, $root . '/') && strcasecmp($reflection->getName(), $type) === 0) {
                continue;
            }

            $warning = sprintf(
                'Phel warning: Composer startup loaded %s from %s before the bundled copy. Remove conflicting declarations from autoload.files or run "composer config prepend-autoloader false" and "composer dump-autoload".',
                $type,
                $file === false ? $reflection->getName() : $file,
            );
            if (defined('STDERR')) {
                fwrite(STDERR, $warning . PHP_EOL);
            } else {
                error_log($warning);
            }

            return;
        }
    }

    /**
     * @return list<class-string>
     */
    private static function declaredTypes(): array
    {
        return [...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()];
    }

    /**
     * Gacela needs the app-module paths while bootstrapping, before it reads
     * `phel-config.php`, so the value is fetched up front rather than through
     * the merged config.
     *
     * Any failure yields `[]`, which is Gacela's own default (walk the whole
     * project root). That is not a swallowed error: the same file is evaluated
     * again inside {@see bootstrap()}'s try block, and the second evaluation
     * raises the same failure. Three properties make that hold, each pinned by
     * a test so a future change cannot quietly turn this into a real swallow:
     *
     * 1. {@see StrictPhpConfigReader::read()} uses plain `include`, not
     *    `include_once`. PHP marks a file as included before executing it, so
     *    only the `_once` forms would make the second evaluation a no-op. The
     *    plain form re-parses and re-runs the file, so the same ParseError, the
     *    same exception thrown by the file, or the same non-config return value
     *    is raised again.
     * 2. Gacela materializes its merged config lazily, so {@see bootstrap()}
     *    calls {@see mirrorPhelDirToEnv()} inside the guard to force it. Without
     *    that read the reader could never run at all.
     * 3. A warm merged-config cache does not hide it either: the edited
     *    `phel-config.php` is newer than the cache, so Gacela rebuilds it and
     *    the reader runs.
     *
     * {@see ConfigLoadException::wrapIfConfigError()} then names the file and
     * `bin/phel` prints it and exits 1.
     *
     * @return list<string>
     */
    private static function readAppModulePaths(string $configPath): array
    {
        if (self::$autoDetectedConfig instanceof PhelConfig) {
            return self::$autoDetectedConfig->getAppModulePaths();
        }

        if (!file_exists($configPath)) {
            return [];
        }

        try {
            $config = require $configPath;
        } catch (Throwable) {
            // Deliberately not reported here: bootstrap() re-evaluates the file
            // and reports the same failure with the file name attached. See the
            // doc block above for why the second evaluation always happens.
            return [];
        }

        return $config instanceof PhelConfig ? $config->getAppModulePaths() : [];
    }

    private static function withoutAnsi(string $text): string
    {
        return ScalarCoercion::toString(preg_replace('/\033\[[0-9;]*m/', '', $text), $text);
    }

    /**
     * An ini flag PHP reports as a string: `"0"` and `"off"` are off, and
     * `display_errors` additionally takes `"stderr"` / `"stdout"`, which
     * `filter_var()`'s boolean filter would read as off.
     */
    private static function iniEnabled(string $option): bool
    {
        $value = strtolower(trim(ScalarCoercion::toString(ini_get($option), '')));

        return !in_array($value, ['', '0', 'off', 'false', 'no'], true);
    }

    private static function renderUncaught(Throwable $throwable, string $projectRootDir): string
    {
        try {
            return new CommandFacade()->getStackTraceString($throwable);
        } catch (Throwable) {
            // Not bootstrapped: a generated entry point calls only
            // `setupRuntimeArgs()`, so the facade has no container to resolve
            // from yet. Booting inside the handler keeps the caller's own
            // bootstrap optional.
        }

        try {
            self::bootstrap($projectRootDir);

            return new CommandFacade()->getStackTraceString($throwable);
        } catch (Throwable) {
            // A reporter that throws would replace the exception it exists to
            // report, which is the failure this whole handler is here to avoid.
            return (string) $throwable;
        }
    }

    /**
     * Mirror `PhelConfig::PHEL_DIR` (configured via `withPhelDir()` in
     * `phel-config.php`) into the `PHEL_DIR` env var so every consumer
     * — including CLI commands that don't read Gacela config directly —
     * sees one source of truth. Any pre-existing env value wins.
     */
    private static function mirrorPhelDirToEnv(): void
    {
        if (getenv(PhelProjectDirectory::DIR_ENV) !== false) {
            return;
        }

        $configured = ScalarCoercion::toString(
            Config::getInstance()->get(PhelConfig::PHEL_DIR, ''),
        );
        if ($configured === '') {
            return;
        }

        putenv(PhelProjectDirectory::DIR_ENV . '=' . $configured);
    }

    /**
     * @param list<string> $argv
     */
    private static function updateGlobalArgv(array $argv): void
    {
        $globalArgv = $GLOBALS['argv'] ?? [];
        if (!is_array($globalArgv)) {
            return;
        }

        foreach (array_filter($argv) as $value) {
            if (!in_array($value, $globalArgv, true)) {
                $globalArgv[] = $value;
            }
        }

        $GLOBALS['argv'] = $globalArgv;
    }
}
