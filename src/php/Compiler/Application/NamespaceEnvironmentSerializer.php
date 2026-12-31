<?php

declare(strict_types=1);

namespace Phel\Compiler\Application;

use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\UseAliasOrigin;
use Phel\Lang\Symbol;
use Phel\Shared\Facade\CompilerFacadeInterface;

use function array_keys;

/**
 * Serializes and restores GlobalEnvironment state (refers, aliases, interfaces and enums)
 * for a given namespace to/from plain arrays suitable for caching.
 *
 * @phpstan-import-type SerializedNamespaceEnvironment from CompilerFacadeInterface
 * @phpstan-import-type SerializedSymbol from CompilerFacadeInterface
 *
 * @internal
 */
final readonly class NamespaceEnvironmentSerializer
{
    public function __construct(
        private GlobalEnvironmentInterface $globalEnvironment,
    ) {}

    /**
     * Captures the current GlobalEnvironment state for a namespace
     * as a serializable plain-array structure.
     *
     * @return SerializedNamespaceEnvironment
     */
    public function capture(string $namespace): array
    {
        $useAliases = [];
        foreach ($this->globalEnvironment->getUseAliases($namespace) as $alias => $target) {
            $item = ['ns' => $target->getNamespace(), 'name' => $target->getName()];
            if (UseAliasOrigin::isDefault($target)) {
                $item['default_alias'] = true;
            }

            $useAliases[$alias] = $item;
        }

        return [
            'refers' => $this->toArrays($this->globalEnvironment->getRefers($namespace)),
            'require_aliases' => $this->toArrays($this->globalEnvironment->getRequireAliases($namespace)),
            'use_aliases' => $useAliases,
            'core_restriction' => $this->globalEnvironment->getCoreRestriction($namespace),
            'interfaces' => array_keys($this->globalEnvironment->getInterfaces($namespace)),
        ];
    }

    /**
     * Restores GlobalEnvironment state for a namespace from
     * previously serialized environment data.
     *
     * @param SerializedNamespaceEnvironment $envData
     */
    public function restore(string $namespace, array $envData): void
    {
        foreach ($envData['refers'] as $key => $item) {
            $this->globalEnvironment->addRefer(
                $namespace,
                Symbol::createForNamespace(null, $key),
                Symbol::createForNamespace($item['ns'], $item['name']),
            );
        }

        $this->globalEnvironment->setCoreRestriction($namespace, $envData['core_restriction'] ?? null);

        foreach ($envData['interfaces'] ?? [] as $name) {
            $this->globalEnvironment->addInterface($namespace, Symbol::create($name));
        }

        foreach ($envData['require_aliases'] as $key => $item) {
            $this->globalEnvironment->addRequireAlias(
                $namespace,
                Symbol::createForNamespace(null, $key),
                Symbol::createForNamespace($item['ns'], $item['name']),
            );
        }

        foreach ($envData['use_aliases'] as $key => $item) {
            $target = Symbol::createForNamespace($item['ns'], $item['name']);
            if (($item['default_alias'] ?? false) === true) {
                $target = UseAliasOrigin::markDefault($target);
            }

            $this->globalEnvironment->addUseAlias(
                $namespace,
                Symbol::createForNamespace(null, $key),
                $target,
            );
        }
    }

    /**
     * @param array<string, Symbol> $symbols
     *
     * @return array<string, SerializedSymbol>
     */
    private function toArrays(array $symbols): array
    {
        return array_map(
            static fn(Symbol $symbol): array => ['ns' => $symbol->getNamespace(), 'name' => $symbol->getName()],
            $symbols,
        );
    }
}
