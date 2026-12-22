<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use ParseError;
use Phel;
use Phel\Build\BuildFacade;
use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\Cache\DependencyTrackerInterface;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Build\Domain\Compile\CompiledSecondaryStore;
use Phel\Build\Domain\Extractor\FirstFormExtractor;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Lang\Registry;
use Phel\Lang\TypeInterface;
use Phel\Shared\CompiledFile;
use Phel\Shared\CompiledSourceHash;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use RuntimeException;
use Throwable;

use function array_all;
use function array_diff;
use function is_file;
use function preg_replace;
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
     * Per-process record of namespaces whose env data was already restored
     * from cache. Restoring re-iterates every refer/alias of a namespace, so
     * repeating it for `phel.core` or other large namespaces during a single
     * `bin/phel test` run is pure overhead.
     *
     * @var array<string, true>
     */
    private static array $restoredNamespaces = [];

    public function __construct(
        private readonly CompilerFacadeInterface $compilerFacade,
        private readonly NamespaceExtractorInterface $namespaceExtractor,
        private readonly ?CompiledCodeCacheInterface $compiledCodeCache = null,
        private readonly FirstFormExtractor $firstFormExtractor = new FirstFormExtractor(),
        private readonly ?DependencyTrackerInterface $dependencyTracker = null,
        private readonly int $optimizationLevel = CompileOptions::DEFAULT_OPTIMIZATION_LEVEL,
        private readonly ?CompiledSecondaryStore $compiledSecondaryStore = null,
        private readonly string $cacheEnvFingerprint = '',
    ) {}

    /**
     * Reset the per-process namespace restoration cache. Tests should call
     * this between scenarios so static state does not leak across runs.
     */
    public static function resetState(): void
    {
        self::$restoredNamespaces = [];
    }

    public function evalFile(string $src): CompiledFile
    {
        $code = @file_get_contents($src);
        if ($code === false) {
            $error = error_get_last();
            throw new RuntimeException(sprintf(
                'Unable to read file "%s": %s',
                $src,
                $error['message'] ?? 'unknown error',
            ));
        }

        $namespaceInfo = $this->namespaceExtractor->getNamespaceFromFile($src);
        $compiledFile = $this->evaluate($src, $code, $namespaceInfo);

        // A file that defines nothing leaves no trace of its namespace, and the
        // `ns` form of one that requires it would run it a second time.
        Registry::getInstance()->registerNamespace(new Munge()->encodeRegistryKey($namespaceInfo->getNamespace()));

        return $compiledFile;
    }

    private function evaluate(string $src, string $code, NamespaceInformation $namespaceInfo): CompiledFile
    {
        $namespace = $namespaceInfo->getNamespace();

        $precompiledSibling = $this->precompiledSiblingPath($src);
        if ($precompiledSibling !== null) {
            $this->compilerFacade->initializeGlobalEnvironment();
            // #2673: `require_once`, not `require` — the primary forward-declares
            // defs (`map`/`seq`/`nil?`) as null and refills them via `require_once`
            // secondaries; a second plain `require` re-nulls them while the secondaries no-op.
            /** @psalm-suppress UnresolvableInclude */
            require_once $precompiledSibling;

            return new CompiledFile($src, $precompiledSibling, $namespace);
        }

        if ($this->compiledCodeCache instanceof CompiledCodeCacheInterface) {
            $sourceHash = $this->sourceHash($code);
            $cachedPath = $this->compiledCodeCache->get($src, $sourceHash);

            if ($cachedPath !== null && $this->isAllItRequiresLoaded($namespaceInfo)) {
                $this->compilerFacade->initializeGlobalEnvironment();
                try {
                    if (!isset(self::$restoredNamespaces[$namespace])) {
                        $envData = $this->compiledCodeCache->getEnvironment($namespace);

                        if ($envData !== null) {
                            $this->compilerFacade->restoreNamespaceEnvironmentData($namespace, $envData);
                        } else {
                            // The replay below reports what this `ns` form carries.
                            $this->compilerFacade->withoutDeprecations(
                                fn() => $this->analyzeNsForm($code, $src),
                            );
                        }

                        self::$restoredNamespaces[$namespace] = true;
                    }

                    /** @psalm-suppress UnresolvableInclude */
                    require $cachedPath;

                    // What the cold compile of this source said is said again:
                    // a deprecation is found while compiling, and a warm cache
                    // used to hide every one of them (#3222).
                    $this->compilerFacade->replayDeprecations($this->compiledCodeCache->getDeprecations($src));

                    if ($this->isPartOfBuild($namespaceInfo)) {
                        $this->compiledSecondaryStore?->put($src, (string) file_get_contents($cachedPath));
                    }

                    return new CompiledFile($src, $cachedPath, $namespace);
                } catch (ParseError) {
                    $this->compiledCodeCache->markFailed($src, $namespace, $sourceHash);
                } catch (Throwable $e) {
                    $this->compiledCodeCache->markFailed($src, $namespace, $sourceHash);
                    throw $e;
                }
            }

            // What depends on a source that fails was compiled against the part
            // that ran. That stays right for as long as the same source fails.
            $hasFailedBefore = $this->compiledCodeCache->hasFailed($src, $sourceHash);
            if ($cachedPath === null && !$hasFailedBefore && $this->compiledCodeCache->has($src)) {
                // Stale cache entry: the source changed.
                $this->dependencyTracker?->invalidateDependentsOf($namespace, $this->compiledCodeCache);
            }

            // Fresh compile: register dependencies so future runs can cascade
            // invalidations. Skipped on cache hit since the previous fresh
            // compile already registered them.
            if ($this->dependencyTracker instanceof DependencyTrackerInterface) {
                $this->dependencyTracker->registerDependencies(
                    $src,
                    $namespace,
                    $namespaceInfo->getDependencies(),
                );
            }

            $options = new CompileOptions()
                ->setSource(SourceFilePath::normalize($src))
                ->setIsEnabledSourceMaps(true)
                ->setOptimizationLevel($this->optimizationLevel);

            try {
                $result = $this->compilerFacade->compileForCache($code, $options);
            } catch (Throwable $e) {
                $this->compiledCodeCache->markFailed($src, $namespace, $sourceHash);
                throw $e;
            }

            if ($hasFailedBefore) {
                $this->dependencyTracker?->invalidateDependentsOf($namespace, $this->compiledCodeCache);
            }

            $this->compiledCodeCache->put($src, $namespace, $sourceHash, $result->getCodeWithSourceMap(), $result->getDeprecations());

            if ($this->isPartOfBuild($namespaceInfo)) {
                $this->compiledSecondaryStore?->put($src, "<?php\n" . $result->getCodeWithSourceMap());
            }

            $envData = $this->compilerFacade->getNamespaceEnvironmentData($namespace);
            $this->compiledCodeCache->putEnvironment($namespace, $envData);

            return new CompiledFile(
                $src,
                $this->compiledCodeCache->getCompiledPath($src, $namespace),
                $namespace,
            );
        }

        $options = new CompileOptions()
            ->setSource(SourceFilePath::normalize($src))
            ->setIsEnabledSourceMaps(true)
            ->setOptimizationLevel($this->optimizationLevel);

        // With no persistent cache there is nowhere for the harvester to pick up
        // a built `(load ...)` secondary. During a build, capture the compiled
        // PHP here — the one point the registry is warm in the right order — so
        // the harvester can still emit `out/<ns>/*.php`. `compileForCache()`
        // evaluates each form as it emits (so later forms still resolve) and
        // produces the same cache-mode output (forward-decl guards + inline
        // source map) the harvester would otherwise copy from the cache. The
        // harvester strips the first line, so the harvested file is byte-identical
        // whether it came from the cache or from here.
        if ($this->compiledSecondaryStore instanceof CompiledSecondaryStore && BuildFacade::isBuildMode()) {
            $result = $this->compilerFacade->compileForCache($code, $options);
            $this->compiledSecondaryStore->put($src, "<?php\n" . $result->getCodeWithSourceMap());

            return new CompiledFile($src, '', $namespace);
        }

        $this->compilerFacade->eval($code, $options);

        return new CompiledFile($src, '', $namespace);
    }

    /**
     * A build writes the parts it ran next to their primary when all have run.
     * The cache is no place to find them then: a part that changed takes the
     * others of its namespace out of it.
     */
    private function isPartOfBuild(NamespaceInformation $namespaceInfo): bool
    {
        return BuildFacade::isBuildMode() && !$namespaceInfo->isPrimaryDefinition();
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
            static fn(string $required): bool => Phel::isNamespaceLoaded(
                FrameworkNamespaces::clojureTarget($required) ?? Munge::canonicalNs($required),
            ),
        );
    }

    private function sourceHash(string $code): string
    {
        return CompiledSourceHash::of($code, $this->optimizationLevel, $this->cacheEnvFingerprint);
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
        // (including `(load ...)` secondaries harvested from the cache), so the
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

    private function analyzeNsForm(string $code, string $src): void
    {
        try {
            $nsFormText = $this->firstFormExtractor->extract($code);
            $tokenStream = $this->compilerFacade->lexString($nsFormText, $src);

            while (true) {
                $parseTree = $this->compilerFacade->parseNext($tokenStream);

                if (!$parseTree instanceof NodeInterface) {
                    break;
                }

                if ($parseTree instanceof TriviaNodeInterface) {
                    continue;
                }

                $readerResult = $this->compilerFacade->read($parseTree);
                /** @var bool|float|int|string|TypeInterface|null $ast */
                $ast = $readerResult->getAst();
                $this->compilerFacade->analyze(
                    $ast,
                    $this->compilerFacade->emptyNodeEnvironment(),
                );

                break;
            }
        } catch (Throwable) {
            // Analysis failure is non-fatal
        }
    }
}
