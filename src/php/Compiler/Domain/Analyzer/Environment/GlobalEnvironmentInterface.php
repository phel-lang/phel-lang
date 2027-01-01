<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Gacela\Framework\Attribute\PublicApi;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Facade\CompilerFacadeInterface;

/**
 * @phpstan-import-type CoreRestriction from CompilerFacadeInterface
 *
 * @phpstan-type EnvironmentSnapshot array{
 *     ns: string,
 *     definitions: array<string, array<string, bool>>,
 *     refers: array<string, array<string, Symbol>>,
 *     coreRestrictions: array<string, CoreRestriction>,
 *     requireAliases: array<string, array<string, Symbol>>,
 *     useAliases: array<string, array<string, Symbol>>,
 *     interfaces: array<string, array<string, Symbol>>,
 *     phpClasses: array<string, array<string, Symbol>>,
 *     reservedPhpClasses: array<string, array<string, Symbol>>,
 * }
 *
 * @internal
 */
#[PublicApi]
interface GlobalEnvironmentInterface
{
    public function forgetNamespace(string $namespace): void;

    public function getNs(): string;

    public function setNs(string $ns): void;

    public function setBundledNamespaceResolver(?BundledNamespaceResolverInterface $resolver): void;

    public function getBundledNamespaceResolver(): ?BundledNamespaceResolverInterface;

    public function addDefinition(string $namespace, Symbol $name, bool $allowRedefinition = false): void;

    /**
     * Open a static-analysis section: `def` stops raising on a symbol that
     * is already bound, because analysis re-reads sources whose namespace
     * may already be loaded in this process. Re-entrant; always pair with
     * {@see self::leaveAnalysisMode()} in a `finally`.
     */
    public function enterAnalysisMode(): void;

    public function leaveAnalysisMode(): void;

    public function isAnalysisMode(): bool;

    public function rejectNamespace(): void;

    /**
     * Open the compile of one source. A build recompiles namespaces this
     * process already loaded, so in build mode only a name defined twice
     * within one compile is a redefinition. Always pair with
     * {@see self::leaveCompileUnit()} in a `finally`.
     */
    public function enterCompileUnit(): void;

    /**
     * @return array{uses: list<string>, types: array<string, list<string>>} the namespaces whose definitions the unit has used, and the types it declares by namespace
     */
    public function leaveCompileUnit(): array;

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    public function setCompileTimeMeta(string $namespace, Symbol $name, PersistentMapInterface $meta): void;

    /**
     * @param FnNodeInterface|null $node null when no call can inline the definition
     */
    public function setDefFnNode(string $namespace, Symbol $name, ?FnNodeInterface $node): void;

    public function getDefFnNode(string $namespace, Symbol $name): ?FnNodeInterface;

    public function hasDefinition(string $namespace, Symbol $name): bool;

    /**
     * Registers the top-level definitions of a compiled-code cache file once
     * it has run. A name already registered is left alone, so loading the
     * file again raises no duplicate-definition error.
     *
     * @param array<string, list<string>> $namesByNamespace
     */
    public function addCompiledDefinitions(array $namesByNamespace): void;

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $namespace, Symbol $name): ?PersistentMapInterface;

    public function addRequireAlias(string $inNamespace, Symbol $name, Symbol $fullName): void;

    public function hasRequireAlias(string $inNamespace, Symbol $name): bool;

    public function addUseAlias(string $inNamespace, Symbol $alias, Symbol $fullName): void;

    public function hasUseAlias(string $inNamespace, Symbol $alias): bool;

    public function addRefer(string $inNamespace, Symbol $fnName, Symbol $ns): void;

    /**
     * @return array<string, Symbol>
     */
    public function getRefers(string $namespace): array;

    /**
     * Limits the bare `phel.core` names `$namespace` sees: a name resolves when it
     * is in `only` (if given) and not in `exclude`. Null lifts it.
     *
     * @param CoreRestriction|null $restriction
     */
    public function setCoreRestriction(string $namespace, ?array $restriction): void;

    /**
     * @return CoreRestriction|null
     */
    public function getCoreRestriction(string $namespace): ?array;

    public function isCoreNameReferred(string $namespace, string $name): bool;

    /**
     * @return array<string, Symbol>
     */
    public function getRequireAliases(string $namespace): array;

    /**
     * @return array<string, Symbol>
     */
    public function getUseAliases(string $namespace): array;

    public function resolve(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode;

    public function resolveAlias(string $alias): ?string;

    public function resolveAsSymbol(Symbol $name, NodeEnvironment $env): ?Symbol;

    public function addInterface(string $namespace, Symbol $name): void;

    /**
     * Record the method names a `definterface` declares (Phel spelling), so
     * `defstruct`/`defenum` can validate their inline implementations even
     * when the generated PHP interface has not been evaluated yet.
     *
     * @param list<string> $methodNames
     */
    public function setInterfaceMethods(string $namespace, Symbol $name, array $methodNames): void;

    /**
     * @return list<string>|null null when the interface was never analyzed here
     */
    public function getInterfaceMethods(string $namespace, Symbol $name): ?array;

    /**
     * Claim the PHP class a struct, exception, enum or interface named `$name`
     * emits in `$namespace`. Throws when another name already claimed it, since
     * PHP class names ignore case.
     */
    public function addPhpClass(string $namespace, Symbol $name): void;

    /**
     * For a type of a file from the cache. A second type with its PHP class is
     * an error, but {@see self::getPhpClasses()} leaves it out: the type can
     * stand further down than the code that is compiled now.
     */
    public function reservePhpClass(string $namespace, Symbol $name): void;

    public function clearPhpClasses(string $namespace): void;

    /**
     * The names whose PHP class `$namespace` declared, as written.
     *
     * @return list<Symbol>
     */
    public function getPhpClasses(string $namespace): array;

    /**
     * @return array<string, Symbol>
     */
    public function getInterfaces(string $namespace): array;

    public function addLevelToAllowPrivateAccess(): void;

    public function removeLevelToAllowPrivateAccess(): void;

    /**
     * Returns all available symbol names that can be resolved in the current namespace.
     * This includes definitions, refers, and aliases.
     *
     * @return array<string> List of available symbol names
     */
    public function getAllDefinitions(): array;

    /**
     * Names another namespace makes available to a qualified reference: its
     * definitions, minus the private ones.
     *
     * @return list<string>
     */
    public function getPublicDefinitionNames(string $namespace): array;

    /**
     * @return EnvironmentSnapshot
     */
    public function snapshot(): array;

    /**
     * @param EnvironmentSnapshot $snapshot
     */
    public function restore(array $snapshot): void;
}
