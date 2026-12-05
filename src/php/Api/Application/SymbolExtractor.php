<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\DeprecationResolver;
use Phel\Shared\Facade\CompilerFacadeInterface;

use Throwable;

use function array_values;
use function count;
use function in_array;
use function is_string;
use function mb_strlen;

/**
 * Reads a single .phel source string and extracts:
 * - the primary namespace (if any),
 * - a list of top-level Definitions,
 * - reference Locations (every symbol usage inside bodies), keyed by the
 *   namespace the symbol names: an `:as` alias or a `:refer`red name in the
 *   `ns` form counts as its required namespace.
 *
 * PARTIAL BY DESIGN. Every result is a lower bound, never a guarantee:
 *
 * - the source is read best-effort (`readFormsBestEffort`), so a buffer that
 *   does not parse yields the forms read up to the failure and nothing after;
 * - any `Throwable` mid-extraction is swallowed and whatever was collected so
 *   far is returned;
 * - only literal top-level `def*` forms are seen, so definitions produced by a
 *   macro expansion are invisible.
 *
 * Callers must treat "absent" as "not found by this pass", not as "does not
 * exist": this feeds editor tooling (completion, jump-to-def, lint), where a
 * missing entry degrades a feature and a thrown exception would kill the run.
 *
 * @internal
 */
