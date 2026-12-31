<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\ListLimit;
use Phel\Mcp\Application\ProjectIndexCache;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Shared\Api\Completion;
use Phel\Shared\Facade\ApiFacadeInterface;

use function array_map;

use const PHP_INT_MAX;

/**
 * Completion at a point: locals, project definitions and `phel.core`.
 *
 * @internal
 */
final readonly class CompleteTool implements ToolInterface
{
    public const string NAME = 'complete';

    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private ProjectIndexCache $index,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Complete Phel code',
            'description' => 'List completions for the symbol prefix at a position in Phel source: local bindings, project '
                . 'definitions and phel.core. Each completion has label, kind, detail and documentation.',
            'inputSchema' => ToolSchema::object([
                'source' => ToolSchema::string('The Phel source text.'),
                'line' => ToolSchema::integer('1-based line of the cursor.', 1),
                'col' => ToolSchema::integer('1-based column of the cursor, just after the prefix to complete.', 1),
            ], ['source', 'line', 'col']),
            'annotations' => ToolSchema::annotations('Complete Phel code', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $completions = $this->apiFacade->completeAtPoint(
            $arguments->requiredString('source'),
            $arguments->requiredInt('line', 1, PHP_INT_MAX),
            $arguments->requiredInt('col', 1, PHP_INT_MAX),
            $this->index->get(),
        );

        return ToolResult::success(ListLimit::payload(
            'completions',
            array_map(static fn(Completion $completion): array => $completion->toArray(), $completions),
            ListLimit::COMPLETIONS,
        ));
    }
}
