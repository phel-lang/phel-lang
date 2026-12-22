<?php

declare(strict_types=1);

namespace Phel\Shared;

use function array_unique;
use function str_replace;

/**
 * The paths that have the name of a namespace, `a/my-b.phel` for `a.my-b`.
 *
 * @internal
 */
final class NamespaceFileNames
{
    /**
     * @return list<string> relative paths, the usual one first
     */
    public static function of(string $namespace): array
    {
        $path = str_replace('.', '/', Munge::canonicalNs($namespace));
        $names = [];
        foreach (array_unique([$path, str_replace('-', '_', $path)]) as $name) {
            $names[] = $name . '.phel';
            $names[] = $name . '.cljc';
        }

        return $names;
    }
}