final readonly class SymbolExtractor
{
    private const array DEFINITION_FORMS = [
        'def' => Definition::KIND_DEF,
        'def-' => Definition::KIND_DEF,
        'defn' => Definition::KIND_DEFN,
        'defn-' => Definition::KIND_DEFN,
        'defmacro' => Definition::KIND_DEFMACRO,
        'defmacro-' => Definition::KIND_DEFMACRO,
        'defstruct' => Definition::KIND_DEFSTRUCT,
        'defstruct*' => Definition::KIND_DEFSTRUCT,
        'definterface' => Definition::KIND_DEFINTERFACE,
        'defprotocol' => Definition::KIND_DEFPROTOCOL,
        'defexception' => Definition::KIND_DEFEXCEPTION,
    ];

    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
    ) {}

    /**
     * Top-level definitions in a single source buffer (document symbols).
     *
     * @return list<Definition> possibly incomplete; see the class docblock
     */
    public function definitionsOf(string $source, string $uri): array
    {
        return $this->extract($source, $uri)['definitions'];
    }

    /**
     * Never throws and never signals partial success: an unparseable buffer is
     * indistinguishable from a buffer with nothing in it.
     *
     * @return array{
     *     namespace: string,
     *     namespaceLocation: Location|null,
     *     definitions: list<Definition>,
     *     references: array<string, list<Location>>,
     *     requires: array{aliases: array<string, string>, refers: array<string, string>},
     * } possibly incomplete; see the class docblock
     */
    public function extract(string $source, string $uri): array
    {
        $namespace = '';
        $namespaceLocation = null;
        $definitions = [];
        /** @var array<string, list<Location>> $references */
        $references = [];
        $requires = ['aliases' => [], 'refers' => []];

        try {
            foreach ($this->compilerFacade->readFormsBestEffort($source, $uri) as $form) {
                if ($namespace === '') {
                    $namespaceSymbol = $this->tryExtractNamespace($form);
                    if ($namespaceSymbol instanceof Symbol) {
                        $namespace = $namespaceSymbol->getFullName();
                        $start = $namespaceSymbol->getStartLocation();
                        $end = $namespaceSymbol->getEndLocation();
                        $namespaceLocation = new Location(
                            $uri,
                            $start?->getLine() ?? 0,
                            $this->oneBasedColumn($start),
                            $end?->getLine() ?? 0,
                            $this->oneBasedColumn($end),
                        );
                        $requires = $this->requires($form);
                        $this->collectReferReferences($form, $uri, $namespace, $requires, $references);
                        continue;
                    }
                }

                $definition = $this->tryExtractDefinition($form, $namespace, $uri);
                if ($definition instanceof Definition) {
                    $definitions[] = $definition;
                }

                $this->collectSymbolReferences($form, $uri, $namespace, $requires, $references);
            }
        } catch (Throwable) {
            // Best-effort extractor: if anything fails we just return what we have.
        }

        return [
            'namespace' => $namespace,
            'namespaceLocation' => $namespaceLocation,
            'definitions' => $definitions,
            'references' => $references,
            'requires' => $requires,
        ];
    }

    /**
     * Helper so tests/callers with a raw form (already read) can pull a definition directly.
     *
     * @internal
     */
    public function definitionFromForm(
        TypeInterface|string|float|int|bool|null $form,
        string $namespace,
        string $uri,
    ): ?Definition {
        return $this->tryExtractDefinition($form, $namespace, $uri);
    }

    private function tryExtractNamespace(mixed $form): ?Symbol
    {
        if (!$form instanceof PersistentListInterface || count($form) === 0) {
            return null;
        }

        $first = $form->get(0);
        if (!$first instanceof Symbol || $first->getName() !== Symbol::NAME_NS) {
            return null;
        }

        if (count($form) < 2) {
            return null;
        }

        $name = $form->get(1);
        if (!$name instanceof Symbol) {
            return null;
        }

        return $name;
    }

    private function tryExtractDefinition(mixed $form, string $namespace, string $uri): ?Definition
    {
        if (!$form instanceof PersistentListInterface || count($form) === 0) {
            return null;
        }

        $first = $form->get(0);
        if (!$first instanceof Symbol) {
            return null;
        }

        $formName = $first->getName();
        if (!isset(self::DEFINITION_FORMS[$formName])) {
            return null;
        }

        if (count($form) < 2) {
            return null;
        }

        $name = $form->get(1);
        if (!$name instanceof Symbol) {
            return null;
        }

        $start = $name->getStartLocation() ?? $first->getStartLocation();

        return new Definition(
            namespace: $namespace,
            name: $name->getName(),
            uri: $uri,
            line: $start?->getLine() ?? 0,
            col: $this->oneBasedColumn($start),
            kind: self::DEFINITION_FORMS[$formName],
            signature: $this->extractSignature($form, $formName),
            docstring: $this->extractDocstring($form, $formName),
            private: $this->isPrivate($form, $formName),
            deprecated: $this->extractDeprecation($form, $name),
        );
    }

    /**
     * Reads the `:deprecated` entry of the definition's metadata, either
     * attached to the name (`^:deprecated foo`) or in the metadata map. A
     * string value is the reason, `true` degrades to the literal
     * `'deprecated'`. Everything else (including the keyword merely being
     * *mentioned* in a docstring) means "not deprecated".
     *
     * @param PersistentListInterface<mixed> $form
     */
    private function extractDeprecation(PersistentListInterface $form, Symbol $name): string
    {
        $fromName = DeprecationResolver::reasonFromMeta($name->getMeta());
        if ($fromName !== '') {
            return $fromName;
        }

        $size = count($form);
        for ($i = 2; $i < $size; ++$i) {
            $child = $form->get($i);
            if ($child instanceof PersistentVectorInterface) {
                break;
            }

            if (!$child instanceof PersistentMapInterface) {
                continue;
            }

            $fromMap = DeprecationResolver::reasonFromMeta($child);
            if ($fromMap !== '') {
                return $fromMap;
            }
        }

        return '';
    }

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<string>
     */
    private function extractSignature(PersistentListInterface $form, string $formName): array
    {
        if (count($form) < 3) {
            return [];
        }

        $arities = [];
        $counter = count($form);
        for ($i = 2; $i < $counter; ++$i) {
            $child = $form->get($i);
            if ($child instanceof PersistentVectorInterface) {
                $arities[] = $this->vectorToSignature($child);
                break;
            }

            if ($child instanceof PersistentListInterface) {
                $head = count($child) > 0 ? $child->get(0) : null;
                if ($head instanceof PersistentVectorInterface) {
                    $arities[] = $this->vectorToSignature($head);
                }
            }
        }

        if ($arities === [] && isset(self::DEFINITION_FORMS[$formName]) && self::DEFINITION_FORMS[$formName] === Definition::KIND_DEF) {
            // plain def has no param list
            return [];
        }

        return $arities;
    }

    /**
     * @param PersistentVectorInterface<mixed> $vector
     */
    private function vectorToSignature(PersistentVectorInterface $vector): string
    {
        $parts = [];
        foreach ($vector as $item) {
            if ($item instanceof Symbol) {
                $parts[] = $item->getName();
            } elseif ($item instanceof Keyword) {
                $parts[] = ':' . $item->getName();
            } elseif (is_string($item)) {
                $parts[] = '"' . $item . '"';
            }
        }

        return '[' . implode(' ', $parts) . ']';
    }

    /**
     * @param PersistentListInterface<mixed> $form
     */
    private function extractDocstring(PersistentListInterface $form, string $formName): string
    {
        if (!in_array(self::DEFINITION_FORMS[$formName] ?? '', [
            Definition::KIND_DEFN,
            Definition::KIND_DEFMACRO,
        ], true)) {
            return '';
        }

        if (count($form) < 3) {
            return '';
        }

        $candidate = $form->get(2);
        if (is_string($candidate)) {
            return $candidate;
        }

        return '';
    }

    /**
     * @param PersistentListInterface<mixed> $form
     */
    private function isPrivate(PersistentListInterface $form, string $formName): bool
    {
        if (str_ends_with($formName, '-')) {
            return true;
        }

        if (count($form) < 3) {
            return false;
        }

        $counter = count($form);

        // Look for metadata map attached between name and value
        for ($i = 2; $i < $counter; ++$i) {
            $child = $form->get($i);
            if ($child instanceof PersistentMapInterface) {
                $priv = $child->find(Keyword::create('private'));
                if ($priv === true) {
                    return true;
                }
            } elseif ($child instanceof PersistentVectorInterface) {
                break;
            }
        }

        return false;
    }

    /**
     * The `:as` aliases and `:refer`red names of an `ns` form's `:require`
     * clauses, in both the `(:require a.b :as b :refer [f])` and the
     * `(:require [a.b :as b :refer [f]])` spellings.
     *
     * @return array{aliases: array<string, string>, refers: array<string, string>}
     */
    private function requires(mixed $nsForm): array
    {
        $requires = ['aliases' => [], 'refers' => []];
        if (!$nsForm instanceof PersistentListInterface) {
            return $requires;
        }

        foreach ($nsForm as $clause) {
            if (!$clause instanceof PersistentListInterface || count($clause) === 0) {
                continue;
            }

            $head = $clause->get(0);
            if (!$head instanceof Keyword || $head->getName() !== 'require') {
                continue;
            }

            // An option keyword, or the value after one, extends the current
            // entry; any other item (a namespace symbol or a vector) starts one.
            $entry = [];
            $isHead = true;
            foreach ($clause as $item) {
                if ($isHead) {
                    $isHead = false;
                    continue;
                }

                if ($item instanceof Keyword || ($entry !== [] && $entry[count($entry) - 1] instanceof Keyword)) {
                    $entry[] = $item;
                    continue;
                }

                $requires = $this->addRequire($requires, $entry);
                $entry = $item instanceof PersistentVectorInterface ? $item->toArray() : [$item];
            }

            $requires = $this->addRequire($requires, $entry);
        }

        return $requires;
    }

    /**
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     * @param array<mixed>                                                         $entry    a namespace symbol, then keyword options
     *
     * @return array{aliases: array<string, string>, refers: array<string, string>}
     */
    private function addRequire(array $requires, array $entry): array
    {
        $entry = array_values($entry);
        $required = $entry[0] ?? null;
        if (!$required instanceof Symbol) {
            return $requires;
        }

        $namespace = $required->getFullName();
        $count = count($entry);
        for ($i = 1; $i + 1 < $count; $i += 2) {
            $option = $entry[$i];
            $value = $entry[$i + 1];
            if (!$option instanceof Keyword) {
                continue;
            }

            if ($option->getName() === 'as' && $value instanceof Symbol) {
                $requires['aliases'][$value->getFullName()] = $namespace;
            } elseif ($option->getName() === 'refer' && $value instanceof PersistentVectorInterface) {
                foreach ($value as $referred) {
                    if ($referred instanceof Symbol) {
                        $requires['refers'][$referred->getName()] = $namespace;
                    }
                }
            }
        }

        return $requires;
    }

    /**
     * The names in an `ns` form's `:refer` vectors are uses too: a rename
     * must rewrite `add` in `(:require app.calc :refer [add])`.
     *
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     * @param array<string, list<Location>>                                        $references
     */
    private function collectReferReferences(mixed $form, string $uri, string $namespace, array $requires, array &$references): void
    {
        if (!$form instanceof PersistentListInterface && !$form instanceof PersistentVectorInterface) {
            return;
        }

        $previous = null;
        foreach ($form as $item) {
            if ($previous instanceof Keyword && $previous->getName() === 'refer' && $item instanceof PersistentVectorInterface) {
                $this->collectSymbolReferences($item, $uri, $namespace, $requires, $references);
            } else {
                $this->collectReferReferences($item, $uri, $namespace, $requires, $references);
            }

            $previous = $item;
        }
    }

    /**
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     * @param array<string, list<Location>>                                        $references
     */
    private function collectSymbolReferences(mixed $form, string $uri, string $namespace, array $requires, array &$references): void
    {
        if ($form instanceof Symbol) {
            $full = $form->getFullName();
            if ($full === '' || $full === '/') {
                return;
            }

            $location = $form->getStartLocation();
            if (!$location instanceof SourceLocation) {
                return;
            }

            $key = $this->refKey($form, $namespace, $requires);
            if ($key === null) {
                return;
            }

            // The span is the name, `add` in `calc/add` too, so a rename
            // that rewrites it keeps the alias or namespace in front.
            $end = $form->getEndLocation();
            $endCol = $end instanceof SourceLocation && $end->getLine() === $location->getLine()
                ? $this->oneBasedColumn($end)
                : $this->oneBasedColumn($location) + mb_strlen($full, 'UTF-8');
            $references[$key][] = new Location(
                uri: $uri,
                line: $location->getLine(),
                col: $endCol - mb_strlen($form->getName(), 'UTF-8'),
                endLine: $location->getLine(),
                endCol: $endCol,
            );

            return;
        }

        if ($form instanceof PersistentListInterface
            || $form instanceof PersistentVectorInterface
        ) {
            foreach ($form as $child) {
                $this->collectSymbolReferences($child, $uri, $namespace, $requires, $references);
            }

            return;
        }

        if ($form instanceof PersistentMapInterface) {
            foreach ($form as $k => $v) {
                $this->collectSymbolReferences($k, $uri, $namespace, $requires, $references);
                $this->collectSymbolReferences($v, $uri, $namespace, $requires, $references);
            }
        }
    }

    /**
     * Build the "ns/name" reference key for a symbol:
     * - if it's qualified (foo/bar) use it as-is, an `:as` alias replaced by its namespace,
     * - a `:refer`red name belongs to the namespace it was referred from,
     * - otherwise anchor it to the current file namespace (so same-file references resolve).
     *
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     */
    private function refKey(Symbol $sym, string $namespace, array $requires): ?string
    {
        $ns = $sym->getNamespace();
        $name = $sym->getName();

        if ($name === '' || !$this->isPlainIdentifier($name)) {
            return null;
        }

        if ($ns !== null && $ns !== '') {
            return ($requires['aliases'][$ns] ?? $ns) . '/' . $name;
        }

        if (isset($requires['refers'][$name])) {
            return $requires['refers'][$name] . '/' . $name;
        }

        if ($namespace === '') {
            return $name;
        }

        return $namespace . '/' . $name;
    }

    private function isPlainIdentifier(string $name): bool
    {
        // Ignore purely syntactic markers (`&`, `.`, etc.) that appear in fn params.
        return $name !== '&' && $name !== '.';
    }

    /**
     * SourceLocation columns are 0-based; Location and Definition are 1-based,
     * because PositionConverter subtracts one on the way out to LSP. 0 stays 0
     * to keep meaning "unknown".
     */
    private function oneBasedColumn(?SourceLocation $location): int
    {
        return $location instanceof SourceLocation ? $location->getColumn() + 1 : 0;
    }
}
