<?php

declare(strict_types=1);

namespace Phel\Run\Domain\SelfUpdate;

use function array_filter;
use function array_values;

/**
 * @internal
 */
final readonly class AvailableReleases
{
    /**
     * @param list<Release> $releases stable ones, in any order
     */
    public function __construct(private array $releases) {}

    /**
     * By version, not by date: a patch for an older major can be the most
     * recent release.
     */
    public function newest(): ?Release
    {
        $newest = null;
        foreach ($this->releases as $release) {
            if (!$newest instanceof Release || $release->isNewerThan($newest->version)) {
                $newest = $release;
            }
        }

        return $newest;
    }

    public function newestInMajorOf(string $version): ?Release
    {
        return new self(array_values(array_filter(
            $this->releases,
            static fn(Release $release): bool => $release->sharesMajorWith($version),
        )))->newest();
    }
}
