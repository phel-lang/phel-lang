<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application\Tool;

use Phel\Mcp\Application\Tool\EvalTool;
use Phel\Mcp\Application\Tool\WorkerClient;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function file_put_contents;
use function is_file;
use function json_decode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

final class EvalToolTest extends TestCase
{
    public function test_it_passes_the_code_through_a_file_and_returns_the_worker_result(): void
    {
        $request = [];
        $runner = new FakePhelProcessRunner(static function (array $arguments) use (&$request): ProcessOutcome {
            $request = json_decode((string) file_get_contents($arguments[1]), true, 512, JSON_THROW_ON_ERROR);
            file_put_contents($arguments[2], '{"success":true,"value":"3","output":"hi\n"}');

            return new ProcessOutcome(0, '', '');
        });

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => '(+ 1 2)']), CancellationToken::none());

        self::assertSame(['task' => 'eval', 'arguments' => ['code' => '(+ 1 2)'], 'timeLimitSeconds' => 35, 'memoryLimit' => '1G'], $request);
        self::assertSame('_worker', $runner->calls[0]['arguments'][0]);
        self::assertSame(30, $runner->calls[0]['timeout']);
        self::assertFalse($result->isError);
        self::assertSame(['value' => '3', 'output' => "hi\n", 'stderr' => ''], $result->payload);
        self::assertFileDoesNotExist($runner->calls[0]['arguments'][1]);
        self::assertFileDoesNotExist($runner->calls[0]['arguments'][2]);
    }

    public function test_a_failed_evaluation_is_a_tool_error_with_the_error_fields(): void
    {
        $runner = new FakePhelProcessRunner(static function (array $arguments): ProcessOutcome {
            file_put_contents($arguments[2], '{"success":false,"error":"Cannot resolve symbol","errorCode":"PHEL001","output":""}');

            return new ProcessOutcome(0, '', '');
        });

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => '(g 1)']), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame('PHEL001', $result->payload['errorCode']);
    }

    public function test_output_the_worker_could_not_capture_counts_as_output(): void
    {
        $runner = new FakePhelProcessRunner(static function (array $arguments): ProcessOutcome {
            file_put_contents($arguments[2], '{"success":true,"value":"nil","output":"b"}');

            return new ProcessOutcome(0, 'a', '');
        });

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => 'x']), CancellationToken::none());

        self::assertSame('ab', $result->payload['output']);
    }

    public function test_long_output_is_cut(): void
    {
        $runner = new FakePhelProcessRunner(static function (array $arguments): ProcessOutcome {
            file_put_contents($arguments[2], '{"success":true,"value":"nil","output":"' . str_repeat('x', 70_000) . '"}');

            return new ProcessOutcome(0, '', '');
        });

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => 'x']), CancellationToken::none());

        self::assertStringEndsWith("\n[4464 bytes cut]", (string) $result->payload['output']);
    }

    public function test_a_timeout_is_a_tool_error_naming_it(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(-1, '', '', timedOut: true));

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => '(loop [] (recur))', 'timeoutSeconds' => 2]), CancellationToken::none());

        self::assertSame(2, $runner->calls[0]['timeout']);
        self::assertTrue($result->isError);
        self::assertTrue($result->payload['timedOut']);
        self::assertSame('Evaluation timed out after 2 seconds; the child process was stopped.', $result->payload['error']);
    }

    public function test_a_child_that_ends_without_a_result_is_a_tool_error_with_its_log(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(3, 'partial', 'Fatal error'));

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => '(php/exit 3)']), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame(3, $result->payload['exitCode']);
        self::assertSame('Fatal error', $result->payload['log']);
    }

    public function test_empty_code_is_a_tool_error_without_a_child(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '', ''));

        $result = new EvalTool(new WorkerClient($runner, '_worker'))->call(new ToolArguments(['code' => '  ']), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame([], $runner->calls);
    }

    public function test_a_timeout_above_the_maximum_is_refused(): void
    {
        $this->expectException(InvalidToolArgumentException::class);
        $this->expectExceptionMessage('Argument "timeoutSeconds" must be between 1 and 300, got 301.');

        new EvalTool(new WorkerClient(new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '', '')), '_worker'))
            ->call(new ToolArguments(['code' => '1', 'timeoutSeconds' => 301]), CancellationToken::none());
    }

    public function test_the_definition_is_not_read_only(): void
    {
        $definition = new EvalTool(new WorkerClient(new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '', '')), '_worker'))->definition();

        self::assertFalse($definition['annotations']['readOnlyHint']);
        self::assertSame(['code'], $definition['inputSchema']['required']);
        self::assertFalse(is_file('_worker'));
    }
}
