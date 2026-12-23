<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\Facade\ApiFacadeInterface;

use function implode;
use function sprintf;

/**
 * Resolves a symbol under the cursor and returns its signature + docstring
 * formatted as a Markdown hover tooltip.
 *
 * @internal
 */
final readonly class HoverHandler implements HandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private ParamsExtractor $params,
        private SymbolResolver $symbols,
    ) {}

    public function method(): string
    {
        return 'textDocument/hover';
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

        // PHP-interop symbols (methods, static members, global functions,
        // classes) resolve via reflection before the Phel symbol lookup.
        [$line, $col] = $context->document->oneBasedLineCol($context->position);
        $markdown = $this->apiFacade->phpInteropHoverAt($context->document->text, $line, $col)
            ?? $this->markdownFor($context);
        if ($markdown === null) {
            return null;
        }

        return [
            'contents' => [
                'kind' => 'markdown',
                'value' => $markdown,
            ],
        ];
    }

    private function markdownFor(CursorContext $context): ?string
    {
        $symbol = $this->symbols->resolve($context);
        if ($symbol['isLocal']) {
            return null;
        }

        if ($symbol['function'] instanceof PhelFunction) {
            return $this->renderPhelFunction($symbol['function']);
        }

        $definition = $symbol['definition'] ?? $this->symbols->guess($context->word, $context->index);

        return $definition instanceof Definition ? $this->renderDefinition($definition) : null;
    }

    private function renderDefinition(Definition $def): string
    {
        $lines = [];
        $fullName = $def->namespace !== '' ? $def->namespace . '/' . $def->name : $def->name;
        $lines[] = sprintf('**%s** _(%s)_', $fullName, $def->kind);

        if ($def->signature !== []) {
            $lines[] = '';
            $lines[] = '```phel';
            foreach ($def->signature as $arity) {
                $lines[] = sprintf('(%s %s)', $def->name, $arity);
            }

            $lines[] = '```';
        }

        if ($def->docstring !== '') {
            $lines[] = '';
            $lines[] = $def->docstring;
        }

        return implode("\n", $lines);
    }

    private function renderPhelFunction(PhelFunction $fn): string
    {
        $lines = [];
        $lines[] = sprintf('**%s** _(phel/%s)_', $fn->name, $fn->namespace);

        if ($fn->signatures !== []) {
            $lines[] = '';
            $lines[] = '```phel';
            foreach ($fn->signatures as $sig) {
                $lines[] = $sig;
            }

            $lines[] = '```';
        }

        if ($fn->doc !== '') {
            $lines[] = '';
            $lines[] = $fn->doc;
        }

        return implode("\n", $lines);
    }
}
