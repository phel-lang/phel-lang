<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Exceptions\DuplicateDefinitionException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\BuildConstants;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Munge;
use Phel\Shared\ReplConstants;

use function array_key_exists;
use function array_key_last;
use function array_pop;
use function array_values;
use function in_array;
use function strtolower;

/**
 * @phpstan-import-type EnvironmentSnapshot from GlobalEnvironmentInterface
 *
 * @phpstan-type AnalysisSnapshot array{
 *     environment: EnvironmentSnapshot,
 *     definitionLocations: array<string, array<string, SourceLocation>>,
 *     compileTimeMeta: array<string, array<string, PersistentMapInterface<mixed, mixed>>>,
 *     defFnNodes: array<string, array<string, FnNodeInterface>>,
 *     interfaceMethods: array<string, array<string, list<string>>>,
 *     analysisOnlyDefinitions: array<string, array<string, int>>,
 * }
 *
 * @internal
 */
final class GlobalEnvironment implements GlobalEnvironmentInterface
{
    private string $ns = 'user';

    /** @var array<string, array<string, bool>> */
    private array $definitions = [];

    /**
     * Where each definition was first seen, so a redefinition can name the
     * site it collides with. Kept beside `definitions` rather than inside it:
     * a symbol reaching `def` without a location still has to register.
     *
     * @var array<string, array<string, SourceLocation>>
     */
    private array $definitionLocations = [];

    /**
     * Compile-time metadata stash for definitions analyzed in the
     * current session. Lets `getDefinition` return a richer map than
     * the runtime registry can offer for forms that have not yet been
     * evaluated (e.g. a `defn` followed by a call to it in the same
     * file under compile-only flows).
     *
     * @var array<string, array<string, PersistentMapInterface<mixed, mixed>>>
     */
    private array $compileTimeMeta = [];

    /**
     * Compile-time AST stash for `defn` bodies analyzed in the current
     * session, keyed by `(namespace, name)`. Populated by `DefSymbol` for
     * both single-arity (`FnNode`) and multi-arity (`MultiFnNode`) inits;
     * the call inliner reads the analysed body from here (selecting the
     * matching arity) without re-analysing the source form.
     *
     * @var array<string, array<string, FnNodeInterface>>
     */
    private array $defFnNodes = [];

    /** @var array<string, array<string, Symbol>> */
    private array $refers = [];

    /**
     * Per-namespace `(:refer-clojure ...)` filter over the bare `phel.core`
     * names. A namespace without an entry sees all of them.
     *
     * @var array<string, array{only: list<string>|null, exclude: list<string>}>
     */
    private array $coreRestrictions = [];

    /** @var array<string, array<string, Symbol>> */
    private array $requireAliases = [];

    /** @var array<string, array<string, Symbol>> */
    private array $useAliases = [];

    /** @var array<string, array<string, Symbol>> */
    private array $interfaces = [];

    /**
     * Method names declared by each `definterface`, in Phel spelling.
     * `defstruct`/`defenum` normally read the expected method set off the
     * generated PHP interface via reflection, but that class only exists
     * once the `definterface` form has been emitted AND evaluated. A
     * compile-only pass (linter, `phel analyze`, LSP) never evaluates, so
     * this stash is the reflection-free fallback.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $interfaceMethods = [];

    /**
     * The name that claimed each PHP class a struct, exception, enum or
     * interface emits, keyed by the lowercased class because PHP class names
     * ignore case. Cleared by each `ns` form, so reloading a file whose
     * namespace is already loaded starts from that file alone. Analysis mode
     * skips it, as it skips duplicate `def`s: re-reading a source is not a
     * redefinition.
     *
     * @var array<string, array<string, Symbol>>
     */
    private array $phpClasses = [];

    private int $allowPrivateAccessCounter = 0;

