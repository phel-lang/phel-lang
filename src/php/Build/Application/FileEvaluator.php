<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use ParseError;
use Phel;
use Phel\Build\BuildFacade;
use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Build\Domain\Compile\CompiledSecondaryStore;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Lang\Registry;
use Phel\Shared\CompiledFile;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use RuntimeException;
use Throwable;

use function array_all;
use function array_diff;
use function array_keys;
use function is_file;
use function preg_replace;
use function realpath;
use function sprintf;
use function strlen;

/**
 * @phpstan-import-type SerializedNamespaceEnvironment from CompilerFacadeInterface
 *
 * @internal
 */
final class FileEvaluator
{
    /**
     * What each namespace was restored to in this process. Restoring goes over
     * every refer and alias, and the parts of a large namespace such as
     * `phel.core` all hold the same.
     *
     * @var array<string, SerializedNamespaceEnvironment>
     */
    private static array $restoredEnvironments = [];

    public function __construct(
        private readonly CompilerFacadeInterface $compilerFacade,
        private readonly NamespaceExtractorInterface $namespaceExtractor,
        private readonly LoadedSources $loadedSources,
        private readonly ?CompiledCodeCacheInterface $compiledCodeCache = null,
        private readonly int $optimizationLevel = CompileOptions::DEFAULT_OPTIMIZATION_LEVEL,
        private readonly ?CompiledSecondaryStore $compiledSecondaryStore = null,
    ) {}

    /**
     * Reset the per-process namespace restoration cache. Tests should call
     * this between scenarios so static state does not leak across runs.
     */
    public static function resetState(): void
    {
        self::$restoredEnvironments = [];
    }

    public function evalFile(string $src): CompiledFile
    {
        $precompiledSibling = $this->precompiledSiblingPath($src);
        $code = $precompiledSibling === null ? $this->read($src) : null;
        $namespaceInfo = $this->namespaceExtractor->getNamespaceFromFile($src);
        $file = $this->loadedSources->start($namespaceInfo, SourceFilePath::normalize($src), $code, $this->optimizationLevel);
        try {
            $compiledFile = $code === null
                ? $this->runPrecompiled($src, (string) $precompiledSibling, $namespaceInfo)
                : $this->runFromCache($src, $namespaceInfo, $file) ?? $this->compile($src, $code, $namespaceInfo, $file);
        } catch (Throwable $throwable) {
            $this->loadedSources->fail($file);

            throw $throwable;
        }

        $this->loadedSources->finish($file);

        // A file that defines nothing leaves no trace of its namespace, and the
        // `ns` form of one that requires it would run it a second time.
        Registry::getInstance()->registerNamespace(new Munge()->encodeRegistryKey($namespaceInfo->getNamespace()));

        return $compiledFile;
    }

    private function runPrecompiled(string $src, string $precompiledSibling, NamespaceInformation $namespaceInfo): CompiledFile
    {
        $this->compilerFacade->initializeGlobalEnvironment();
        // #2673: `require_once`, not `require` — the primary forward-declares
        // defs (`map`/`seq`/`nil?`) as null and refills them via `require_once`
        // secondaries; a second plain `require` re-nulls them while the secondaries no-op.
        /** @psalm-suppress UnresolvableInclude */
        require_once $precompiledSibling;

        return new CompiledFile($src, $precompiledSibling, $namespaceInfo->getNamespace());
    }

    private function runFromCache(string $src, NamespaceInformation $namespaceInfo, LoadingFile $file): ?CompiledFile
    {
        if (!$this->compiledCodeCache instanceof CompiledCodeCacheInterface || !$this->isAllItRequiresLoaded($namespaceInfo)) {
            return null;
        }

        $namespace = $namespaceInfo->getNamespace();
        $key = $this->loadedSources->key($file);
        $entry = $key === null ? null : $this->compiledCodeCache->find($src, $namespace, $key);
        if (!$entry instanceof CompiledEntry || !$this->loadedSources->isCurrent($file, $entry)) {
            return null;
        }

        $this->loadedSources->noteUses($file, array_keys($entry->uses));
        $this->compilerFacade->initializeGlobalEnvironment();
        $this->restoreEnvironment($namespace, $entry->environment);
        $compiledPath = $this->compiledCodeCache->getCompiledPath($src, $namespace);
        try {
            /** @psalm-suppress UnresolvableInclude */
            require $compiledPath;
        } catch (ParseError $parseError) {
            // A damaged file did not start to run.
            if (realpath($parseError->getFile()) === realpath($compiledPath)) {
                return null;
            }

            throw $parseError;
        }

        if ($file->loads !== $entry->loads) {
            // A `load` that depends on the moment took another file than when
            // this was compiled, so the code does not go with it.
            $this->loadedSources->distrust($file);
            $this->compiledCodeCache->remove($src, $namespace);
        }

        // What the cold compile of this source said is said again: a deprecation
        // is found while compiling, and a warm cache used to hide every one of
        // them (#3222).
        $this->compilerFacade->replayDeprecations($entry->deprecations);

        if ($this->isPartOfBuild($namespaceInfo)) {
            $this->compiledSecondaryStore?->put($src, $this->read($compiledPath));
        }

        return new CompiledFile($src, $compiledPath, $namespace);
    }

