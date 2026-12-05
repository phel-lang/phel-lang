<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function count;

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
        return array_any([$this->command, ...$this->args], $this->isAbsolute(...));
    }

    /**
     * The entry with its relative paths (every argument but the last, `mcp`)
     * put under $root, a variable the tool expands, such as `${workspaceFolder}`,
     * then `--project-dir $root`, so the server and its children work in the
     * project whatever folder the tool starts them in.
     */
    public function rootedAt(string $root): self
    {
        $args = $this->args;
        foreach (array_keys($args) as $i) {
            if ($i < count($args) - 1 && !$this->isAbsolute($args[$i])) {
                $args[$i] = $root . '/' . $args[$i];
            }
        }

        return new self($this->command, [...$args, '--project-dir', $root]);
    }

    /**
     * The command line as a person would type it, for messages.
     */
    public function commandLine(): string
    {
        return implode(' ', [$this->command, ...$this->args]);
    }

    private function isAbsolute(string $path): bool
    {
        return preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) === 1;
    }
}
