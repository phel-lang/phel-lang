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

use function count;
use function in_array;
use function is_string;
use function min;
use function preg_match;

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
 * - a form that cannot be read is left out, and the others count: `brokenLine` is
 *   the line of the first one. `hasAliases` is false when the `ns` form is broken,
 *   so that nobody knows what `a/total` or a `:refer`red name stands for;
 * - only literal top-level `def*` forms are seen, so definitions produced by a
 *   macro expansion are invisible.
 *
 * Callers must treat "absent" as "not found by this pass", not as "does not
 * exist": this feeds editor tooling (completion, jump-to-def, lint), where a
 * missing entry degrades a feature and a thrown exception would kill the run.
 *
 * @phpstan-type Requires array{aliases: array<string, string>, refers: array<string, string>}
 * @phpstan-type Extraction array{
 *     namespace: string,
 *     namespaceLocation: Location|null,
 *     definitions: list<Definition>,
 *     references: array<string, list<Location>>,
 *     requires: Requires,
 *     brokenLine: int|null,
 *     hasAliases: bool,
 *     isNamespaceUnread: bool,
 * }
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
        private NamespaceFormReader $namespaceForm = new NamespaceFormReader(),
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
     * @return Extraction possibly incomplete; see the class docblock. A file that starts with `in-ns` has no namespace location
     */
    public function extract(string $source, string $uri): array
    {
        $namespace = '';
        $namespaceLocation = null;
        $definitions = [];
        $references = new ReferenceCollector($source, $uri);
        $requires = ['aliases' => [], 'refers' => []];
        $brokenLines = [];
        $hasAliases = true;

        $forms = $this->compilerFacade->readFormsWithGaps($source, $uri);
        foreach ($forms as $form) {
            try {
                if ($namespace === '') {
                    $namespaceSymbol = $this->namespaceForm->namespaceIn($form);
                    if ($namespaceSymbol instanceof Symbol) {
                        $namespace = $namespaceSymbol->getFullName();
                        $references->enterNamespace($namespace, $requires);
                        if ($this->namespaceForm->isPart($form)) {
                            continue;
                        }

                        $start = $namespaceSymbol->getStartLocation();
                        $end = $namespaceSymbol->getEndLocation();
                        $namespaceLocation = new Location(
                            $uri,
                            $start?->getLine() ?? 0,
                            $this->oneBasedColumn($start),
                            $end?->getLine() ?? 0,
                            $this->oneBasedColumn($end),
                        );
                        $requires = $this->namespaceForm->requires($form);
                        $references->enterNamespace($namespace, $requires);
                        $references->collectReferred($form);
                        if ($this->namespaceForm->hasStrayParts($form)) {
                            $brokenLines[] = $this->lineOf($form);
                            $hasAliases = false;
                        }

                        continue;
                    }
                }

                if ($this->namespaceForm->isLostClause($form)) {
                    $brokenLines[] = $this->lineOf($form);
                    $hasAliases = false;
                }

                $definition = $this->tryExtractDefinition($form, $namespace, $uri);
                if ($definition instanceof Definition) {
                    $definitions[] = $definition;
                }

                $references->collect($form);
            } catch (Throwable) {
                // One form must not hide the others: a rename would miss their uses.
                $brokenLines[] = $this->lineOf($form);
            }
        }

        if ($forms->getReturn() !== null) {
            $brokenLines[] = $forms->getReturn();
        }

        $isNamespaceUnread = $namespace === '' && $brokenLines !== [] && preg_match('/\((?:in-)?ns\s/', $source) === 1;

        return [
            'namespace' => $namespace,
            'namespaceLocation' => $namespaceLocation,
            'definitions' => $definitions,
            'references' => $references->references(),
            'requires' => $requires,
            'brokenLine' => $brokenLines === [] ? null : min($brokenLines),
            'hasAliases' => $hasAliases && !$isNamespaceUnread,
            'isNamespaceUnread' => $isNamespaceUnread,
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

    private function lineOf(mixed $form): int
    {
        return $form instanceof TypeInterface ? $form->getStartLocation()?->getLine() ?? 1 : 1;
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
     * SourceLocation columns are 0-based; Location and Definition are 1-based,
     * because PositionConverter subtracts one on the way out to LSP. 0 stays 0
     * to keep meaning "unknown".
     */
    private function oneBasedColumn(?SourceLocation $location): int
    {
        return $location instanceof SourceLocation ? $location->getColumn() + 1 : 0;
    }
}
