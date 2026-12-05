<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application\Tool;

use Phel\Mcp\Application\Tool\AnalyzeTool;
use Phel\Mcp\Application\Tool\DocTool;
use Phel\Mcp\Application\Tool\EvalTool;
use Phel\Mcp\Application\Tool\WorkerClient;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function file_put_contents;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * `analyze` and `doc` load project code, so they run in a `_mcp-worker`
 * child like `eval` does.
 */
final class WorkerToolsTest extends TestCase
{
    public function test_analyze_sends_the_source_to_a_worker_and_returns_its_diagnostics(): void
    {
        $request = [];
        $runner = new FakePhelProcessRunner(static function (array $arguments) use (&$request): ProcessOutcome {
            $request = json_decode((string) file_get_contents($arguments[1]), true, 512, JSON_THROW_ON_ERROR);
            file_put_contents($arguments[2], '{"diagnostics":[{"code":"PHEL001","startLine":2}]}');

            return new ProcessOutcome(0, 'stdout written by project code', '');
        });

        $result = new AnalyzeTool(new WorkerClient($runner, '_worker'))
            ->call(new ToolArguments(['source' => '(ns t)', 'uri' => 't.phel']), CancellationToken::none());

        self::assertSame('analyze', $request['task']);
        self::assertSame(['source' => '(ns t)', 'uri' => 't.phel'], $request['arguments']);
        self::assertFalse($result->isError);
        self::assertSame(['diagnostics' => [['code' => 'PHEL001', 'startLine' => 2]]], $result->payload);
    }

    public function test_a_worker_that_died_is_a_tool_error_not_a_dead_server(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(7, '', ''));

        $result = new AnalyzeTool(new WorkerClient($runner, '_worker'))
            ->call(new ToolArguments(['source' => '(ns t)', 'uri' => 't.phel']), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame(7, $result->payload['exitCode']);
    }

    public function test_a_task_that_threw_in_the_worker_is_a_tool_error(): void
    {
        $runner = new FakePhelProcessRunner(static function (array $arguments): ProcessOutcome {
            file_put_contents($arguments[2], '{"success":false,"error":"boom"}');

            return new ProcessOutcome(0, '', '');
        });

        $result = new DocTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['search' => 'map']), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame(['error' => 'boom'], $result->payload);
    }

    public function test_doc_passes_the_search_and_namespaces_to_a_worker(): void
    {
        $request = [];
        $runner = new FakePhelProcessRunner(static function (array $arguments) use (&$request): ProcessOutcome {
            $request = json_decode((string) file_get_contents($arguments[1]), true, 512, JSON_THROW_ON_ERROR);
            file_put_contents($arguments[2], '{"matches":[]}');

            return new ProcessOutcome(0, '', '');
        });

        $result = new DocTool(new WorkerClient($runner, '_worker'))
            ->call(new ToolArguments(['search' => 'join', 'namespaces' => ['phel.string']]), CancellationToken::none());

        self::assertSame(['task' => 'doc', 'arguments' => ['search' => 'join', 'namespaces' => ['phel.string']], 'timeLimitSeconds' => 125, 'memoryLimit' => '1G'], $request);
        self::assertSame(['matches' => []], $result->payload);
    }

    public function test_a_timed_out_eval_keeps_what_it_printed(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(-1, "hi\n", '', timedOut: true));

        $result = new EvalTool(new WorkerClient($runner, '_worker'))
            ->call(new ToolArguments(['code' => '(println "hi") (loop [] (recur))', 'timeoutSeconds' => 2]), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertTrue($result->payload['timedOut']);
        self::assertSame('hi', $result->payload['output']);
    }
}
