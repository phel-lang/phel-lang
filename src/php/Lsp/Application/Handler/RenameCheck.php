<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Application\Session\WorkspaceIndexer;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Facade\ApiFacadeInterface;

use function array_pop;

/**
 * Tells whether the new name means something else at one of the places: a
 * parameter `sum` hides a function `sum`, and `count` behind the rename is no
 * longer the one of the library. It makes the changes on a copy and reads that:
 * the new name has to have the uses of the old one, and no other.
 *
 * @internal
 */
final readonly class RenameCheck
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private WorkspaceIndexer $indexer,
        private UriConverter $uris,
    ) {}

    /**
     * @param list<array{Definition, string}> $names        each with its new name
     * @param list<Replacement>               $replacements
     */
    public function firstOtherMeaning(Session $session, ProjectIndex $before, array $names, array $replacements): ?Location
    {
        $after = $this->indexer->indexWith($session, $this->changedTexts($replacements));
        foreach ($names as [$definition, $newName]) {
            $place = $this->firstDifference(
                $this->apiFacade->findReferences($before, $definition->namespace, $definition->name),
                $this->apiFacade->findReferences($after, $definition->namespace, $newName),
            );
            if ($place instanceof Location) {
                return $place;
            }
        }

        return null;
    }

    /**
     * @param list<Replacement> $replacements
     *
     * @return array<string, string> by file
     */
    private function changedTexts(array $replacements): array
    {
        $byFile = [];
        foreach ($replacements as $replacement) {
            $byFile[$this->uris->toRealPath($replacement->place->uri)][] = $replacement;
        }

        $texts = [];
        foreach ($byFile as $file => $inFile) {
            $texts[$file] = Replacement::applyAll($this->indexer->textOf($file) ?? '', $inFile);
        }

        return $texts;
    }

    /**
     * Compares line by line, because a rename moves the columns.
     *
     * @param list<Location> $before
     * @param list<Location> $after
     */
    private function firstDifference(array $before, array $after): ?Location
    {
        $uses = [];
        foreach ($before as $place) {
            $uses[$place->uri][$place->line][] = $place;
        }

        foreach ($after as $place) {
            if (($uses[$place->uri][$place->line] ?? []) === []) {
                return $place;
            }

            array_pop($uses[$place->uri][$place->line]);
        }

        foreach ($uses as $lines) {
            foreach ($lines as $places) {
                if ($places !== []) {
                    return $places[0];
                }
            }
        }

        return null;
    }
}
