<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\PositionConverter;
use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Facade\ApiFacadeInterface;

use function is_string;
use function mb_strlen;

/**
 * Rename a symbol across the workspace. Uses findReferences for all
 * call-sites plus the definition site itself.
 *
 * @phpstan-import-type Range from PositionConverter
 * @phpstan-import-type TextEdit from PositionConverter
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

        $symbol = $this->symbols->resolve($context);
        if (!$symbol['definition'] instanceof Definition) {
            // A local, a function of the library or an unknown name: to change
            // only the uses would break them.
            return null;
        }

        $references = $this->apiFacade->findReferences($context->index, $symbol['namespace'], $symbol['name']);

        return $this->buildWorkspaceEdit($references, $symbol['definition'], $symbol['name'], $newName);
    }

    /**
     * @param list<Location> $references
     *
     * @return array{changes: array<string, list<TextEdit>>}
     */
    private function buildWorkspaceEdit(
        array $references,
        Definition $definition,
        string $oldName,
        string $newName,
    ): array {
        $nameLen = mb_strlen($oldName);
        $uri = $this->uris->toClientUri($definition->uri);
        $range = $this->positions->toLspRange(
            $definition->line,
            $definition->col,
            $definition->line,
            $definition->col + $nameLen,
            $definition->uri,
        );
        /** @var array<string, list<TextEdit>> $changes */
        $changes = [$uri => [['range' => $range, 'newText' => $newName]]];
        // The definition site is also in its own reference list, and the LSP
        // spec leaves overlapping edits undefined, so the same span must be
        // emitted once.
        $seen = [$this->editKey($uri, $range) => true];

        foreach ($references as $location) {
            $uri = $this->uris->toClientUri($location->uri);
            $range = $this->positions->toLspRange(
                $location->line,
                $location->col,
                $location->endLine > 0 ? $location->endLine : $location->line,
                $location->endCol > 0 ? $location->endCol : $location->col + $nameLen,
                $location->uri,
            );
            $key = $this->editKey($uri, $range);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $changes[$uri][] = ['range' => $range, 'newText' => $newName];
        }

        return ['changes' => $changes];
    }

    /**
     * @param Range $range
     */
    private function editKey(string $uri, array $range): string
    {
        return implode(':', [
            $uri,
            $range['start']['line'],
            $range['start']['character'],
            $range['end']['line'],
            $range['end']['character'],
        ]);
    }
}
