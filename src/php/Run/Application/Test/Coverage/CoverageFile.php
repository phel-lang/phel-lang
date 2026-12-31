<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test\Coverage;

use function count;
use function ksort;

/**
 * Per-`.phel`-file coverage: which source lines are coverable (have compiled
 * output) and which of those executed during the test run.
 *
 * @internal
 */
final readonly class CoverageFile
{
    /**
     * @param array<int, bool> $coverable phelLine => covered?
     */
    public function __construct(
        public string $filename,
        private array $coverable,
    ) {}

    public function coverableCount(): int
    {
        return count($this->coverable);
    }

    public function coveredCount(): int
    {
        $covered = 0;
        foreach ($this->coverable as $isCovered) {
            if ($isCovered) {
                ++$covered;
            }
        }

        return $covered;
    }

    public function percentage(): float
    {
        $coverable = $this->coverableCount();
        if ($coverable === 0) {
            return 100.0;
        }

        return (float) $this->coveredCount() / (float) $coverable * 100.0;
    }

    /**
     * @return array<int, bool>
     */
    public function lineHits(): array
    {
        $lines = $this->coverable;
        ksort($lines);

        return $lines;
    }
}
