<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Shared\Api\Diagnostic;
use Phel\Shared\Facade\ApiFacadeInterface;

use function array_map;
use function file_get_contents;
use function is_file;
use function realpath;
use function sprintf;

/**
 * Semantic analysis in process, through the same `analyzeDaemonSource` call
 * `api-daemon` answers `analyzeSource` with. Diagnostics are the answer: an
 * error diagnostic is not a failed call.
 *
 * @internal
 */
final readonly class AnalyzeTool implements ToolInterface
{
    public const string NAME = 'analyze';

    public function __construct(
        private ApiFacadeInterface $apiFacade,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Analyze Phel source',
            'description' => 'Run semantic analysis without evaluating definitions and return the diagnostics (unresolved symbols, '
                . 'arity errors, ...): code, severity, message, uri, 1-based startLine/startCol/endLine/endCol, errorCode, '
                . "suggestions and fix. Pass source and uri for unsaved text, or path for a file on disk. The file's "
                . 'dependencies are loaded, so project code runs while they load.',
            'inputSchema' => ToolSchema::object([
                'source' => ToolSchema::string('Phel source text to analyze. Requires uri.'),
                'uri' => ToolSchema::string('Path or URI the source belongs to; diagnostics report it, and it locates the namespace.'),
                'path' => ToolSchema::string('A .phel file to analyze instead of source, relative to the project directory.'),
            ]),
            'annotations' => ToolSchema::annotations('Analyze Phel source', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        [$source, $uri] = $this->input($arguments);

        $diagnostics = $this->apiFacade->analyzeDaemonSource($source, $uri);

        return ToolResult::success([
            'diagnostics' => array_map(static fn(Diagnostic $d): array => $d->toArray(), $diagnostics),
        ]);
    }

    /**
     * @return array{string, string}
     */
    private function input(ToolArguments $arguments): array
    {
        $path = $arguments->optionalString('path');
        if ($path !== null) {
            if ($arguments->has('source') || $arguments->has('uri')) {
                throw new InvalidToolArgumentException('Pass either "path" or "source" with "uri", not both.');
            }

            $file = realpath($path);
            $source = $file !== false && is_file($file) ? @file_get_contents($file) : false;
            if ($file === false || $source === false) {
                throw new InvalidToolArgumentException(sprintf('Cannot read "%s".', $path));
            }

            return [$source, $file];
        }

        if (!$arguments->has('source')) {
            throw new InvalidToolArgumentException('Pass "source" with "uri", or "path".');
        }

        return [$arguments->requiredString('source'), $arguments->requiredString('uri')];
    }
}
