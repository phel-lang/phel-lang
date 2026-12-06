<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application;

use Phel\Run\Application\NamespaceFileTracker;
use PHPUnit\Framework\TestCase;

final class NamespaceFileTrackerTest extends TestCase
{
    protected function tearDown(): void
    {
        NamespaceFileTracker::reset();
    }

    public function test_retaining_a_windows_directory_keeps_its_files_and_drops_a_sibling_sharing_its_prefix(): void
    {
        $tracker = new NamespaceFileTracker();
        $tracker->markLoaded('C:\\phel\\src\\phel\\core.phel');
        $tracker->markLoaded('C:\\phel\\src-extra\\lib.phel');
        $tracker->markLoaded('C:\\app\\src\\main.phel');

        NamespaceFileTracker::retainDirectory('C:\\phel\\src');

        self::assertTrue($tracker->isLoaded('C:\\phel\\src\\phel\\core.phel'));
        self::assertFalse($tracker->isLoaded('C:\\phel\\src-extra\\lib.phel'));
        self::assertFalse($tracker->isLoaded('C:\\app\\src\\main.phel'));
    }
}
