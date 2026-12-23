<?php

declare(strict_types=1);

namespace Phel\Lint\Application\Rule;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Lint\Domain\FileAnalysis;
use Phel\Lint\Domain\LintRuleInterface;
use Phel\Shared\LintRuleCodes;

use function count;
use function sprintf;

/**
 * Flags `(:require foo)` or `(:require foo :refer [bar])` entries whose
 * alias and referred symbols are never mentioned anywhere else in the file
 * or in the files it loads into its namespace.
 *
 * @phpstan-type RequireEntry array{alias:string, refers:list<string>, display:string, anchor: bool|float|int|string|TypeInterface|null}
 *
 * @internal
 */
final readonly class UnusedRequireRule implements LintRuleInterface
{
    public function code(): string
    {
        return LintRuleCodes::UNUSED_REQUIRE;
    }

    public function apply(FileAnalysis $analysis): array
    {
        $nsForm = NamespaceForm::find($analysis->forms);
        if (!$nsForm instanceof PersistentListInterface) {
            return [];
        }

        $requires = $this->collectRequires($nsForm);
        if ($requires === []) {
            return [];
        }

        $usedSymbols = NamespaceForm::collectNamespaceSymbolUses($analysis, $nsForm);
        if ($usedSymbols === null) {
            return [];
        }

        $types = TypeNameUses::in([...$analysis->forms, ...$analysis->loadedForms ?? []], $nsForm);
        $result = [];
        foreach ($requires as $entry) {
            $alias = $entry['alias'];
            $refers = $entry['refers'];
            $anchor = $entry['anchor'];
            if ($types->need($entry['display'], $alias, $refers)) {
                continue;
            }

            $aliasUsed = $alias !== '' && $this->symbolUsed($alias, $usedSymbols);
            $referUsed = false;

            foreach ($refers as $refer) {
                if ($this->symbolUsed($refer, $usedSymbols)) {
                    $referUsed = true;

                    break;
                }
            }

            if (!$aliasUsed && !$referUsed && $refers === []) {
                $result[] = DiagnosticBuilder::fromForm(
                    $this->code(),
                    sprintf("Unused require: '%s'.", $entry['display']),
                    $analysis->uri,
                    $anchor,
                );
            } elseif (!$aliasUsed && $refers !== [] && !$referUsed) {
                $result[] = DiagnosticBuilder::fromForm(
                    $this->code(),
                    sprintf("Unused require: '%s' (no referred symbols or alias are used).", $entry['display']),
                    $analysis->uri,
                    $anchor,
                );
            }
        }

        return $result;
    }

    /**
     * @param PersistentListInterface<mixed> $nsForm
     *
     * @return list<RequireEntry>
     */
    private function collectRequires(PersistentListInterface $nsForm): array
    {
        $result = [];
        foreach (NsClauseIterator::clauses($nsForm, 'require') as $clause) {
            foreach ($this->parseRequireClauseEntries($clause) as $entry) {
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param PersistentListInterface<mixed> $clause
     *
     * @return list<RequireEntry>
     */
    private function parseRequireClauseEntries(PersistentListInterface $clause): array
    {
        $entries = [];
        $size = count($clause);

        for ($i = 1; $i < $size; ++$i) {
            $item = $clause->get($i);

            if ($item instanceof PersistentVectorInterface) {
                $entries[] = $this->parseVectorEntry($item);

                continue;
            }

            if ($item instanceof Symbol) {
                [$entry, $advance] = $this->parseFlatEntry($clause, $i);
                $entries[] = $entry;
                $i = $advance - 1;
            }
        }

        return $entries;
    }

    /**
     * @param PersistentVectorInterface<mixed> $vector
     *
     * @return RequireEntry
     */
    private function parseVectorEntry(PersistentVectorInterface $vector): array
    {
        $target = null;
        $alias = null;
        $refers = [];

        $count = count($vector);
        for ($i = 0; $i < $count; ++$i) {
            $item = $vector->get($i);

            if ($i === 0 && $item instanceof Symbol) {
                $target = $item;

                continue;
            }

            if (!$item instanceof Keyword) {
                continue;
            }

            $next = $i + 1 < $count ? $vector->get($i + 1) : null;
            if ($item->getName() === 'as' && $next instanceof Symbol) {
                $alias = $next->getName();
                ++$i;
            } elseif ($item->getName() === 'refer' && $next instanceof PersistentVectorInterface) {
                foreach ($next as $r) {
                    if ($r instanceof Symbol) {
                        $refers[] = $r->getName();
                    }
                }

                ++$i;
            }
        }

        return [
            'alias' => $alias ?? $this->defaultAlias($target),
            'refers' => $refers,
            'display' => $target instanceof Symbol ? $target->getName() : 'unknown',
            'anchor' => $vector,
        ];
    }

    /**
     * @param PersistentListInterface<mixed> $clause
     *
     * @return array{0: RequireEntry, 1: int}
     */
    private function parseFlatEntry(PersistentListInterface $clause, int $startIndex): array
    {
        $size = count($clause);
        /** @var bool|float|int|string|TypeInterface|null $target */
        $target = $clause->get($startIndex);
        $alias = null;
        $refers = [];
        $i = $startIndex + 1;

        while ($i < $size) {
            $item = $clause->get($i);
            if ($item instanceof Symbol || $item instanceof PersistentVectorInterface) {
                break;
            }

            if (!$item instanceof Keyword) {
                break;
            }

            $next = $i + 1 < $size ? $clause->get($i + 1) : null;
            if ($item->getName() === 'as' && $next instanceof Symbol) {
                $alias = $next->getName();
                $i += 2;

                continue;
            }

            if ($item->getName() === 'refer' && $next instanceof PersistentVectorInterface) {
                foreach ($next as $r) {
                    if ($r instanceof Symbol) {
                        $refers[] = $r->getName();
                    }
                }

                $i += 2;

                continue;
            }

            $i += 2;
        }

        return [[
            'alias' => $alias ?? $this->defaultAlias($target),
            'refers' => $refers,
            'display' => $target instanceof Symbol ? $target->getName() : 'unknown',
            'anchor' => $target,
        ], $i];
    }

    /**
     * `(:require phel.json)` binds the alias `json`, exactly as
     * `(:require phel\json)` does. Splitting only on `\` produced the alias
     * `phel.json`, which no call site ever writes, so every dot-separated
     * require with no explicit `:as` was reported as unused.
     */
    private function defaultAlias(mixed $target): string
    {
        if (!$target instanceof Symbol) {
            return '';
        }

        return SymbolAlias::lastSegment($target->getName());
    }

    /**
     * @param array<string, true> $usedSymbols
     */
    private function symbolUsed(string $name, array $usedSymbols): bool
    {
        return $name !== '' && isset($usedSymbols[$name]);
    }
}