    /**
     * @param SerializedNamespaceEnvironment $environment
     */
    private function restoreEnvironment(string $namespace, array $environment): void
    {
        if ((self::$restoredEnvironments[$namespace] ?? null) !== $environment) {
            $this->compilerFacade->restoreNamespaceEnvironmentData($namespace, $environment);
            self::$restoredEnvironments[$namespace] = $environment;
        }
    }

    private function compile(string $src, string $code, NamespaceInformation $namespaceInfo, LoadingFile $file): CompiledFile
    {
        $namespace = $namespaceInfo->getNamespace();
        $options = new CompileOptions()
            ->setSource(SourceFilePath::normalize($src))
            ->setIsEnabledSourceMaps(true)
            ->setOptimizationLevel($this->optimizationLevel);

        $isForBuild = $this->compiledSecondaryStore instanceof CompiledSecondaryStore && BuildFacade::isBuildMode();
        if (!$this->compiledCodeCache instanceof CompiledCodeCacheInterface && !$isForBuild) {
            $this->compilerFacade->eval($code, $options);

            return new CompiledFile($src, '', $namespace);
        }

        // `compileForCache()` evaluates each form as it emits (so later forms
        // still resolve) and produces the same output with a cache and without
        // (forward-decl guards + inline source map). A build strips the first
        // line, so the file it writes is byte-identical either way.
        unset(self::$restoredEnvironments[$namespace]);
        $result = $this->compilerFacade->compileForCache($code, $options);
        if ($this->isPartOfBuild($namespaceInfo)) {
            $this->compiledSecondaryStore?->put($src, "<?php\n" . $result->getCodeWithSourceMap());
        }

        $uses = $this->loadedSources->noteUses($file, $result->getUsedNamespaces());
        $key = $this->loadedSources->key($file);
        if ($key === null || !$this->compiledCodeCache instanceof CompiledCodeCacheInterface) {
            return new CompiledFile($src, '', $namespace);
        }

        $this->compiledCodeCache->put($src, $namespace, new CompiledEntry(
            $key,
            $file->loadedBefore,
            $file->loads,
            $uses,
            $this->compilerFacade->getNamespaceEnvironmentData($namespace),
            $result->getDeprecations(),
        ), $result->getCodeWithSourceMap());

        return new CompiledFile($src, $this->compiledCodeCache->getCompiledPath($src, $namespace), $namespace);
    }

    /**
     * A build writes the parts it ran next to their primary when all have run.
     * They do not come from the cache then, which can be off.
     */
    private function isPartOfBuild(NamespaceInformation $namespaceInfo): bool
    {
        return $this->compiledSecondaryStore?->isOpen() === true && !$namespaceInfo->isPrimaryDefinition();
    }

    private function read(string $file): string
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            $error = error_get_last();
            throw new RuntimeException(sprintf('Unable to read file "%s": %s', $file, $error['message'] ?? 'unknown error'));
        }

        return $content;
    }

    /**
     * The cached code does not load what it requires, the runner does. What it
     * did not find, such as a helper beside a script, is loaded or reported by
     * the `ns` form of a fresh compile.
     */
    private function isAllItRequiresLoaded(NamespaceInformation $namespaceInfo): bool
    {
        return array_all(
            // `phel.core` is there before any other file runs.
            array_diff($namespaceInfo->getDependencies(), [CompilerConstants::PHEL_CORE_NAMESPACE]),
            static fn(string $required): bool => Phel::isNamespaceLoaded(Munge::canonicalNs($required))
                || Phel::isNamespaceLoaded(FrameworkNamespaces::clojureTarget($required) ?? $required),
        );
    }

    /**
     * Returns the path of a precompiled `.php` sibling shipped next to a
     * `.phel`/`.cljc` source (the stdlib bundled in the PHAR), or null when
     * none applies.
     *
     * When present, the sibling is `require_once`d directly, skipping the
     * lex/parse/analyze/emit pipeline and the compiled-code cache entirely:
     * running the compiled file registers every definition (with macro meta)
     * in the runtime registry, which is all the analyzer needs to resolve
     * those symbols when it later compiles user code. The file must carry the
     * current build stamp so stale artifacts and unrelated PHP siblings
     * fall back to recompiling the source.
     */
    private function precompiledSiblingPath(string $src): ?string
    {
        // `phel build` must compile every namespace into its output tree
        // (including the `(load ...)` secondaries it runs), so the
        // runtime fast path is disabled while building a deployable artifact —
        // otherwise a bundled sibling would short-circuit compilation and the
        // emitted tree would miss those secondaries.
        if (BuildFacade::isBuildMode()) {
            return null;
        }

        $sibling = preg_replace('/\.(phel|cljc)$/i', '.php', $src);
        if ($sibling === null || $sibling === $src || !is_file($sibling)) {
            return null;
        }

        $head = @file_get_contents($sibling, length: strlen(BuiltFilePreamble::prepend('')));
        if ($head === false || !BuiltFilePreamble::isCurrent($head)) {
            return null;
        }

        return $sibling;
    }
}
