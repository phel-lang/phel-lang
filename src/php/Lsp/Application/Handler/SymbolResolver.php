<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Shared\Api\Definition;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Facade\ApiFacadeInterface;

use function array_find;

/**
 * What the word under the cursor stands for. `Definition`, `Hover`, `References`
 * and `Rename` ask here, so all of them mean the same thing.
 *
 * @phpstan-import-type SymbolInFile from ApiFacadeInterface
 *
 * @internal
 */
final readonly class SymbolResolver
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
    ) {}

    /**
     * @return SymbolInFile
     */
    public function resolve(CursorContext $context): array
    {
        [$line, $col] = $context->document->oneBasedLineCol($context->position);

        return $this->apiFacade->symbolAt(
            $context->document->text,
            $context->document->uri,
            $line,
            $col,
            $context->word,
            $context->index,
        );
    }

    /**
     * Any definition with that name, for one that the file cannot use yet: its
     * namespace is not required. Only to look at, since it can be the wrong one.
     */
    public function guess(string $name, ProjectIndex $index): ?Definition
    {
        return array_find($index->definitions, static fn(Definition $definition): bool => $definition->name === $name);
    }
}