    /**
     * Re-entrant counter guarding "static analysis" sections. While it is
     * positive, `def` never raises {@see DuplicateDefinitionException}:
     * analysis re-reads sources whose namespace may already be loaded in
     * this very process (linter, `phel analyze`, LSP all pre-load
     * dependencies before analysing), and re-reading a file is not a
     * redefinition. Same escape hatch as `*build-mode*`/`*repl-mode*`,
     * scoped to the environment instead of the runtime registry.
     */
    private int $analysisModeCounter = 0;

    private int $analysisPass = 0;

    /** @var AnalysisSnapshot|null */
    private ?array $analysisSnapshot = null;

    private bool $namespaceRejected = false;

    /**
     * Names each open compile defined that had no runtime value yet, innermost
     * last: a `ns` form compiles the files it requires while its own compile
     * is still open. A name an earlier load already set is left out, so a
     * `declare` reading back that value stays redefinable.
     *
     * @var array<int, array<string, array<string, true>>>
     */
    private array $compileUnits = [];

    /**
     * Names an analysis pass defined that had no definition before it, with
     * the pass. The pass never evaluates them, so the next pass over the same
     * namespace drops the macros among them that nothing evaluated since: a
     * long-lived process (LSP, api-daemon) would otherwise keep expanding a
     * `defmacro` the source no longer has. Another namespace still sees them
     * until then, and other names stay, because a file pulled in by `load`
     * and linted on its own resolves the `defn`s of the file that loads it.
     *
     * @var array<string, array<string, int>>
     */
    private array $analysisOnlyDefinitions = [];

    private ?BundledNamespaceResolverInterface $bundledNamespaceResolver = null;

    private readonly SymbolResolver $symbolResolver;

    public function __construct()
    {
        $this->symbolResolver = new SymbolResolver(
            $this,
            new MagicConstantResolver(),
            BackslashSeparatorDeprecator::getInstance(),
            DeprecatedDefinitionWarner::getInstance(),
        );
        $this->addInternalBuildModeDefinition();
    }

    public function forgetNamespace(string $namespace): void
    {
        unset(
            $this->definitions[$namespace],
            $this->definitionLocations[$namespace],
            $this->compileTimeMeta[$namespace],
            $this->defFnNodes[$namespace],
            $this->refers[$namespace],
            $this->coreRestrictions[$namespace],
            $this->requireAliases[$namespace],
            $this->useAliases[$namespace],
            $this->interfaces[$namespace],
            $this->interfaceMethods[$namespace],
            $this->phpClasses[$namespace],
            $this->analysisOnlyDefinitions[$namespace],
        );
    }

    public function getNs(): string
    {
        return $this->ns;
    }

    public function setNs(string $ns): void
    {
        $this->ns = $ns;

        if ($this->isAnalysisMode()) {
            $this->forgetMacrosOfEarlierPasses($ns);
        }
    }

    public function setBundledNamespaceResolver(?BundledNamespaceResolverInterface $resolver): void
    {
        $this->bundledNamespaceResolver = $resolver;
    }

    public function getBundledNamespaceResolver(): ?BundledNamespaceResolverInterface
    {
        return $this->bundledNamespaceResolver;
    }

