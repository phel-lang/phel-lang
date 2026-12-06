<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

use function sprintf;

use const PHP_OS_FAMILY;

final class WindowsLinkProbeTest extends TestCase
{
    use RemoveDirTrait;

    #[DoesNotPerformAssertions]
    public function test_probe_link_answers_on_windows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('probe for the Windows job only');
        }

        $root = sys_get_temp_dir() . '/phel-link-probe-' . bin2hex(random_bytes(6));
        mkdir($root . '/dir', 0o755, true);
        file_put_contents($root . '/live.txt', 'x');
        touch($root . '/gone.txt');
        symlink($root . '/gone.txt', $root . '/dangling');
        unlink($root . '/gone.txt');
        symlink($root . '/live.txt', $root . '/file-link');
        symlink($root . '/dir', $root . '/dir-link');
        exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $root . '/junction')) . ' ' . escapeshellarg(str_replace('/', '\\', $root . '/dir')));

        foreach (['dangling', 'file-link', 'dir-link', 'junction'] as $name) {
            $path = $root . '/' . $name;
            clearstatcache(true, $path);
            $stat = @stat($path);
            $lstat = @lstat($path);
            fwrite(STDERR, sprintf(
                "PHEL-LINK-PROBE %s is_link=%s file_exists=%s is_file=%s is_dir=%s realpath=%s readlink=%s stat=%s lstat=%s\n",
                $name,
                var_export(is_link($path), true),
                var_export(file_exists($path), true),
                var_export(is_file($path), true),
                var_export(is_dir($path), true),
                var_export(realpath($path), true),
                var_export(@readlink($path), true),
                $stat === false ? 'false' : sprintf('%o', $stat['mode']),
                $lstat === false ? 'false' : sprintf('%o', $lstat['mode']),
            ));
        }

        $this->removeDir($root);
    }
}
