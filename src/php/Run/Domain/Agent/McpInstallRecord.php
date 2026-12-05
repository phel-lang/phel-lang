<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * What `agent-install --mcp` created to hold the `phel` entry, so an uninstall
 * removes those and nothing the user had before.
 *
 * @internal
 */
final readonly class McpInstallRecord
{
    public function __construct(
        public bool $createdFile = false,
        public bool $createdContainer = false,
        public bool $createdDirectory = false,
    ) {}

    /**
     * @param array<array-key, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            ($raw['createdFile'] ?? false) === true,
            ($raw['createdContainer'] ?? false) === true,
            ($raw['createdDirectory'] ?? false) === true,
        );
    }

    /**
     * @return array{createdFile: bool, createdContainer: bool, createdDirectory: bool}
     */
    public function toArray(): array
    {
        return [
            'createdFile' => $this->createdFile,
            'createdContainer' => $this->createdContainer,
            'createdDirectory' => $this->createdDirectory,
        ];
    }
}
