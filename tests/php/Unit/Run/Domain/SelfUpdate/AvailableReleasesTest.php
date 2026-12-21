<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\SelfUpdate;

use Phel\Run\Domain\SelfUpdate\AvailableReleases;
use Phel\Run\Domain\SelfUpdate\Release;
use PHPUnit\Framework\TestCase;

use function array_map;

final class AvailableReleasesTest extends TestCase
{
    public function test_the_newest_is_picked_by_version_not_by_order(): void
    {
        $releases = $this->releases('v1.9.4', 'v2.0.0', 'v1.10.0', 'v0.54.0');

        self::assertSame('v2.0.0', $releases->newest()?->version);
        self::assertSame('v1.10.0', $releases->newestInMajorOf('v1.2.0')?->version);
        self::assertSame('v0.54.0', $releases->newestInMajorOf('v0.9.0')?->version);
        self::assertNull($releases->newestInMajorOf('v3.0.0'));
    }

    public function test_without_releases_there_is_no_newest(): void
    {
        self::assertNull(new AvailableReleases([])->newest());
    }

    public function test_a_release_is_newer_than_its_own_candidates(): void
    {
        $release = new Release('v1.1.0', '', '');

        self::assertTrue($release->isNewerThan('v1.1.0-rc2'));
        self::assertFalse($release->isNewerThan('v1.1.0'));
        self::assertFalse($release->isNewerThan('v1.2.0-rc1'));
    }

    private function releases(string ...$versions): AvailableReleases
    {
        return new AvailableReleases(array_map(
            static fn(string $version): Release => new Release($version, '', ''),
            array_values($versions),
        ));
    }
}
