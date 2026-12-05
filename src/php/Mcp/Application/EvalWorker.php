<?php

declare(strict_types=1);

namespace Phel\Mcp\Application;

use Phel\Shared\CompileOptions;
use Phel\Shared\Eval\EvalError;
use Phel\Shared\Eval\EvalResult;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Printer\Printer;
use Throwable;

/**
 * The child side of the `eval` tool: loads the core namespaces, evaluates
 * the code once and describes the {@see EvalResult} as a JSON-ready array.
 *
 * @internal
 */
final readonly class EvalWorker
{
    public function __construct(
        private RunFacadeInterface $runFacade,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function evaluate(string $code): array
    {
        $this->runFacade->loadPhelNamespaces();
        $result = $this->runFacade->structuredEval($code, new CompileOptions()->setStartingLine(1));

        if ($result->success) {
            return ['success' => true, 'value' => $this->print($result->value), 'output' => $result->output];
        }

        $error = $result->error;
        if (!$error instanceof EvalError) {
            return [
                'success' => false,
                'error' => 'Incomplete input: a form is not closed before the end of the code.',
                'phase' => 'read',
                'output' => $result->output,
            ];
        }

        return [
            'success' => false,
            'error' => $error->message,
            'errorCode' => $error->errorCode,
            'exceptionClass' => $error->exceptionClass,
            'phase' => $error->phase,
            'file' => $error->file,
            'line' => $error->line,
            'column' => $this->oneBased($error->column),
            'endLine' => $error->endLine,
            'endColumn' => $this->oneBased($error->endColumn),
            'output' => $result->output,
        ];
    }

    /**
     * Source locations count columns from 0; every MCP tool reports 1-based positions.
     */
    private function oneBased(?int $column): ?int
    {
        return $column === null ? null : $column + 1;
    }

    private function print(mixed $value): string
    {
        try {
            return Printer::readable()->print($value);
        } catch (Throwable $throwable) {
            return '#<unprintable: ' . $throwable->getMessage() . '>';
        }
    }
}
