<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Throwable;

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
 * - only the forms that `DefinitionReader` knows are seen, so what a macro of the
 *   project defines is invisible.
 *
 * Callers must treat "absent" as "not found by this pass", not as "does not
 * exist": this feeds editor tooling (completion, jump-to-def, lint), where a
 * missing entry degrades a feature and a thrown exception would kill the run.
 *
 * @phpstan-import-type Uses from ReferenceCollector
 *
 * @phpstan-type Requires array{aliases: array<string, string>, refers: array<string, string>, imports: array<string, string>}
 * @phpstan-type Extraction array{
 *     namespace: string,
 *     namespaceLocation: Location|null,
 *     definitions: list<Definition>,
 *     uses: Uses,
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
    private TypesInStrings $typesInStrings;

    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
        private NamespaceFormReader $namespaceForm = new NamespaceFormReader(),
        private DefinitionReader $definitionReader = new DefinitionReader(),
    ) {
        $this->typesInStrings = new TypesInStrings($compilerFacade);
    }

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
        $requires = ['aliases' => [], 'refers' => [], 'imports' => []];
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

                if ($this->namespaceForm->isLostClause($form) || $this->namespaceForm->namespaceIn($form) instanceof Symbol) {
                    // The rest of the file belongs to another namespace, or uses unknown names.
                    $brokenLines[] = $this->lineOf($form);
                    $hasAliases = false;
                }

                array_push($definitions, ...$this->definitionReader->definitionsIn($form, $namespace, $uri));
                $references->collect($form);
            } catch (Throwable) {
                // One form must not hide the others: a rename would miss their uses.
                $brokenLines[] = $this->lineOf($form);
            }
        }

        if ($forms->getReturn() !== null) {
            $brokenLines[] = $forms->getReturn();
        }

        foreach ($this->typesInStrings->in($source, $uri) as [$type, $place]) {
            $references->collectTypeAt($type, $place);
        }

        $isNamespaceUnread = $namespace === '' && $brokenLines !== [] && preg_match('/\((?:in-)?ns\s/', $source) === 1;

        return [
            'namespace' => $namespace,
            'namespaceLocation' => $namespaceLocation,
            'definitions' => $definitions,
            'uses' => $references->uses(),
            'requires' => $requires,
            'brokenLine' => $brokenLines === [] ? null : min($brokenLines),
            'hasAliases' => $hasAliases && !$isNamespaceUnread,
            'isNamespaceUnread' => $isNamespaceUnread,
        ];
    }

    private function lineOf(mixed $form): int
    {
        return $form instanceof TypeInterface ? $form->getStartLocation()?->getLine() ?? 1 : 1;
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