    public function addDefinition(string $namespace, Symbol $name, bool $allowRedefinition = false): void
    {
        $this->initializeNamespace($namespace);

        if ($this->shouldThrowOnDuplicateDefinition($namespace, $name)) {
            if ($allowRedefinition) {
                // `defonce` semantics: keep the existing binding,
                // do not overwrite, do not raise.
                return;
            }

            throw DuplicateDefinitionException::forSymbol(
                $namespace,
                $name,
                $this->definitionLocations[$namespace][$name->getName()] ?? null,
            );
        }

        if ($this->isAnalysisMode() && !isset($this->definitions[$namespace][$name->getName()])) {
            $this->analysisOnlyDefinitions[$namespace][$name->getName()] = $this->analysisPass;
        }

        $this->definitions[$namespace][$name->getName()] = true;

        $innermost = array_key_last($this->compileUnits);
        if ($innermost !== null && !Phel::hasDefinition($namespace, $name->getName())) {
            $this->compileUnits[$innermost][$namespace][$name->getName()] = true;
        }

        $startLocation = $name->getStartLocation();
        if ($startLocation instanceof SourceLocation) {
            $this->definitionLocations[$namespace][$name->getName()] = $startLocation;
        }
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    public function setCompileTimeMeta(string $namespace, Symbol $name, PersistentMapInterface $meta): void
    {
        $this->compileTimeMeta[$namespace][$name->getName()] = $meta;
    }

    public function setDefFnNode(string $namespace, Symbol $name, FnNodeInterface $node): void
    {
        $this->defFnNodes[$namespace][$name->getName()] = $node;
    }

    public function getDefFnNode(string $namespace, Symbol $name): ?FnNodeInterface
    {
        return $this->defFnNodes[$namespace][$name->getName()] ?? null;
    }

    public function addCompiledDefinitions(array $namesByNamespace): void
    {
        foreach ($namesByNamespace as $namespace => $names) {
            foreach ($names as $name) {
                $this->definitions[$namespace][$name] ??= true;
            }
        }
    }

    public function hasDefinition(string $namespace, Symbol $name): bool
    {
        return (
            isset($this->definitions[$namespace][$name->getName()])
            || Phel::isDefined(
                $this->mungeEncodeNs($namespace),
                $name->getName(),
            )
        );
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $namespace, Symbol $name): ?PersistentMapInterface
    {
        if (!$this->hasDefinition($namespace, $name)) {
            return null;
        }

        $key = $name->getName();
        $registryMeta = Phel::getDefinitionMetaData($this->mungeEncodeNs($namespace), $key);
        $compileMeta = $this->compileTimeMeta[$namespace][$key] ?? null;

        if ($registryMeta instanceof PersistentMapInterface) {
            // Runtime meta wins because forms like `:inline` carry an
            // evaluated callable that the analyzer-time map only has
            // as a source-form `(fn ...)` list. The compile-time-only
            // `:param-tags` channel is folded back in so the static
            // type checker has its inputs even after the def has been
            // evaluated into the registry.
            if ($compileMeta instanceof PersistentMapInterface) {
                return $this->mergeCompileTimeChannels($registryMeta, $compileMeta);
            }

            return $registryMeta;
        }

        if ($compileMeta instanceof PersistentMapInterface) {
            return $compileMeta;
        }

        return Phel::map();
    }

    /**
     * @param string $inNamespace The namespace in which the alias exist
     * @param Symbol $name        The alias name
     * @param Symbol $fullName    The namespace that will be resolved
     */
    public function addRequireAlias(string $inNamespace, Symbol $name, Symbol $fullName): void
    {
        $this->requireAliases[$inNamespace][$name->getName()] = $fullName;
    }

    /**
     * @param string $inNamespace The namespace in which the alias should exist
     * @param Symbol $name        The alias name
     */
    public function hasRequireAlias(string $inNamespace, Symbol $name): bool
    {
        return isset($this->requireAliases[$inNamespace][$name->getName()]);
    }

    /**
     * @param string $inNamespace The namespace in which the alias exist
     * @param Symbol $fullName    The namespace that will be resolved
     */
    public function addUseAlias(string $inNamespace, Symbol $alias, Symbol $fullName): void
    {
        $this->useAliases[$inNamespace][$alias->getName()] = $fullName;
    }

    /**
     * @param string $inNamespace The namespace in which the alias should exist
     */
    public function hasUseAlias(string $inNamespace, Symbol $alias): bool
    {
        return isset($this->useAliases[$inNamespace][$alias->getName()]);
    }

    public function addRefer(string $inNamespace, Symbol $fnName, Symbol $ns): void
    {
        $this->refers[$inNamespace][$fnName->getName()] = $ns;
    }

    public function getRefers(string $namespace): array
    {
        return $this->refers[$namespace] ?? [];
    }

    public function setCoreRestriction(string $namespace, ?array $restriction): void
    {
        if ($restriction === null) {
            unset($this->coreRestrictions[$namespace]);

            return;
        }

        $this->coreRestrictions[$namespace] = $restriction;
    }

    public function getCoreRestriction(string $namespace): ?array
    {
        return $this->coreRestrictions[$namespace] ?? null;
    }

    public function isCoreNameReferred(string $namespace, string $name): bool
    {
        $restriction = $this->coreRestrictions[$namespace] ?? null;
        if ($restriction === null) {
            return true;
        }

        if (in_array($name, $restriction['exclude'], true)) {
            return false;
        }

        return $restriction['only'] === null || in_array($name, $restriction['only'], true);
    }

    public function getRequireAliases(string $namespace): array
    {
        return $this->requireAliases[$namespace] ?? [];
    }

    public function getUseAliases(string $namespace): array
    {
        return $this->useAliases[$namespace] ?? [];
    }

    /**
     * @return array<string, Symbol>
     */
    public function getInterfaces(string $namespace): array
    {
        return $this->interfaces[$namespace] ?? [];
    }

    public function resolveAsSymbol(Symbol $name, NodeEnvironment $env): ?Symbol
    {
        $node = $this->resolve($name, $env);
        if ($node instanceof GlobalVarNode) {
            return Symbol::createForNamespace($node->getNamespace(), $node->getName()->getName());
        }

        return null;
    }

    public function resolve(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        return $this->symbolResolver->resolve($name, $env);
    }

    public function resolveAlias(string $alias): ?string
    {
        if (isset($this->requireAliases[$this->ns][$alias])) {
            return $this->requireAliases[$this->ns][$alias]->getName();
        }

        return null;
    }

    public function addLevelToAllowPrivateAccess(): void
    {
        ++$this->allowPrivateAccessCounter;
    }

    public function removeLevelToAllowPrivateAccess(): void
    {
        --$this->allowPrivateAccessCounter;
    }

    public function isPrivateAccessAllowed(): bool
    {
        return $this->allowPrivateAccessCounter > 0;
    }

    public function enterCompileUnit(): void
    {
        $this->compileUnits[] = [];
    }

    public function leaveCompileUnit(): void
    {
        array_pop($this->compileUnits);
    }

    public function enterAnalysisMode(): void
    {
        if ($this->analysisModeCounter === 0) {
            ++$this->analysisPass;
            $this->analysisSnapshot = $this->snapshotForAnalysis();
            $this->namespaceRejected = false;
        }

        ++$this->analysisModeCounter;
    }

    public function leaveAnalysisMode(): void
    {
        if ($this->analysisModeCounter === 0) {
            return;
        }

        --$this->analysisModeCounter;
        if ($this->analysisModeCounter > 0) {
            return;
        }

        $snapshot = $this->analysisSnapshot;
        $this->analysisSnapshot = null;
        $rejected = $this->namespaceRejected;
        $this->namespaceRejected = false;
        if ($rejected && $snapshot !== null) {
            $this->restoreAnalysisSnapshot($snapshot);
        }
    }

    public function rejectNamespace(): void
    {
        if ($this->isAnalysisMode()) {
            $this->namespaceRejected = true;
        }
    }

    public function isAnalysisMode(): bool
    {
        return $this->analysisModeCounter > 0;
    }

    public function addInterface(string $namespace, Symbol $name): void
    {
        if (!array_key_exists($namespace, $this->interfaces)) {
            $this->interfaces[$namespace] = [];
        }

        $this->interfaces[$namespace][$name->getName()] = $name;
    }

    /**
     * @param list<string> $methodNames
     */
    public function setInterfaceMethods(string $namespace, Symbol $name, array $methodNames): void
    {
        $this->interfaceMethods[$namespace][$name->getName()] = $methodNames;
    }

    /**
     * @return list<string>|null
     */
    public function getInterfaceMethods(string $namespace, Symbol $name): ?array
    {
        return $this->interfaceMethods[$namespace][$name->getName()] ?? null;
    }

    public function addPhpClass(string $namespace, Symbol $name): void
    {
        if ($this->isAnalysisMode()) {
            return;
        }

        $phpName = strtolower(new Munge()->encode($name->getName()));
        $claimedBy = $this->phpClasses[$namespace][$phpName] ?? $name;
        if ($claimedBy->getName() !== $name->getName()) {
            throw DuplicateDefinitionException::forPhpClass($namespace, $name, $claimedBy);
        }

        $this->phpClasses[$namespace][$phpName] = $name;
    }

    public function clearPhpClasses(string $namespace): void
    {
        unset($this->phpClasses[$namespace]);
    }

    public function getPhpClasses(string $namespace): array
    {
        return array_values($this->phpClasses[$namespace] ?? []);
    }

    /**
     * @return EnvironmentSnapshot
     */
    public function snapshot(): array
    {
        return [
            'ns' => $this->ns,
            'definitions' => $this->definitions,
            'refers' => $this->refers,
            'coreRestrictions' => $this->coreRestrictions,
            'requireAliases' => $this->requireAliases,
            'useAliases' => $this->useAliases,
            'interfaces' => $this->interfaces,
            'phpClasses' => $this->phpClasses,
        ];
    }

    /**
     * @param EnvironmentSnapshot $snapshot
     */
    public function restore(array $snapshot): void
    {
        $this->ns = $snapshot['ns'];
        $this->definitions = $snapshot['definitions'];
        $this->refers = $snapshot['refers'];
        $this->coreRestrictions = $snapshot['coreRestrictions'];
        $this->requireAliases = $snapshot['requireAliases'];
        $this->useAliases = $snapshot['useAliases'];
        $this->interfaces = $snapshot['interfaces'];
        $this->phpClasses = $snapshot['phpClasses'];
    }

    public function getAllDefinitions(): array
    {
        $symbols = [];

        $sources = [
            $this->definitions[$this->ns] ?? [],
            $this->definitions[CompilerConstants::PHEL_CORE_NAMESPACE] ?? [],
            $this->refers[$this->ns] ?? [],
            $this->requireAliases[$this->ns] ?? [],
            $this->useAliases[$this->ns] ?? [],
            $this->interfaces[$this->ns] ?? [],
            $this->interfaces[CompilerConstants::PHEL_CORE_NAMESPACE] ?? [],
            Phel::getDefinitionInNamespace($this->mungeEncodeNs($this->ns)),
            Phel::getDefinitionInNamespace($this->mungeEncodeNs(CompilerConstants::PHEL_CORE_NAMESPACE)),
        ];

        foreach ($sources as $source) {
            foreach (array_keys($source) as $name) {
                $symbols[$name] = true;
            }
        }

        return array_keys($symbols);
    }

    public function getPublicDefinitionNames(string $namespace): array
    {
        $names = [
            ...array_keys($this->definitions[$namespace] ?? []),
            ...array_keys(Phel::getDefinitionInNamespace($this->mungeEncodeNs($namespace))),
        ];

        $public = [];
        foreach ($names as $name) {
            $meta = $this->getDefinition($namespace, Symbol::create((string) $name));
            if ($meta instanceof PersistentMapInterface && $meta[Keyword::create('private')] === true) {
                continue;
            }

            $public[(string) $name] = true;
        }

        return array_keys($public);
    }

    /**
     * Folds the compile-time-only `:param-tags` static-checker channel
     * into the registry meta read at call sites, leaving every other
     * key on the registry side untouched.
     *
     * @param PersistentMapInterface<mixed, mixed> $registryMeta
     * @param PersistentMapInterface<mixed, mixed> $compileMeta
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function mergeCompileTimeChannels(
        PersistentMapInterface $registryMeta,
        PersistentMapInterface $compileMeta,
    ): PersistentMapInterface {
        $key = Keyword::create('param-tags');
        $value = $compileMeta->find($key);
        if ($value !== null) {
            return $registryMeta->put($key, $value);
        }

        return $registryMeta;
    }

    /**
     * @return AnalysisSnapshot
     */
    private function snapshotForAnalysis(): array
    {
        return [
            'environment' => $this->snapshot(),
            'definitionLocations' => $this->definitionLocations,
            'compileTimeMeta' => $this->compileTimeMeta,
            'defFnNodes' => $this->defFnNodes,
            'interfaceMethods' => $this->interfaceMethods,
            'analysisOnlyDefinitions' => $this->analysisOnlyDefinitions,
        ];
    }

    /**
     * @param AnalysisSnapshot $snapshot
     */
    private function restoreAnalysisSnapshot(array $snapshot): void
    {
        $this->restore($snapshot['environment']);
        $this->definitionLocations = $snapshot['definitionLocations'];
        $this->compileTimeMeta = $snapshot['compileTimeMeta'];
        $this->defFnNodes = $snapshot['defFnNodes'];
        $this->interfaceMethods = $snapshot['interfaceMethods'];
        $this->analysisOnlyDefinitions = $snapshot['analysisOnlyDefinitions'];
    }

    private function forgetMacrosOfEarlierPasses(string $namespace): void
    {
        foreach ($this->analysisOnlyDefinitions[$namespace] ?? [] as $name => $pass) {
            if ($pass === $this->analysisPass) {
                continue;
            }

            unset($this->analysisOnlyDefinitions[$namespace][$name]);

            $meta = $this->compileTimeMeta[$namespace][$name] ?? null;
            $isMacro = $meta instanceof PersistentMapInterface && $meta->find(Keyword::create('macro')) === true;
            if (!$isMacro || Phel::hasDefinition($this->mungeEncodeNs($namespace), $name)) {
                continue;
            }

            unset(
                $this->definitions[$namespace][$name],
                $this->definitionLocations[$namespace][$name],
                $this->compileTimeMeta[$namespace][$name],
                $this->defFnNodes[$namespace][$name],
            );
        }
    }

    private function initializeNamespace(string $namespace): void
    {
        if (!array_key_exists($namespace, $this->definitions)) {
            $this->definitions[$namespace] = [];
        }
    }

    private function shouldThrowOnDuplicateDefinition(string $namespace, Symbol $name): bool
    {
        // The gate used to be `*repl-mode*`, which only `phel repl` sets, so
        // `phel eval` and the nREPL server raised on a re-definition the same
        // prompt accepts (#2896). `*interactive-mode*` is what all three set.
        if ($this->isAnalysisMode()
            || Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE)
            || $namespace === CompilerConstants::PHEL_CORE_NAMESPACE
        ) {
            return false;
        }

        $symbolName = $name->getName();

        if (!isset($this->definitions[$namespace][$symbolName])) {
            return false;
        }

        if (Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, BuildConstants::BUILD_MODE)) {
            $innermost = array_key_last($this->compileUnits);
            if ($innermost === null || !isset($this->compileUnits[$innermost][$namespace][$symbolName])) {
                return false;
            }
        }

        return Phel::hasDefinition($namespace, $symbolName);
    }

    private function addInternalBuildModeDefinition(): void
    {
        $symbol = Symbol::create(BuildConstants::BUILD_MODE);
        $meta = Phel::map(
            Keyword::create('doc'),
            'Set to true when a file is being built/compiled, false otherwise.',
        );
        Phel::addDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            $symbol->getName(),
            false,
            $meta,
        );
        $this->addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, $symbol);
    }

    private function mungeEncodeNs(string $ns): string
    {
        return str_replace(['\\', '-'], ['.', '_'], $ns);
    }
}
