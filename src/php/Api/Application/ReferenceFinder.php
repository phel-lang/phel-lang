<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\ReferenceFinderInterface;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Munge;

use function str_contains;
use function strrpos;
use function substr;

/**
 * @internal
 */
final readonly class ReferenceFinder implements ReferenceFinderInterface
{
    /**
     * @return list<Location>
     */
    public function find(ProjectIndex $index, string $namespace, string $symbol): array
    {
        // ProjectIndexer keys references by the dotted namespace; an index
        // built by hand may still use the source spelling.
        $key = SymbolKey::resolve($namespace, $symbol);
        $locations = $index->references[Munge::canonicalNs($key)] ?? $index->references[$key] ?? [];

        // Also try unqualified lookup for same-file references.
        if ($locations === [] && str_contains($key, '/')) {
            $short = substr($key, (int) strrpos($key, '/') + 1);
            $locations = $index->references[$short] ?? [];
        }

        return $locations;
    }
}
