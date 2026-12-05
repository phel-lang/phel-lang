<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Tool;

use Closure;

/**
 * Asks whether the client cancelled the request a tool is working on
 * (`notifications/cancelled`). Child process tools poll it while they wait.
 *
 * @internal
 */
final readonly class CancellationToken
{
    /**
     * @param Closure():bool $probe
     */
    private function __construct(
        private Closure $probe,
    ) {}

    /**
     * @param Closure():bool $probe
     */
    public static function from(Closure $probe): self
    {
        return new self($probe);
    }

    public static function none(): self
    {
        return new self(static fn(): bool => false);
    }

    public function isCancelled(): bool
    {
        return ($this->probe)();
    }
}
