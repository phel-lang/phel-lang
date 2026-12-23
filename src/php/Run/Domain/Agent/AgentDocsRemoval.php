<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * What an uninstall does to the docs in `.agents/`, by relative path. A dry run
 * shows the same plan and removes nothing.
 *
 * @internal
 */
final readonly class AgentDocsRemoval
{
    /**
     * @param bool         $isKnown false when nothing says that an install wrote to this `.agents/`
     * @param list<string> $removed as the install wrote them
     * @param list<string> $kept    changed since the install
     * @param int          $others  how many files are there that no install recorded
     */
    public function __construct(
        public bool $isKnown,
        public array $removed = [],
        public array $kept = [],
        public int $others = 0,
    ) {}
}
