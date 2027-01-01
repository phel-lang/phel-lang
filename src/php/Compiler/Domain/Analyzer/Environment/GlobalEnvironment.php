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
use Phel\Lang\Symbol;
use Phel\Shared\BuildConstants;
use Phel\Shared\CompilerConstants;

/**
 * @phpstan-import-type EnvironmentSnapshot from GlobalEnvironmentInterface
 * @phpstan-import-type DefinitionAnalysisSnapshot from DefinitionRegistry
 *
 * @phpstan-type AnalysisSnapshot array{
 *     environment: EnvironmentSnapshot,
 *     definitions: DefinitionAnalysisSnapshot,
 *     interfaceMethods: array<string, array<string, list<string>>>,
 * }
 *
 * @internal
 */
final class GlobalEnvironment implements GlobalEnvironmentInterface
{
    private string $ns = 'user';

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

    private ?BundledNamespaceResolverInterface $bundledNamespaceResolver = null;

    private readonly NamespaceImportTable $imports;

    private readonly DefinitionRegistry $definitionRegistry;

    private readonly SymbolResolver $symbolResolver;

    public function __construct()
    {
        $this->imports = new NamespaceImportTable();
        $this->definitionRegistry = new DefinitionRegistry();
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
        $this->definitionRegistry->forget($namespace);
        $this->imports->forget($namespace);
    }

    public function getNs(): string
    {
        return $this->ns;
    }

