<?php

declare(strict_types=1);

namespace PhelTest\Unit;

use PHPUnit\Framework\TestCase;

final class WindowsProbeTest extends TestCase
{
    public function test_probe_symlinked_project_dir(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('probe');
        }

        $real = sys_get_temp_dir() . '/phel-probe-' . bin2hex(random_bytes(4));
        $link = $real . '-link';
        mkdir($real . '/tools', 0755, true);
        touch($real . '/tools/phel.phar');
        $made = symlink($real, $link);

        $facts = [
            'tmp' => sys_get_temp_dir(),
            'made' => $made,
            'is_link' => is_link($link),
            'readlink' => @readlink($link),
            'realpath(link)' => realpath($link),
            'realpath(real)' => realpath($real),
            'realpath(real/tools)' => realpath($real . '/tools'),
            'realpath(link/tools)' => realpath($link . '/tools'),
        ];

        @rmdir($link);
        @unlink($real . '/tools/phel.phar');
        @rmdir($real . '/tools');
        @rmdir($real);

        self::assertSame([], $facts);
    }
}
