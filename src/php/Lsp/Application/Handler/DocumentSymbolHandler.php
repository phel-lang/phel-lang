<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\SymbolInformationBuilder;
use Phel\Lsp\Application\Document\Document;
use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Shared\Facade\ApiFacadeInterface;

/**
 * Lists all top-level definitions in the open document. Uses the project
 * index when available; otherwise runs a single-file indexing pass so the
 * response still matches the current buffer contents.
 *
 * @internal
 */
final readonly class DocumentSymbolHandler implements HandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private SymbolInformationBuilder $symbolBuilder,
        private ParamsExtractor $params,
    ) {}

    public function method(): string
    {
        return 'textDocument/documentSymbol';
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
        $uri = $this->params->uri($params);
        if ($uri === '') {
            return [];
        }

        $document = $session->documents()->get($uri);
        if (!$document instanceof Document) {
            return [];
        }

        $symbols = [];
        foreach ($this->apiFacade->extractDefinitions($document->text, $document->uri) as $definition) {
            // The outline shows what is written: `Point`, and not `->Point` as well.
            if ($definition->derivedFrom === '') {
                $symbols[] = $this->symbolBuilder->fromDefinition($definition);
            }
        }

        return $symbols;
    }
}
