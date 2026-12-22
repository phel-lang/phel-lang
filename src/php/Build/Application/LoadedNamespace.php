<?php

declare(strict_types=1);

namespace Phel\Build\Application;

/**
 * @internal
 */
final class LoadedNamespace
{
    /** Key of the primary file, null when what is loaded has no source to name it by. */
    public ?string $key = null;

    /** False until the primary file has loaded what it requires. */
    public bool $hasKey = false;

    public bool $isLoading = true;

    /** @var array<string, string> the parts loaded so far, by path, with the hash of each */
    public array $parts = [];

    /** @var array<string, string> what its files use without requiring it, with the key of each */
    public array $uses = [];

    /** @var array<string, mixed>|null what the files defined, kept at a prompt */
    public ?array $definitions = null;

    /**
     * @param list<string> $requires
     */
    public function __construct(
        public readonly string $hash,
        public readonly array $requires,
    ) {}
}
