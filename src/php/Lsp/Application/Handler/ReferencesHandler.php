<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\LocationConverter;
use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Shared\Facade\ApiFacadeInterface;

/**
 * @internal
 */
final readonly class ReferencesHandler implements HandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private LocationConverter $locations,
        private ParamsExtractor $params,
        private SymbolResolver $symbols,
    ) {}

    public function method(): string
    {
        return 'textDocument/references';
    }

    public function isNotification(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    public function handle(array $params, Session $session): array
    {
        $context = CursorContext::resolve($params, $session, $this->params, $this->apiFacade);
        if (!$context instanceof CursorContext) {
            return [];
        }

        $symbol = $this->symbols->resolve($context);
        if ($symbol['isLocal']) {
            // The index does not tell which binding a name belongs to.
            return [];
        }

        $references = $this->apiFacade->findReferences($context->index, $symbol['namespace'], $symbol['name']);

        $result = [];
        foreach ($references as $location) {
            $result[] = $this->locations->fromLocation($location);
        }

        return $result;
    }
}
