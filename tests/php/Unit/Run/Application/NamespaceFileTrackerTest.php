<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application;

use Phel\Run\Application\NamespaceFileTracker;
use Phel\Shared\PathContainment;
use PHPUnit\Framework\TestCase;

final class NamespaceFileTrackerTest extends TestCase
{
    protected function tearDown(): void
    {
        NamespaceFileTracker::reset();
    }

    public function test_retaining_a_posix_directory_drops_a_file_whose_name_holds_a_backslash(): void
    {
        $tracker = new NamespaceFileTracker();
        $tracker->markLoaded('/p/src/phel/core.phel');
        $tracker->markLoaded('/p/src\\x/lib.phel');

        NamespaceFileTracker::retainDirectory('/p/src', new PathContainment(windows: false));

        self::assertTrue($tracker->isLoaded('/p/src/phel/core.phel'));
        self::assertFalse($tracker->isLoaded('/p/src\\x/lib.phel'));
    }

    public function test_retaining_a_windows_directory_keeps_its_files_and_drops_a_sibling_sharing_its_prefix(): void
    {
        $tracker = new NamespaceFileTracker();
        $tracker->markLoaded('C:\\phel\\src\\phel\\core.phel');
        $tracker->markLoaded('C:\\phel\\src-extra\\lib.phel');
        $tracker->markLoaded('C:\\app\\src\\main.phel');

        NamespaceFileTracker::retainDirectory('C:\\phel\\src', new PathContainment(windows: true));

        self::assertTrue($tracker->isLoaded('C:\\phel\\src\\phel\\core.phel'));
        self::assertFalse($tracker->isLoaded('C:\\phel\\src-extra\\lib.phel'));
        self::assertFalse($tracker->isLoaded('C:\\app\\src\\main.phel'));
    }
}
