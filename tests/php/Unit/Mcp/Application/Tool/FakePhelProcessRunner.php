<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application\Tool;

use Closure;
use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;

/**
 * Records each command line and answers with what `$respond` returns for it.
 */
final class FakePhelProcessRunner implements PhelProcessRunnerInterface
{
    /** @var list<array{arguments: list<string>, timeout: int}> */
    public array $calls = [];

    /**
     * @param Closure(list<string>): ProcessOutcome $respond
     */
    public function __construct(
        private readonly Closure $respond,
    ) {}

    public function run(array $arguments, int $timeoutSeconds, CancellationToken $cancellation): ProcessOutcome
    {
        $this->calls[] = ['arguments' => $arguments, 'timeout' => $timeoutSeconds];

        return ($this->respond)($arguments);
    }
}
