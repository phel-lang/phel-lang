<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * The `phel` server entry `agent-install --mcp` writes into a coding tool's
 * project config: how this project starts `phel mcp`.
 *
 * @internal
 */
final readonly class McpServerEntry
{
    public const string NAME = 'phel';

    /**
     * @param list<string> $args
     */
    public function __construct(
        public string $command,
        public array $args,
    ) {}

    public function equals(self $other): bool
    {
        return $this->command === $other->command && $this->args === $other->args;
    }

    /**
     * Whether the entry names an absolute path, which works on this machine
     * only and should not be committed for a team.
     */
    public function isMachineSpecific(): bool
    {
        return array_any([$this->command, ...$this->args], static fn($part): bool => preg_match('#^(/|[A-Za-z]:[\\\\/])#', $part) === 1);
    }

    /**
     * The command line as a person would type it, for messages.
     */
    public function commandLine(): string
    {
        return implode(' ', [$this->command, ...$this->args]);
    }
}
