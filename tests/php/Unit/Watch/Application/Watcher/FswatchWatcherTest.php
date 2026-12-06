<?php

declare(strict_types=1);

namespace PhelTest\Unit\Watch\Application\Watcher;

use Phel\Watch\Application\Watcher\FswatchWatcher;
use Phel\Watch\Domain\FileSystemScannerInterface;
use PHPUnit\Framework\TestCase;

final class FswatchWatcherTest extends TestCase
{
    public function test_name_is_fswatch(): void
    {
        $watcher = new FswatchWatcher($this->scanner());

        self::assertSame('fswatch', $watcher->name());
        self::assertSame(FswatchWatcher::NAME, $watcher->name());
    }

    public function test_is_available_is_false_for_missing_binary(): void
    {
        self::assertFalse(FswatchWatcher::isAvailable('definitely-not-a-real-binary-xyz'));
    }

    public function test_is_available_is_true_for_a_binary_on_path(): void
    {
        // `sh` is on PATH on any POSIX system and `cmd` on any Windows one; this
        // proves the PATH-probing branch returns true, not only the missing one.
        self::assertTrue(FswatchWatcher::isAvailable(PHP_OS_FAMILY === 'Windows' ? 'cmd' : 'sh'));
    }

    private function scanner(): FileSystemScannerInterface
    {
        return new class() implements FileSystemScannerInterface {
            public function snapshot(array $paths): array
            {
                return [];
            }
        };
    }
}
