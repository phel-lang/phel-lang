<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel\Compiler\Domain\Analyzer\Exceptions\DuplicateDefinitionException;
use Phel\Lang\Symbol;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Munge;

use function array_key_exists;
use function array_values;
use function in_array;
use function strtolower;

/**
 * @phpstan-import-type CoreRestriction from CompilerFacadeInterface
 * @phpstan-import-type EnvironmentSnapshot from GlobalEnvironmentInterface
 *
 * @phpstan-type ImportSnapshot array{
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
final class NamespaceImportTable
{
    /** @var array<string, array<string, Symbol>> */
    private array $refers = [];

    /**
     * Per-namespace `(:refer-clojure ...)` filter over the bare `phel.core`
     * names. A namespace without an entry sees all of them.
     *
     * @var array<string, CoreRestriction>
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

    /** @var array<string, array<string, Symbol>> names of types that a file from the cache declares, now or later */
    private array $reservedPhpClasses = [];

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

    /**
     * @return array<string, Symbol>
     */
    public function getRefers(string $namespace): array
    {
        return $this->refers[$namespace] ?? [];
    }

    /**
     * Limits the bare `phel.core` names `$namespace` sees: a name resolves when it
     * is in `only` (if given) and not in `exclude`. Null lifts it.
     *
     * @param CoreRestriction|null $restriction
     */
    public function setCoreRestriction(string $namespace, ?array $restriction): void
    {
        if ($restriction === null) {
            unset($this->coreRestrictions[$namespace]);

            return;
        }

        $this->coreRestrictions[$namespace] = $restriction;
    }

    /**
     * @return CoreRestriction|null
     */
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

    /**
     * @return array<string, Symbol>
     */
    public function getRequireAliases(string $namespace): array
    {
        return $this->requireAliases[$namespace] ?? [];
    }

    /**
     * @return array<string, Symbol>
     */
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
        $this->phpClasses[$namespace][$this->freePhpName($namespace, $name)] = $name;
    }

    public function reservePhpClass(string $namespace, Symbol $name): void
    {
        $this->reservedPhpClasses[$namespace][$this->freePhpName($namespace, $name)] = $name;
    }

    public function clearPhpClasses(string $namespace): void
    {
        unset($this->phpClasses[$namespace], $this->reservedPhpClasses[$namespace]);
    }

    /**
     * The names whose PHP class `$namespace` declared, as written.
     *
     * @return list<Symbol>
     */
    public function getPhpClasses(string $namespace): array
    {
        return array_values($this->phpClasses[$namespace] ?? []);
    }

    public function forget(string $namespace): void
    {
        unset(
            $this->refers[$namespace],
            $this->coreRestrictions[$namespace],
            $this->requireAliases[$namespace],
            $this->useAliases[$namespace],
            $this->interfaces[$namespace],
            $this->phpClasses[$namespace],
            $this->reservedPhpClasses[$namespace],
            $this->interfaceMethods[$namespace],
        );
    }

    /**
     * @return ImportSnapshot
     */
    public function snapshot(): array
    {
        return [
            'refers' => $this->refers,
            'coreRestrictions' => $this->coreRestrictions,
            'requireAliases' => $this->requireAliases,
            'useAliases' => $this->useAliases,
            'interfaces' => $this->interfaces,
            'phpClasses' => $this->phpClasses,
            'reservedPhpClasses' => $this->reservedPhpClasses,
        ];
    }

    /**
     * @param EnvironmentSnapshot $snapshot
     */
    public function restore(array $snapshot): void
    {
        $this->refers = $snapshot['refers'];
        $this->coreRestrictions = $snapshot['coreRestrictions'];
        $this->requireAliases = $snapshot['requireAliases'];
        $this->useAliases = $snapshot['useAliases'];
        $this->interfaces = $snapshot['interfaces'];
        $this->phpClasses = $snapshot['phpClasses'];
        $this->reservedPhpClasses = $snapshot['reservedPhpClasses'];
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public function snapshotInterfaceMethods(): array
    {
        return $this->interfaceMethods;
    }

    /**
     * @param array<string, array<string, list<string>>> $interfaceMethods
     */
    public function restoreInterfaceMethods(array $interfaceMethods): void
    {
        $this->interfaceMethods = $interfaceMethods;
    }

    public function resolveAlias(string $namespace, string $alias): ?string
    {
        return ($this->requireAliases[$namespace][$alias] ?? null)?->getName();
    }

    private function freePhpName(string $namespace, Symbol $name): string
    {
        $phpName = strtolower(new Munge()->encode($name->getName()));
        $claimedBy = $this->phpClasses[$namespace][$phpName] ?? $this->reservedPhpClasses[$namespace][$phpName] ?? $name;
        if ($claimedBy->getName() !== $name->getName()) {
            throw DuplicateDefinitionException::forPhpClass($namespace, $name, $claimedBy);
        }

        return $phpName;
    }
}
