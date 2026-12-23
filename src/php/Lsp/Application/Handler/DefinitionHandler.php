<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\LocationConverter;
use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\Facade\ApiFacadeInterface;

/**
 * @internal
 */
final readonly class DefinitionHandler implements HandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private LocationConverter $locations,
        private ParamsExtractor $params,
        private SymbolResolver $symbols,
    ) {}

    public function method(): string
    {
        return 'textDocument/definition';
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
        $context = CursorContext::resolve($params, $session, $this->params, $this->apiFacade, requireIndex: false);
        if (!$context instanceof CursorContext) {
            return null;
        }

        $local = $this->resolveLocal($context);
        if ($local instanceof Location) {
            return $this->locations->fromLocation($local);
        }

        $symbol = $this->symbols->resolve($context);
        if ($symbol['isLocal']) {
            return null;
        }

        if ($symbol['function'] instanceof PhelFunction) {
            $library = $this->apiFacade->libraryLocation($symbol['function']);

            return $library instanceof Location ? $this->locations->fromLocation($library) : null;
        }

        $definition = $symbol['definition'] ?? $this->symbols->guess($context->word, $context->index);
        if ($definition instanceof Definition) {
            return $this->locations->fromDefinition($definition);
        }

        $namespace = $context->index->namespaceLocation($context->word);
        if (!$namespace instanceof Location) {
            return null;
        }

        return $this->locations->fromLocation($namespace);
    }

    private function resolveLocal(CursorContext $context): ?Location
    {
        [$line, $col] = $context->document->oneBasedLineCol($context->position);

        return $this->apiFacade->resolveLocalBinding(
            $context->document->text,
            $context->document->uri,
            $line,
            $col,
            $context->word,
        );
    }
}
