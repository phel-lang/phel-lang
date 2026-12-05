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
            try {
                $value = Printer::readable()->print($result->value);
            } catch (Throwable $throwable) {
                // A lazy value that throws while it is realized for printing
                // failed the evaluation, as it does at the REPL.
                return [
                    'success' => false,
                    'error' => $throwable->getMessage(),
                    'exceptionClass' => $throwable::class,
                    'phase' => 'print',
                    'output' => $result->output,
                ];
            }

            return ['success' => true, 'value' => $value, 'output' => $result->output];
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
}
