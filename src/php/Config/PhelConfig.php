<?php

declare(strict_types=1);

namespace Phel\Config;

use JsonSerializable;
use Phel\Shared\CurrentUser;

/**
 * Immutable project configuration returned by `phel-config.php`.
 *
 * Canonical API: build an instance with {@see self::forProject()} (or `new`)
 * and chain the immutable `with*()` setters, each of which returns a new
 * instance:
 *
 *     return PhelConfig::forProject(ProjectLayout::Nested)
 *         ->withMainPhelNamespace('my-app\main');
 *
 * Every option is also readable via a `get*()`/`is*()`/`should*()` accessor.
 *
 * See https://phel-lang.org/documentation/configuration/ for the full option reference, and run
 * `phel config` to inspect the effective merged configuration.
 */
final readonly class PhelConfig implements JsonSerializable
{
    public const string SRC_DIRS = 'src-dirs';

    public const string TEST_DIRS = 'test-dirs';

    public const string VENDOR_DIR = 'vendor-dir';

    public const string BUILD_CONFIG = 'out';

    public const string ERROR_LOG_FILE = 'error-log-file';

    public const string EXPORT_CONFIG = 'export';

    public const string IGNORE_WHEN_BUILDING = 'ignore-when-building';

    public const string NO_CACHE_WHEN_BUILDING = 'no-cache-when-building';

    public const string KEEP_GENERATED_TEMP_FILES = 'keep-generated-temp-files';

    public const string TEMP_DIR = 'temp-dir';

    public const string FORMAT_DIRS = 'format-dirs';

    public const string FORMAT_EXCLUDE = 'format-exclude';

    public const string APP_MODULE_PATHS = 'app-module-paths';

    public const string ASSERTS_ENABLED = 'asserts-enabled';

    public const string WARN_DEPRECATIONS = 'warn-deprecations';

    public const string ENABLE_NAMESPACE_CACHE = 'enable-namespace-cache';

    public const string ENABLE_COMPILED_CODE_CACHE = 'enable-compiled-code-cache';

    public const string ENABLE_INTERMEDIATE_CACHE = 'enable-intermediate-cache';

    public const string CACHE_DIR = 'cache-dir';

    public const string CACHE_ENV_VARS = 'cache-env-vars';

    public const string PHEL_DIR = 'phel-dir';

    public const string OPTIMIZATION_LEVEL = 'optimization-level';

    public const string STRIP_SYMBOL_META = 'strip-symbol-meta';

    /** @var list<string> */
    public const array DEFAULT_SRC_DIRS = ['src'];

    private const string PHEL_TEMP_SUBDIR = '/phel';

    private const string DEFAULT_CACHE_DIR = '.phel/cache';

    public string $tempDir;

    public string $cacheDir;

    /**
     * @param list<string> $srcDirs
     * @param list<string> $testDirs
     * @param list<string> $ignoreWhenBuilding
     * @param list<string> $noCacheWhenBuilding
     * @param list<string> $formatDirs
     * @param list<string> $formatExclude
     * @param list<string> $appModulePaths
     * @param list<string> $cacheEnvVars
     */
    public function __construct(
        public array $srcDirs = self::DEFAULT_SRC_DIRS,
        public array $testDirs = ['tests'],
        public string $vendorDir = 'vendor',
        public string $errorLogFile = '.phel/error.log',
        public PhelExportConfig $exportConfig = new PhelExportConfig(),
        public PhelBuildConfig $buildConfig = new PhelBuildConfig(),
        public array $ignoreWhenBuilding = [],
        public array $noCacheWhenBuilding = [],
        public bool $keepGeneratedTempFiles = false,
        ?string $tempDir = null,
        string $cacheDir = self::DEFAULT_CACHE_DIR,
        public array $formatDirs = ['src', 'tests'],
        public array $formatExclude = [],
        public array $appModulePaths = [],
        public bool $enableAsserts = true,
        public bool $warnDeprecations = false,
        public bool $enableNamespaceCache = true,
        public bool $enableCompiledCodeCache = true,
        public bool $enableIntermediateCache = false,
        public string $phelDir = '',
        public int $optimizationLevel = 0,
        public bool $stripSymbolMeta = false,
        public array $cacheEnvVars = [],
    ) {
        $this->tempDir = $tempDir === null
            ? self::defaultTempDir()
            : $this->withoutTrailingSeparator($tempDir);
        $this->cacheDir = $this->withoutTrailingSeparator($cacheDir);
    }

    /**
     * Quick factory for typical project setup. Defaults to Flat layout (src/, tests/).
     *
     * Examples:
     *   return PhelConfig::forProject();                           // zero-config, Flat layout
     *   return PhelConfig::forProject(ProjectLayout::Root);        // single-file / scratch project
     *   return PhelConfig::forProject(ProjectLayout::Nested, 'my-app\main');
     *   return PhelConfig::forProject(ProjectLayout::Nested)
     *       ->withMainPhelNamespace('my-app\main');
     */
    public static function forProject(
        ProjectLayout $layout = ProjectLayout::Flat,
        string $mainNamespace = '',
    ): self {
        $config = new self()->withLayout($layout);

        if ($mainNamespace !== '') {
            return $config->withMainPhelNamespace($mainNamespace);
        }

        return $config;
    }

    /**
     * @return list<string>
     */
    public function getSrcDirs(): array
    {
        return $this->srcDirs;
    }

    /**
     * @return list<string>
     */
    public function getTestDirs(): array
    {
        return $this->testDirs;
    }

    public function getVendorDir(): string
    {
        return $this->vendorDir;
    }

    public function getErrorLogFile(): string
    {
        return $this->errorLogFile;
    }

    public function getBuildConfig(): PhelBuildConfig
    {
        return $this->buildConfig;
    }

    public function getExportConfig(): PhelExportConfig
    {
        return $this->exportConfig;
    }

    /**
     * @return list<string>
     */
    public function getIgnoreWhenBuilding(): array
    {
        return $this->ignoreWhenBuilding;
    }

    /**
     * @return list<string>
     */
    public function getNoCacheWhenBuilding(): array
    {
        return $this->noCacheWhenBuilding;
    }

    public function getKeepGeneratedTempFiles(): bool
    {
        return $this->keepGeneratedTempFiles;
    }

    public function getTempDir(): string
    {
        return $this->tempDir;
    }

    public function getCacheDir(): string
    {
        return $this->cacheDir;
    }

    /**
     * @return list<string>
     */
    public function getFormatDirs(): array
    {
        return $this->formatDirs;
    }

    /**
     * @return list<string>
     */
    public function getFormatExclude(): array
    {
        return $this->formatExclude;
    }

    /**
     * @return list<string>
     */
    public function getAppModulePaths(): array
    {
        return $this->appModulePaths;
    }

    public function isAssertsEnabled(): bool
    {
        return $this->enableAsserts;
    }

    public function shouldWarnDeprecations(): bool
    {
        return $this->warnDeprecations;
    }

    public function isNamespaceCacheEnabled(): bool
    {
        return $this->enableNamespaceCache;
    }

    public function isCompiledCodeCacheEnabled(): bool
    {
        return $this->enableCompiledCodeCache;
    }

    public function isIntermediateCacheEnabled(): bool
    {
        return $this->enableIntermediateCache;
    }

    public function getPhelDir(): string
    {
        return $this->phelDir;
    }

    /**
     * Compiler optimization level: 0 = off (default), 1 = reserved for
     * auto-inlining, 2 = `^:pure` call-site inlining + self-recursive
     * tail-call rewriting. See `CompileOptions::DEFAULT_OPTIMIZATION_LEVEL`.
     */
    public function getOptimizationLevel(): int
    {
        return $this->optimizationLevel;
    }

    /**
     * @return list<string>
     */
    public function getCacheEnvVars(): array
    {
        return $this->cacheEnvVars;
    }

    /**
     * Apply a project layout (nested or flat). Returns a new instance with src,
     * test, format, and export-from directories fully reset to the layout's
     * defaults. This is a complete directory reconfiguration, not a partial
     * patch: any previously customised directory in those four groups is
     * overwritten. Non-directory config (build, export prefix, caching, flags)
     * is left untouched.
     */
    public function withLayout(ProjectLayout $layout): self
    {
        return $this->with([
            'srcDirs' => [$layout->getSrcDir()],
            'testDirs' => [$layout->getTestDir()],
            'formatDirs' => $layout->getFormatDirs(),
            'exportConfig' => $this->exportConfig->withFromDirectories($layout->getExportFromDirs()),
        ]);
    }

    /**
     * Directories scanned for Phel source namespaces (relative to the project
     * root). Used by `run`, `test`, `build`, and namespace resolution.
     * Default: `['src']`.
     *
     * @param list<string> $list
     */
    public function withSrcDirs(array $list): self
    {
        return $this->with(['srcDirs' => $list]);
    }

    /**
     * Directories scanned for test namespaces by `phel test`.
     * Default: `['tests']`.
     *
     * @param list<string> $list
     */
    public function withTestDirs(array $list): self
    {
        return $this->with(['testDirs' => $list]);
    }

    /**
     * Composer vendor directory, used to locate Phel dependencies. Must be
     * relative to the project root. Default: `'vendor'`.
     */
    public function withVendorDir(string $dir): self
    {
        return $this->with(['vendorDir' => $dir]);
    }

    /**
     * File that runtime/compile errors are appended to. Default:
     * `'.phel/error.log'`.
     */
    public function withErrorLogFile(string $filepath): self
    {
        return $this->with(['errorLogFile' => $filepath]);
    }

    /**
     * Configure the build value object.
     *
     * Pass a `PhelBuildConfig` to replace it wholesale (this overwrites anything
     * set via the flattened build withers, so call it first). Or pass a
     * configurator closure to patch the current build config in place, which
     * composes cleanly with the flattened withers regardless of call order:
     *
     *     ->withBuildConfig(fn (PhelBuildConfig $b) => $b->withDestDir('dist'))
     *
     * @param callable(PhelBuildConfig):PhelBuildConfig|PhelBuildConfig $buildConfig
     */
    public function withBuildConfig(PhelBuildConfig|callable $buildConfig): self
    {
        $resolved = $buildConfig instanceof PhelBuildConfig
            ? $buildConfig
            : $buildConfig($this->buildConfig);

        return $this->with(['buildConfig' => $resolved]);
    }

    /**
     * Configure the export value object.
     *
     * Pass a `PhelExportConfig` to replace it wholesale (this overwrites anything
     * set via the flattened export withers and resets unspecified fields to their
     * defaults, so call it first). Or pass a configurator closure to patch the
     * current export config in place, which composes with the flattened withers
     * regardless of call order:
     *
     *     ->withExportConfig(fn (PhelExportConfig $e) => $e->withNamespacePrefix('App'))
     *
     * @param callable(PhelExportConfig):PhelExportConfig|PhelExportConfig $exportConfig
     */
    public function withExportConfig(PhelExportConfig|callable $exportConfig): self
    {
        $resolved = $exportConfig instanceof PhelExportConfig
            ? $exportConfig
            : $exportConfig($this->exportConfig);

        return $this->with(['exportConfig' => $resolved]);
    }

    /**
     * Flattens the build namespace onto PhelConfig.
     *
     * Only the namespace is set here; the entry-point PHP path is left to
     * PhelBuildConfig's lazy derivation (`<destDir>/index.php`). This keeps the
     * build withers order-independent: `withMainPhelNamespace()->withBuildDestDir('dist')`
     * and the reverse both yield `dist/index.php`. Zero-config projects still
     * derive `out/index.php` from the default dest dir.
     */
    public function withMainPhelNamespace(string $namespace): self
    {
        return $this->with(['buildConfig' => $this->buildConfig->withMainPhelNamespace($namespace)]);
    }

    /**
     * Entry-point PHP file written by `phel build`. A value containing `/` is
     * used verbatim; a bare filename is placed under the build dest dir; a `.php`
     * extension is appended if missing. Leave unset to derive `<destDir>/index.php`.
     */
    public function withMainPhpPath(string $path): self
    {
        return $this->with(['buildConfig' => $this->buildConfig->withMainPhpPath($path)]);
    }

    /**
     * Output directory for compiled PHP written by `phel build`.
     * Default: `'out'`.
     */
    public function withBuildDestDir(string $dir): self
    {
        return $this->with(['buildConfig' => $this->buildConfig->withDestDir($dir)]);
    }

    /**
     * PHP namespace prefix prepended to namespaces generated by `phel export`.
     * Default: `'PhelGenerated'`.
     */
    public function withExportNamespacePrefix(string $prefix): self
    {
        return $this->with(['exportConfig' => $this->exportConfig->withNamespacePrefix($prefix)]);
    }

    /**
     * Directory where `phel export` writes the generated PHP wrappers.
     * Default: `'src/PhelGenerated'`.
     */
    public function withExportTargetDirectory(string $dir): self
    {
        return $this->with(['exportConfig' => $this->exportConfig->withTargetDirectory($dir)]);
    }

    /**
     * Source directories scanned by `phel export` for `^{:export true}` fns.
     * Default: `['src']`.
     *
     * @param list<string> $dirs
     */
    public function withExportFromDirectories(array $dirs): self
    {
        return $this->with(['exportConfig' => $this->exportConfig->withFromDirectories($dirs)]);
    }

    /**
     * Skip files during `phel build`. Each entry is matched as a substring
     * against the source file path; a matching file is not compiled and not
     * included in the output. Default: `[]`.
     *
     * @param list<string> $list
     */
    public function withIgnoreWhenBuilding(array $list): self
    {
        return $this->with(['ignoreWhenBuilding' => $list]);
    }

    /**
     * Bypass the incremental cache for selected files during `phel build`. Each
     * entry is matched as a substring against the compiled output path; a
     * matching file is recompiled on every build. Default: `[]`.
     *
     * @param list<string> $list
     */
    public function withNoCacheWhenBuilding(array $list): self
    {
        return $this->with(['noCacheWhenBuilding' => $list]);
    }

    /**
     * Keep intermediate compilation artifacts in the temp dir instead of
     * cleaning them up (useful for debugging the compiler). Default: `false`.
     */
    public function withKeepGeneratedTempFiles(bool $flag = true): self
    {
        return $this->with(['keepGeneratedTempFiles' => $flag]);
    }

    /**
     * The system temp dir under `/phel-<uid>/tmp`, one per user: the dir is
     * owner-only, so on a host where `/tmp` is shared a common path would lock
     * every user but the first out. Plain `/phel/tmp` on Windows, whose temp
     * dir is per user already.
     */
    public static function defaultTempDir(): string
    {
        $uid = CurrentUser::id();
        $user = $uid === null ? '' : '-' . $uid;

        return sys_get_temp_dir() . self::PHEL_TEMP_SUBDIR . $user . '/tmp';
    }

    /**
     * Directory for transient compilation artifacts (e.g. `(load ...)` output).
     * Default: {@see defaultTempDir()}. Distinct from the cache dir, which
     * holds persistent caches.
     */
    public function withTempDir(string $dir): self
    {
        return $this->with(['tempDir' => $dir]);
    }

    /**
     * Directory for persistent caches (namespace + compiled-code). Relative to
     * the project root; the `PHEL_CACHE_DIR` env var overrides it.
     * Default: `'.phel/cache'`.
     */
    public function withCacheDir(string $dir): self
    {
        // Trailing separators are normalized by the constructor.
        return $this->with(['cacheDir' => $dir]);
    }

    /**
     * Directories scanned by `phel format`. Default: `['src', 'tests']`.
     *
     * @param list<string> $list
     */
    public function withFormatDirs(array $list): self
    {
        return $this->with(['formatDirs' => $list]);
    }

    /**
     * Globs `phel format` skips, matched against each discovered path as given
     * and relative to the working directory (`*` spans directories, as in
     * `phel lint`): generated data files, vendored trees. Unioned with
     * `--exclude`. Default: none.
     *
     * @param list<string> $patterns
     */
    public function withFormatExclude(array $patterns): self
    {
        return $this->with(['formatExclude' => $patterns]);
    }

    /**
     * Directories Gacela scans for app modules (facades, factories, providers).
     *
     * Default `[]` keeps Gacela's own default: walk the whole project root.
     * That walk `class_exists()`-loads every PHP file it finds outside
     * `vendor/`, so a single file that cannot be loaded standalone (a test
     * helper extending a `final` constructor, say) turns `phel list:modules`
     * and `phel cache:warm` into a fatal. Naming the source roots here keeps
     * discovery away from `tests/` (#2787).
     *
     * Only relevant to projects that actually define Gacela modules; leave it
     * unset otherwise.
     *
     * @param list<string> $paths
     */
    public function withAppModulePaths(array $paths): self
    {
        return $this->with(['appModulePaths' => $paths]);
    }

    /**
     * Compile and run `(assert ...)` forms. When disabled, assertion code is
     * stripped from the compiled output. Default: `true`.
     */
    public function withEnableAsserts(bool $flag = true): self
    {
        return $this->with(['enableAsserts' => $flag]);
    }

    /**
     * Emit compiler warnings when deprecated symbols/forms are used.
     * Default: `false`.
     */
    public function withWarnDeprecations(bool $flag = true): self
    {
        return $this->with(['warnDeprecations' => $flag]);
    }

    /**
     * Cache parsed namespace metadata (file-to-namespace mapping and load
     * dependencies) in `<cacheDir>/namespace-cache.php`, so builds skip
     * re-scanning `(ns ...)` forms. Distinct from the compiled-code cache.
     * Default: `true`.
     */
    public function withEnableNamespaceCache(bool $flag = true): self
    {
        return $this->with(['enableNamespaceCache' => $flag]);
    }

    /**
     * Cache the compiled PHP output per source file (keyed by content hash) in
     * `<cacheDir>/compiled/`, so unchanged files are not recompiled. Invalidated
     * when the source or optimization level changes. Default: `true`.
     */
    public function withEnableCompiledCodeCache(bool $flag = true): self
    {
        return $this->with(['enableCompiledCodeCache' => $flag]);
    }

    /**
     * Cache the front-half compiler output (lex -> parse -> read) per source
     * string in `<cacheDir>/read-result/`, so a warm rebuild skips straight to
     * analysis + emission. Assumes deterministic reads (no side-effecting reader
     * tag handlers). Opt-in and experimental. Default: `false`.
     */
    public function withEnableIntermediateCache(bool $flag = true): self
    {
        return $this->with(['enableIntermediateCache' => $flag]);
    }

    /**
     * Redirect the entire per-project state directory (`.phel/` by default)
     * to a different location. Useful when the project lives behind a web
     * server: e.g. a WordPress plugin can move state out of the document
     * root via `withPhelDir('/var/cache/phel')`. Honors `PHEL_DIR` env var
     * as a higher-priority override.
     */
    public function withPhelDir(string $dir): self
    {
        return $this->with(['phelDir' => $dir]);
    }

    /**
     * Set the compiler optimization level applied by `phel build`, `phel run`,
     * and `phel test` (REPL and nREPL always stay at 0). Negative values are
     * clamped to 0. Level 2 enables `^:pure` call-site inlining and
     * self-recursive tail-call rewriting.
     */
    public function withOptimizationLevel(int $level): self
    {
        return $this->with(['optimizationLevel' => max(0, $level)]);
    }

    /**
     * When enabled, `phel build` removes symbol metadata (source locations,
     * docstrings, arglists, arity info) from the compiled output. Meta is
     * only consumed at compile time, so a deployed artifact loads faster
     * and smaller without it — but runtime introspection (`phel doc`,
     * `(meta ...)`) over the built defs returns nil, and every build with
     * the flag flipped forces a full recompile. Intended for production
     * builds only.
     */
    public function withStripSymbolMeta(bool $strip = true): self
    {
        return $this->with(['stripSymbolMeta' => $strip]);
    }

    /**
     * Environment variables that take part in the compiled-code cache key.
     *
     * The cache is keyed by source content, so a macro that reads
     * `(php/getenv "MY_MODE")` bakes the current value into the PHP it emits
     * and a later run with another value is served the previous expansion.
     * Naming the variable here makes that flip a cache miss. Values are only
     * hashed, never stored, so a secret can be declared safely.
     *
     * Every declared variable feeds one fingerprint shared by all entries, so
     * flipping a value recompiles the whole project; a config that alternates
     * between values is better off with a `cache-dir` per value. Default: none.
     *
     * @param list<string> $names
     */
    public function withCacheEnvVars(array $names): self
    {
        return $this->with(['cacheEnvVars' => $names]);
    }

    /**
     * Validate the configuration and return any errors found.
     *
     * @return list<string> List of validation errors (empty if valid)
     */
    public function validate(): array
    {
        return new PhelConfigValidator()->validate($this);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            self::SRC_DIRS => $this->srcDirs,
            self::TEST_DIRS => $this->testDirs,
            self::VENDOR_DIR => $this->vendorDir,
            self::ERROR_LOG_FILE => $this->errorLogFile,
            self::BUILD_CONFIG => $this->buildConfig->jsonSerialize(),
            self::EXPORT_CONFIG => $this->exportConfig->jsonSerialize(),
            self::IGNORE_WHEN_BUILDING => $this->ignoreWhenBuilding,
            self::NO_CACHE_WHEN_BUILDING => $this->noCacheWhenBuilding,
            self::KEEP_GENERATED_TEMP_FILES => $this->keepGeneratedTempFiles,
            self::TEMP_DIR => $this->tempDir,
            self::FORMAT_DIRS => $this->formatDirs,
            self::FORMAT_EXCLUDE => $this->formatExclude,
            self::APP_MODULE_PATHS => $this->appModulePaths,
            self::ASSERTS_ENABLED => $this->enableAsserts,
            self::WARN_DEPRECATIONS => $this->warnDeprecations,
            self::ENABLE_NAMESPACE_CACHE => $this->enableNamespaceCache,
            self::ENABLE_COMPILED_CODE_CACHE => $this->enableCompiledCodeCache,
            self::ENABLE_INTERMEDIATE_CACHE => $this->enableIntermediateCache,
            self::CACHE_DIR => $this->cacheDir,
            self::PHEL_DIR => $this->phelDir,
            self::OPTIMIZATION_LEVEL => $this->optimizationLevel,
            self::STRIP_SYMBOL_META => $this->stripSymbolMeta,
            self::CACHE_ENV_VARS => $this->cacheEnvVars,
        ];
    }

    /**
     * Users write `/` on every OS. On Windows `\` also counts, and a root (`C:/`, `\`) keeps its separator.
     */
    private function withoutTrailingSeparator(string $dir): string
    {
        if (DIRECTORY_SEPARATOR === '/') {
            return rtrim($dir, '/');
        }

        $trimmed = rtrim($dir, '/\\');

        return $trimmed === '' || preg_match('/^[A-Za-z]:$/', $trimmed) === 1 ? $dir : $trimmed;
    }

    /**
     * Internal builder: returns a new instance with the supplied fields
     * overridden. Each public `with*()` method delegates to this, allowing
     * single-line immutable updates.
     *
     * The parameter is a partial shape keyed by constructor parameter name, and
     * every field is forwarded as an explicit named argument. That keeps each
     * value typed end to end (a dynamic `...[...$base, ...$overrides]` spread
     * collapses to `mixed` for both phpstan and psalm). Keep the keys and types
     * in sync with the constructor.
     *
     * @param array{
     *     srcDirs?: list<string>,
     *     testDirs?: list<string>,
     *     vendorDir?: string,
     *     errorLogFile?: string,
     *     exportConfig?: PhelExportConfig,
     *     buildConfig?: PhelBuildConfig,
     *     ignoreWhenBuilding?: list<string>,
     *     noCacheWhenBuilding?: list<string>,
     *     keepGeneratedTempFiles?: bool,
     *     tempDir?: string,
     *     cacheDir?: string,
     *     formatDirs?: list<string>,
     *     formatExclude?: list<string>,
     *     appModulePaths?: list<string>,
     *     enableAsserts?: bool,
     *     warnDeprecations?: bool,
     *     enableNamespaceCache?: bool,
     *     enableCompiledCodeCache?: bool,
     *     enableIntermediateCache?: bool,
     *     phelDir?: string,
     *     optimizationLevel?: int,
     *     stripSymbolMeta?: bool,
     *     cacheEnvVars?: list<string>,
     * } $overrides
     */
    private function with(array $overrides): self
    {
        return new self(
            srcDirs: $overrides['srcDirs'] ?? $this->srcDirs,
            testDirs: $overrides['testDirs'] ?? $this->testDirs,
            vendorDir: $overrides['vendorDir'] ?? $this->vendorDir,
            errorLogFile: $overrides['errorLogFile'] ?? $this->errorLogFile,
            exportConfig: $overrides['exportConfig'] ?? $this->exportConfig,
            buildConfig: $overrides['buildConfig'] ?? $this->buildConfig,
            ignoreWhenBuilding: $overrides['ignoreWhenBuilding'] ?? $this->ignoreWhenBuilding,
            noCacheWhenBuilding: $overrides['noCacheWhenBuilding'] ?? $this->noCacheWhenBuilding,
            keepGeneratedTempFiles: $overrides['keepGeneratedTempFiles'] ?? $this->keepGeneratedTempFiles,
            tempDir: $overrides['tempDir'] ?? $this->tempDir,
            cacheDir: $overrides['cacheDir'] ?? $this->cacheDir,
            formatDirs: $overrides['formatDirs'] ?? $this->formatDirs,
            formatExclude: $overrides['formatExclude'] ?? $this->formatExclude,
            appModulePaths: $overrides['appModulePaths'] ?? $this->appModulePaths,
            enableAsserts: $overrides['enableAsserts'] ?? $this->enableAsserts,
            warnDeprecations: $overrides['warnDeprecations'] ?? $this->warnDeprecations,
            enableNamespaceCache: $overrides['enableNamespaceCache'] ?? $this->enableNamespaceCache,
            enableCompiledCodeCache: $overrides['enableCompiledCodeCache'] ?? $this->enableCompiledCodeCache,
            enableIntermediateCache: $overrides['enableIntermediateCache'] ?? $this->enableIntermediateCache,
            phelDir: $overrides['phelDir'] ?? $this->phelDir,
            optimizationLevel: $overrides['optimizationLevel'] ?? $this->optimizationLevel,
            stripSymbolMeta: $overrides['stripSymbolMeta'] ?? $this->stripSymbolMeta,
            cacheEnvVars: $overrides['cacheEnvVars'] ?? $this->cacheEnvVars,
        );
    }

}
