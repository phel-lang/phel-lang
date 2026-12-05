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

        $required = $this->throughRequires($index, $namespace, $symbol);
        if ($required instanceof Definition) {
            return $required;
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
     * `find-user` through `:refer [find-user]`.
     */
    private function throughRequires(ProjectIndex $index, string $namespace, string $symbol): ?Definition
    {
        $requires = $index->namespaceRequires[Munge::canonicalNs($namespace)] ?? null;
        if ($requires === null) {
            return null;
        }

        $slash = strpos($symbol, '/');
        if ($slash !== false) {
            $target = $requires['aliases'][substr($symbol, 0, $slash)] ?? null;

            return $target === null ? null : $index->definitions[$target . '/' . substr($symbol, $slash + 1)] ?? null;
        }

        $target = $requires['refers'][$symbol] ?? null;

        return $target === null ? null : $index->definitions[$target . '/' . $symbol] ?? null;
    }
}
