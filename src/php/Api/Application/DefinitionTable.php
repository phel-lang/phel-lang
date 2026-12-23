<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Api\Definition;
use Phel\Shared\Munge;

use function str_starts_with;

/**
 * Finds the type or the protocol that a place depends on, by its name,
 * `app.shapes/Point`, or by its PHP class, `\app\shapes\Point`.
 *
 * @internal
 */
final class DefinitionTable
{
    /** @var array<string, Definition> */
    private array $byName = [];

    /** @var array<string, Definition>|null */
    private ?array $byClass = null;

    /**
     * @param iterable<Definition> $definitions
     */
    public function __construct(iterable $definitions)
    {
        foreach ($definitions as $definition) {
            $this->byName[self::keyOf($definition)] = $definition;
        }
    }

    public static function keyOf(Definition $definition, ?string $name = null): string
    {
        $namespace = Munge::canonicalNs($definition->namespace);
        $name ??= $definition->name;

        return $namespace === '' ? $name : $namespace . '/' . $name;
    }

    public function type(string $key): ?Definition
    {
        $definition = $this->find($key);

        return $definition?->isType() === true ? $definition : null;
    }

    /**
     * @return Definition|null also null for a name, `app.shapes/Point`
     */
    public function typeOfClass(string $key): ?Definition
    {
        return str_starts_with($key, '\\') ? $this->classes()[$key] ?? null : null;
    }

    /**
     * `area` of `Shape`, null when `Shape` is no protocol or has no such method.
     */
    public function method(string $protocolKey, string $name): ?Definition
    {
        $protocol = $this->find($protocolKey);
        $method = $protocol instanceof Definition ? $this->byName[self::keyOf($protocol, $name)] ?? null : null;

        return $method?->owner === $protocol?->name ? $method : null;
    }

    private function find(string $key): ?Definition
    {
        return $this->typeOfClass($key) ?? $this->byName[$key] ?? null;
    }

    /**
     * @return array<string, Definition>
     */
    private function classes(): array
    {
        if ($this->byClass === null) {
            $this->byClass = [];
            $munge = new Munge();
            foreach ($this->byName as $definition) {
                if ($definition->isType()) {
                    $this->byClass['\\' . $munge->encodePhpNs($definition->namespace) . '\\' . $munge->encode($definition->name)] = $definition;
                }
            }
        }

        return $this->byClass;
    }
}
