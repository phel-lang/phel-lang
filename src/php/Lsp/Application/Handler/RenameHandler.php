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
use Phel\Shared\Api\UnreadSource;
use Phel\Shared\Facade\ApiFacadeInterface;

use function in_array;
use function is_string;
use function mb_strlen;
use function sprintf;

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

        $this->assertEveryUseIsKnown($context, $symbol['definition']);
        $references = $this->apiFacade->findReferences($context->index, $symbol['namespace'], $symbol['name']);

        return $this->buildWorkspaceEdit($references, $symbol['definition'], $symbol['name'], $newName);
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
