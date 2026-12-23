<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Application\Session\WorkspaceIndexer;

/**
 * Runs a handler that answers from the project index, once the index knows the
 * open documents as they are now.
 *
 * @internal
 */
final readonly class OnFreshIndex implements HandlerInterface
{
    public function __construct(
        private HandlerInterface $handler,
        private WorkspaceIndexer $indexer,
        private ParamsExtractor $params,
    ) {}

    public function method(): string
    {
        return $this->handler->method();
    }

    public function isNotification(): bool
    {
        return $this->handler->isNotification();
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<array-key, mixed>|null
     */
    public function handle(array $params, Session $session): ?array
    {
        $this->indexer->refresh($session, $this->params->uri($params));

        return $this->handler->handle($params, $session);
    }
}