    public function setNs(string $ns): void
    {
        $this->ns = $ns;

        if ($this->isAnalysisMode()) {
            $this->definitionRegistry->forgetMacrosOfEarlierPasses($ns, $this->analysisPass);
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
        $this->definitionRegistry->addDefinition($namespace, $name, $allowRedefinition, $this->isAnalysisMode(), $this->analysisPass);
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    public function setCompileTimeMeta(string $namespace, Symbol $name, PersistentMapInterface $meta): void
    {
        $this->definitionRegistry->setCompileTimeMeta($namespace, $name, $meta);
    }

    public function setDefFnNode(string $namespace, Symbol $name, ?FnNodeInterface $node): void
    {
        $this->definitionRegistry->setDefFnNode($namespace, $name, $node);
    }

    public function getDefFnNode(string $namespace, Symbol $name): ?FnNodeInterface
    {
        return $this->definitionRegistry->getDefFnNode($namespace, $name);
    }

    public function addCompiledDefinitions(array $namesByNamespace): void
    {
        $this->definitionRegistry->addCompiledDefinitions($namesByNamespace);
    }

    public function hasDefinition(string $namespace, Symbol $name): bool
    {
        return $this->definitionRegistry->hasDefinition($namespace, $name);
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $namespace, Symbol $name): ?PersistentMapInterface
    {
        return $this->definitionRegistry->getDefinition($namespace, $name, $this->isAnalysisMode());
    }

    /**
     * @param string $inNamespace The namespace in which the alias exist
     * @param Symbol $name        The alias name
     * @param Symbol $fullName    The namespace that will be resolved
     */
    public function addRequireAlias(string $inNamespace, Symbol $name, Symbol $fullName): void
    {
        $this->imports->addRequireAlias($inNamespace, $name, $fullName);
    }

    /**
     * @param string $inNamespace The namespace in which the alias should exist
     * @param Symbol $name        The alias name
     */
    public function hasRequireAlias(string $inNamespace, Symbol $name): bool
    {
        return $this->imports->hasRequireAlias($inNamespace, $name);
    }

    /**
     * @param string $inNamespace The namespace in which the alias exist
     * @param Symbol $fullName    The namespace that will be resolved
     */
    public function addUseAlias(string $inNamespace, Symbol $alias, Symbol $fullName): void
    {
        $this->imports->addUseAlias($inNamespace, $alias, $fullName);
    }

    /**
     * @param string $inNamespace The namespace in which the alias should exist
     */
    public function hasUseAlias(string $inNamespace, Symbol $alias): bool
    {
        return $this->imports->hasUseAlias($inNamespace, $alias);
    }

    public function addRefer(string $inNamespace, Symbol $fnName, Symbol $ns): void
    {
        $this->imports->addRefer($inNamespace, $fnName, $ns);
    }

    public function getRefers(string $namespace): array
    {
        return $this->imports->getRefers($namespace);
    }

    public function setCoreRestriction(string $namespace, ?array $restriction): void
    {
        $this->imports->setCoreRestriction($namespace, $restriction);
    }

    public function getCoreRestriction(string $namespace): ?array
    {
        return $this->imports->getCoreRestriction($namespace);
    }

    public function isCoreNameReferred(string $namespace, string $name): bool
    {
        return $this->imports->isCoreNameReferred($namespace, $name);
    }

    public function getRequireAliases(string $namespace): array
    {
        return $this->imports->getRequireAliases($namespace);
    }

    public function getUseAliases(string $namespace): array
    {
        return $this->imports->getUseAliases($namespace);
    }

    /**
     * @return array<string, Symbol>
     */
    public function getInterfaces(string $namespace): array
    {
        return $this->imports->getInterfaces($namespace);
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
        return $this->imports->resolveAlias($this->ns, $alias);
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
        $this->definitionRegistry->enterCompileUnit();
    }

    public function leaveCompileUnit(): array
    {
        return $this->definitionRegistry->leaveCompileUnit();
    }

    /**
     * For a definition or interface that the source names. It can be one of a
     * namespace that the source does not require: a loaded one is found by its
     * full name, too.
     */
    public function noteUse(string $namespace): void
    {
        $this->definitionRegistry->noteUse($namespace);
    }

    public function enterAnalysisMode(): void
    {
        if ($this->analysisModeCounter === 0) {
            ++$this->analysisPass;
            $this->analysisSnapshot = $this->snapshotForAnalysis();
            $this->namespaceRejected = false;
            $this->enterCompileUnit();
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

        $this->leaveCompileUnit();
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
        $this->imports->addInterface($namespace, $name);
    }

    /**
     * @param list<string> $methodNames
     */
    public function setInterfaceMethods(string $namespace, Symbol $name, array $methodNames): void
    {
        $this->imports->setInterfaceMethods($namespace, $name, $methodNames);
    }

    /**
     * @return list<string>|null
     */
    public function getInterfaceMethods(string $namespace, Symbol $name): ?array
    {
        return $this->imports->getInterfaceMethods($namespace, $name);
    }

    public function addPhpClass(string $namespace, Symbol $name): void
    {
        if (!$this->isAnalysisMode()) {
            $this->imports->addPhpClass($namespace, $name);
            $this->definitionRegistry->noteType($namespace, $name->getName());
        }
    }

    public function reservePhpClass(string $namespace, Symbol $name): void
    {
        $this->imports->reservePhpClass($namespace, $name);
    }

    public function clearPhpClasses(string $namespace): void
    {
        $this->imports->clearPhpClasses($namespace);
    }

    public function getPhpClasses(string $namespace): array
    {
        return $this->imports->getPhpClasses($namespace);
    }

    /**
     * @return EnvironmentSnapshot
     */
    public function snapshot(): array
    {
        return [
            'ns' => $this->ns,
            'definitions' => $this->definitionRegistry->snapshot(),
            ...$this->imports->snapshot(),
        ];
    }

    /**
     * @param EnvironmentSnapshot $snapshot
     */
    public function restore(array $snapshot): void
    {
        $this->ns = $snapshot['ns'];
        $this->definitionRegistry->restore($snapshot['definitions']);
        $this->imports->restore($snapshot);
    }

    public function getAllDefinitions(): array
    {
        $symbols = [];

        $sources = [
            $this->definitionRegistry->definitionsIn($this->ns),
            $this->definitionRegistry->definitionsIn(CompilerConstants::PHEL_CORE_NAMESPACE),
            $this->imports->getRefers($this->ns),
            $this->imports->getRequireAliases($this->ns),
            $this->imports->getUseAliases($this->ns),
            $this->imports->getInterfaces($this->ns),
            $this->imports->getInterfaces(CompilerConstants::PHEL_CORE_NAMESPACE),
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
        return $this->definitionRegistry->getPublicDefinitionNames($namespace);
    }

    /**
     * @return AnalysisSnapshot
     */
    private function snapshotForAnalysis(): array
    {
        return [
            'environment' => $this->snapshot(),
            'definitions' => $this->definitionRegistry->snapshotForAnalysis(),
            'interfaceMethods' => $this->imports->snapshotInterfaceMethods(),
        ];
    }

    /**
     * @param AnalysisSnapshot $snapshot
     */
    private function restoreAnalysisSnapshot(array $snapshot): void
    {
        $this->restore($snapshot['environment']);
        $this->definitionRegistry->restoreAnalysisSnapshot($snapshot['definitions']);
        $this->imports->restoreInterfaceMethods($snapshot['interfaceMethods']);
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
