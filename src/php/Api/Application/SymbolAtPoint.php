<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Munge;

use function array_find;
use function array_reverse;
use function strpos;
use function substr;

/**
 * What a word in a source file stands for, read as the compiler does: a local, a
 * name that the file refers, one behind an alias, then a name of its own
 * namespace and one of `phel.core`.
 *
 * The source is the buffer of an editor, so its requires count and not those that
 * the index has read from the disk.
 *
 * @phpstan-type SymbolInFile array{namespace: string, name: string, isLocal: bool, definition: ?Definition, function: ?PhelFunction}
 *
 * @internal
 */
final readonly class SymbolAtPoint
{
    public function __construct(
        private SymbolExtractor $extractor,
        private LocalBindingResolver $locals,
        private LibraryFunctionFinder $library,
    ) {}

    /**
     * @return SymbolInFile with neither a definition nor a function for a local and for an unknown name
     */
    public function find(string $source, string $uri, int $line, int $col, string $word, ProjectIndex $index): array
    {
        $file = $this->extractor->extract($source, $uri);
        $own = Munge::canonicalNs($file['namespace']);
        if ($this->locals->resolve($source, $uri, $line, $col, $word) instanceof Location) {
            return $this->symbol($own, $word, isLocal: true);
        }

        // A file that starts with `in-ns` uses those of the file with the `ns` form.
        $requires = $file['namespaceLocation'] instanceof Location ? $file['requires'] : $index->namespaceRequires[$own] ?? $file['requires'];
        $meanings = $this->meanings($word, $own, $requires);
        foreach ($meanings as [$namespace, $name]) {
            // The document first: another project can have the same namespace.
            $definition = $namespace === $own
                ? array_find(array_reverse($file['definitions']), static fn(Definition $it): bool => $it->name === $name)
                : null;
            $definition ??= $this->definitionIn($index, $namespace, $name);

            if ($definition instanceof Definition) {
                return $this->symbol($namespace, $name, definition: $definition);
            }

            $function = $this->library->find($namespace, $name);
            if ($function instanceof PhelFunction) {
                return $this->symbol($namespace, $name, function: $function);
            }
        }

        return $this->symbol(...$meanings[0]);
    }

    /**
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     *
     * @return non-empty-list<array{string, string}> namespaces and names, the first one that exists is meant
     */
    private function meanings(string $word, string $own, array $requires): array
    {
        $slash = strpos($word, '/');
        if ($slash !== false && $word !== '/') {
            $prefix = substr($word, 0, $slash);

            return [[Munge::canonicalNs($requires['aliases'][$prefix] ?? $prefix), substr($word, $slash + 1)]];
        }

        if (isset($requires['refers'][$word])) {
            return [[Munge::canonicalNs($requires['refers'][$word]), $word]];
        }

        return [[$own, $word], [CompilerConstants::PHEL_CORE_NAMESPACE, $word]];
    }

    /**
     * An index can hold a namespace in both spellings, `app.calc` and `app\calc`.
     */
    private function definitionIn(ProjectIndex $index, string $namespace, string $name): ?Definition
    {
        return $index->definitions[$namespace . '/' . $name] ?? array_find(
            $index->definitions,
            static fn(Definition $it): bool => $it->name === $name && Munge::canonicalNs($it->namespace) === $namespace,
        );
    }

    /**
     * @return SymbolInFile
     */
    private function symbol(
        string $namespace,
        string $name,
        bool $isLocal = false,
        ?Definition $definition = null,
        ?PhelFunction $function = null,
    ): array {
        return ['namespace' => $namespace, 'name' => $name, 'isLocal' => $isLocal, 'definition' => $definition, 'function' => $function];
    }
}
