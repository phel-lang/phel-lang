<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Munge;

use function array_any;
use function array_find;
use function array_reverse;
use function array_values;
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
 * @phpstan-import-type Extraction from SymbolExtractor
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
        $byPlace = $this->byPlace($file, new RequiredNames($own, $file['namespaceLocation'] instanceof Location ? null : $requires), $index, $line, $col);
        if ($byPlace !== null) {
            return $byPlace;
        }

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
     * What the place says and the word does not: `area` in `(extend-type :string
     * a/Shape (area [s] 1))` is the method of `Shape`, and `Suit` in `Suit/hearts`
     * is a type. A method of a PHP interface stands for nothing outside of its form,
     * like a local.
     *
     * @param Extraction $file
     *
     * @return SymbolInFile|null null for any other place
     */
    private function byPlace(array $file, RequiredNames $names, ProjectIndex $index, int $line, int $col): ?array
    {
        $table = new DefinitionTable([...array_values($index->definitions), ...$file['definitions']]);
        foreach ($file['uses']['methods'] as $protocol => $methods) {
            foreach ($methods as $name => $places) {
                if ($this->covers($places, $line, $col)) {
                    $method = $table->method($names->resolve($protocol), $name);

                    return $method instanceof Definition ? $this->defined($method) : $this->symbol('', $name, isLocal: true);
                }
            }
        }

        foreach ([$file['uses']['types'], $file['uses']['names']] as $uses) {
            foreach ($uses as $key => $places) {
                $type = $this->covers($places, $line, $col) ? $table->type($names->resolve($key)) : null;
                if ($type instanceof Definition) {
                    return $this->defined($type);
                }
            }
        }

        return null;
    }

    /**
     * @param list<Location> $places
     */
    private function covers(array $places, int $line, int $col): bool
    {
        return array_any($places, static fn(Location $it): bool => $it->line === $line && $it->col <= $col && $col <= $it->endCol);
    }

    /**
     * @return SymbolInFile
     */
    private function defined(Definition $definition): array
    {
        return $this->symbol(Munge::canonicalNs($definition->namespace), $definition->name, definition: $definition);
    }

    /**
     * @param array{aliases: array<string, string>, refers: array<string, string>, imports?: array<string, string>} $requires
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
