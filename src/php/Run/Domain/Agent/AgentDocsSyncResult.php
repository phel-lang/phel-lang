<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * What one `.agents/` sync did, by relative path. Also describes a `--dry-run`,
 * where the same plan is computed and nothing is written.
 *
 * @internal
 */
final readonly class AgentDocsSyncResult
{
    /**
     * @param list<string>          $created   absent locally, now written
     * @param list<string>          $updated   ours and stale, now refreshed
     * @param list<string>          $unchanged already byte-identical to what we ship
     * @param list<string>          $skipped   edited locally since we installed it, or a link; left alone
     * @param array<string, string> $backedUp  edited locally, overwritten under `--force`; the backup by path
     */
    public function __construct(
        public array $created = [],
        public array $updated = [],
        public array $unchanged = [],
        public array $skipped = [],
        public array $backedUp = [],
    ) {}
}
