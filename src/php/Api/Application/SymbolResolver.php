<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\SymbolResolverInterface;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Munge;

use function strpos;
use function substr;

/**
 * @internal
 */
final readonly class SymbolResolver implements SymbolResolverInterface
{
    public function resolve(ProjectIndex $index, string $namespace, string $symbol): ?Definition
    {
        $key = SymbolKey::resolve($namespace, $symbol);

        if (isset($index->definitions[$key])) {
            return $index->definitions[$key];
        }

        [$required, $definition] = $this->throughRequires($index, $namespace, $symbol);
        if ($required) {
            return $definition;
        }

        // Fallback: search by unqualified name across namespaces — first match wins.
        foreach ($index->definitions as $def) {
            if ($def->name === $symbol) {
                return $def;
            }
        }

        return null;
    }

    /**
     * `repo/find-user` through `(:require app.user-repository :as repo)`, and
     * `find-user` through `:refer [find-user]`. A name the requires claim is
     * answered from its namespace only, `null` when that one lacks it, never
     * from the first namespace that happens to define the name.
     *
     * @return array{bool, ?Definition} whether the requires name the symbol, and its definition
     */
    private function throughRequires(ProjectIndex $index, string $namespace, string $symbol): array
    {
        $requires = $index->namespaceRequires[Munge::canonicalNs($namespace)] ?? null;
        if ($requires === null) {
            return [false, null];
        }

        $slash = strpos($symbol, '/');
        [$target, $name] = $slash === false
            ? [$requires['refers'][$symbol] ?? null, $symbol]
            : [$requires['aliases'][substr($symbol, 0, $slash)] ?? null, substr($symbol, $slash + 1)];
        if ($target === null) {
            return [false, null];
        }

        return [true, $this->definitionIn($index, $target, $name)];
    }

    /**
     * Compares namespaces canonically: `app\calc` and `app.calc` are one.
     */
    private function definitionIn(ProjectIndex $index, string $namespace, string $name): ?Definition
    {
        if (isset($index->definitions[$namespace . '/' . $name])) {
            return $index->definitions[$namespace . '/' . $name];
        }

        $canonical = Munge::canonicalNs($namespace);
        foreach ($index->definitions as $definition) {
            if ($definition->name === $name && Munge::canonicalNs($definition->namespace) === $canonical) {
                return $definition;
            }
        }

        return null;
    }
}
