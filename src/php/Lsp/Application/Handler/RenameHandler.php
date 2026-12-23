<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\PositionConverter;
use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Domain\RequestFailedException;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Api\UnreadSource;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Munge;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function is_string;
use function mb_strlen;
use function sprintf;

/**
 * Renames a definition with every use in the project, and the names that its
 * form makes from it: `->Point`, `map->Point` and `Point?` for a record.
 *
 * @phpstan-import-type Range from PositionConverter
 *
 * @internal
 */
final readonly class RenameHandler implements HandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private PositionConverter $positions,
        private UriConverter $uris,
        private ParamsExtractor $params,
        private SymbolResolver $symbols,
    ) {}

    public function method(): string
    {
        return 'textDocument/rename';
    }

    public function isNotification(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>|null
     */
    public function handle(array $params, Session $session): ?array
    {
        $newName = is_string($params['newName'] ?? null) ? $params['newName'] : '';
        if ($newName === '') {
            return null;
        }

        $context = CursorContext::resolve($params, $session, $this->params, $this->apiFacade);
        if (!$context instanceof CursorContext) {
            return null;
        }

        $definition = $this->symbols->resolve($context)['definition'];
        if (!$definition instanceof Definition) {
            // A local, a function of the library or an unknown name: to change
            // only the uses would break them.
            return null;
        }

        if (!$this->apiFacade->isName($newName)) {
            throw new RequestFailedException(sprintf('Cannot rename %s: "%s" is no name.', $definition->name, $newName));
        }

        $this->assertEveryUseIsKnown($context, $definition);

        return ['changes' => $this->changes($context, $definition, $this->writtenName($definition, $newName))];
    }

    /**
     * @return array<string, list<array{range: Range, newText: string}>> by URI
     */
    private function changes(CursorContext $context, Definition $definition, string $writtenName): array
    {
        $changes = [];
        $names = $this->namesToChange($context->index, $definition);
        $this->assertFree($context->index, $names, $writtenName);
        foreach ($names as $changed) {
            $this->assertEveryUseIsKnown($context, $changed);
            $places = $this->apiFacade->findReferences($context->index, $changed->namespace, $changed->name);
            if ($changed->derivedFrom === '') {
                $places[] = $this->placeOf($changed);
            }

            foreach ($places as $place) {
                $newText = $this->newText($place, $changed->name, $changed->nameAfter($writtenName));
                if ($newText === null) {
                    continue;
                }

                $range = $this->rangeOf($place, $changed->name);
                // The definition is also in its own reference list, and the LSP
                // spec leaves overlapping edits undefined: one edit for each span.
                $changes[$this->uris->toClientUri($place->uri)][$this->spanOf($range)] = [
                    'range' => $range,
                    'newText' => $newText,
                ];
            }
        }

        return array_map(array_values(...), $changes);
    }

    /**
     * `(use app.shapes.big_box :as Box)` names the PHP class of `big-box`, and
     * the uses of `Box` in that file stay.
     */
    private function newText(Location $place, string $name, string $newName): ?string
    {
        $text = $this->positions->textAt($place);
        if ($text === $name || $text === '') {
            return $newName;
        }

        $munge = new Munge();

        return $text === $munge->encode($name) ? $munge->encode($newName) : null;
    }

    /**
     * `Dot` can be free while `->Dot` is not.
     *
     * @param list<Definition> $names
     */
    private function assertFree(ProjectIndex $index, array $names, string $writtenName): void
    {
        foreach ($names as $changed) {
            $newName = $changed->nameAfter($writtenName);
            $other = $index->definitions[$changed->namespace . '/' . $newName] ?? null;
            if ($other instanceof Definition && !in_array($other, $names, true)) {
                throw new RequestFailedException(sprintf(
                    'Cannot rename %s: %s has a definition %s already.',
                    $changed->name,
                    $changed->namespace,
                    $newName,
                ));
            }
        }
    }

    /**
     * `->Point` renamed to `->Dot` means `Dot` for the record.
     */
    private function writtenName(Definition $definition, string $newName): string
    {
        return $definition->writtenNameFor($newName) ?? throw new RequestFailedException(sprintf(
            '%s comes from the name %s. Its new name needs the same form, such as %s.',
            $definition->name,
            $definition->derivedFrom,
            $definition->nameAfter('NewName'),
        ));
    }

    /**
     * @return list<Definition>
     */
    private function namesToChange(ProjectIndex $index, Definition $definition): array
    {
        return array_values(array_filter(
            $index->definitions,
            static fn(Definition $other): bool => $other->namespace === $definition->namespace
                && $other->writtenName() === $definition->writtenName(),
        ));
    }

    private function placeOf(Definition $definition): Location
    {
        return new Location($definition->uri, $definition->line, $definition->col, $definition->line, $definition->col + mb_strlen($definition->name));
    }

    /**
     * @return Range
     */
    private function rangeOf(Location $location, string $name): array
    {
        return $this->positions->toLspRange(
            $location->line,
            $location->col,
            $location->endLine > 0 ? $location->endLine : $location->line,
            $location->endCol > 0 ? $location->endCol : $location->col + mb_strlen($name),
            $location->uri,
        );
    }

    /**
     * @param Range $range
     */
    private function spanOf(array $range): string
    {
        ['start' => $start, 'end' => $end] = $range;

        return implode(':', [$start['line'], $start['character'], $end['line'], $end['character']]);
    }

    /**
     * A rename that leaves out one use breaks the code.
     */
    private function assertEveryUseIsKnown(CursorContext $context, Definition $definition): void
    {
        if (!in_array($this->uris->toRealPath($context->document->uri), $context->index->files, true)) {
            throw $this->isOutside($context->document->uri, $definition);
        }

        $unread = $context->index->unreadUseOf($definition);
        if ($unread instanceof UnreadSource) {
            throw new RequestFailedException(sprintf(
                'Cannot rename %s: %s mentions it, and the form in line %d%s is broken.',
                $definition->name,
                $this->pathOf($unread->uri),
                $unread->brokenForm->line,
                $unread->brokenForm->uri === $unread->uri ? '' : ' of ' . $this->pathOf($unread->brokenForm->uri),
            ));
        }

        if (!isset($context->index->definitions[$definition->fullName()])) {
            throw $this->isOutside($definition->uri, $definition);
        }
    }

    private function isOutside(string $file, Definition $definition): RequestFailedException
    {
        return new RequestFailedException(sprintf(
            'Cannot rename %s: %s is not part of the project, so its uses are unknown.',
            $definition->name,
            $this->pathOf($file),
        ));
    }

    private function pathOf(string $file): string
    {
        return $this->uris->toFilePath($this->uris->toClientUri($file));
    }
}
