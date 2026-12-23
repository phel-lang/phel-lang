<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\PhelFnNormalizerInterface;
use Phel\Api\Domain\PointCompleterInterface;
use Phel\Shared\Api\Completion;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\ProjectIndex;

use Throwable;

use function str_starts_with;

/**
 * Context-aware completion: scans the source parse tree for bindings
 * in scope at the given point, then unions that with
 * project-index definitions and the public phel-core API.
 *
 * SUGGESTIONS, NOT A SYMBOL TABLE. The returned list is deliberately a
 * best-effort superset-of-nothing: it can be short, and never signals why:
 *
 * - a macro of the project that binds names is an ordinary call here;
 * - the phel-core catalogue is skipped entirely when core is not loaded.
 *
 * Each of those paths swallows its `Throwable` on purpose: a completion popup
 * that is missing an entry is a small annoyance, one that raises is a broken
 * editor.
 *
 * @internal
 */
final readonly class PointCompleter implements PointCompleterInterface
{
    public function __construct(
        private PhelFnNormalizerInterface $phelFnNormalizer,
        private NameReader $nameReader,
        private FormReader $formReader,
        private PhpInteropCompleter $phpInteropCompleter = new PhpInteropCompleter(),
    ) {}

    /**
     * @return list<Completion> possibly incomplete; see the class docblock
     */
    public function completeAtPoint(string $source, int $line, int $col, ProjectIndex $index): array
    {
        // PHP-interop positions (php/->, php/::, php/new, \FQN, php/fn) take
        // precedence. A null result means the cursor is not in such a position;
        // an empty list means it is, but nothing matched, so fall through to
        // Phel completion rather than suppressing it.
        $phpCompletions = $this->phpInteropCompleter->completeAtPoint($source, $line, $col);
        if ($phpCompletions !== null && $phpCompletions !== []) {
            return $phpCompletions;
        }

        $word = $this->nameReader->at($source, $line, $col);
        $prefix = $word->typed;
        if ($prefix === null) {
            return [];
        }

        $locals = $this->collectLocalsAtPoint($source, $line, $col, $word->name);
        $projectDefs = $this->collectProjectDefinitions($index);
        $coreFns = $this->collectCoreFunctions();

        $results = [];
        $seen = [];

        foreach ($locals as $local) {
            if (($prefix === '' || str_starts_with($local, $prefix)) && !isset($seen[$local])) {
                $seen[$local] = true;
                $results[] = new Completion(
                    label: $local,
                    kind: Completion::KIND_LOCAL,
                    detail: 'local binding',
                );
            }
        }

        foreach ($projectDefs as $completion) {
            if ($prefix !== '' && !str_starts_with($completion->label, $prefix)) {
                continue;
            }

            if (!isset($seen[$completion->label])) {
                $seen[$completion->label] = true;
                $results[] = $completion;
            }
        }

        foreach ($coreFns as $completion) {
            if ($prefix !== '' && !str_starts_with($completion->label, $prefix)) {
                continue;
            }

            if (!isset($seen[$completion->label])) {
                $seen[$completion->label] = true;
                $results[] = $completion;
            }
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function collectLocalsAtPoint(string $source, int $line, int $col, string $name): array
    {
        try {
            return LocalNames::at($this->formReader->at($source, 'point', $line, $col), new SourcePoint($line, $col), $name);
        } catch (Throwable) {
            // Best-effort only
            return [];
        }
    }

    /**
     * @return list<Completion>
     */
    private function collectProjectDefinitions(ProjectIndex $index): array
    {
        $result = [];
        foreach ($index->definitions as $def) {
            $result[] = new Completion(
                label: $def->name,
                kind: $def->kind === Definition::KIND_DEFMACRO ? Completion::KIND_MACRO : Completion::KIND_GLOBAL,
                detail: $def->namespace,
                documentation: $def->docstring,
            );
        }

        return $result;
    }

    /**
     * @return list<Completion>
     */
    private function collectCoreFunctions(): array
    {
        $result = [];
        try {
            foreach ($this->phelFnNormalizer->getPhelFunctions(['phel.core']) as $fn) {
                $result[] = new Completion(
                    label: $fn->name,
                    kind: Completion::KIND_GLOBAL,
                    detail: $fn->namespace,
                    documentation: $fn->description,
                );
            }
        } catch (Throwable) {
            // Core not loaded in this environment: ignore quietly so callers still get locals.
        }

        return $result;
    }
}
