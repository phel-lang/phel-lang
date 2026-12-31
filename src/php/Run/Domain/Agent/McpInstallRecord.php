<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function is_string;

/**
 * What `agent-install --mcp` created to hold the `phel` entry, so an uninstall
 * removes those and nothing the user had before.
 *
 * @phpstan-type SerializedMcpInstallRecord array{createdFile: bool, createdContainer: bool, createdDirectory: bool, createdEntry: bool, emptyOriginal?: string}
 *
 * @internal
 */
final readonly class McpInstallRecord
{
    /**
     * @param bool        $createdEntry  false when a `phel` entry was there before the install
     * @param string|null $emptyOriginal the file as it was when it held nothing (`{ }`, blank lines),
     *                                   written back once the entry is gone
     */
    public function __construct(
        public bool $createdFile = false,
        public bool $createdContainer = false,
        public bool $createdDirectory = false,
        public bool $createdEntry = false,
        public ?string $emptyOriginal = null,
    ) {}

    /**
     * @param array<array-key, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $emptyOriginal = $raw['emptyOriginal'] ?? null;

        return new self(
            ($raw['createdFile'] ?? false) === true,
            ($raw['createdContainer'] ?? false) === true,
            ($raw['createdDirectory'] ?? false) === true,
            ($raw['createdEntry'] ?? false) === true,
            is_string($emptyOriginal) ? $emptyOriginal : null,
        );
    }

    /**
     * @return SerializedMcpInstallRecord
     */
    public function toArray(): array
    {
        $array = [
            'createdFile' => $this->createdFile,
            'createdContainer' => $this->createdContainer,
            'createdDirectory' => $this->createdDirectory,
            'createdEntry' => $this->createdEntry,
        ];

        if ($this->emptyOriginal !== null) {
            $array['emptyOriginal'] = $this->emptyOriginal;
        }

        return $array;
    }
}
