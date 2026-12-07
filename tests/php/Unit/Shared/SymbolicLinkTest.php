<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\SymbolicLink;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_put_contents;
use function is_link;
use function mkdir;
use function random_bytes;
use function symlink;
use function sys_get_temp_dir;
use function touch;
use function unlink;

final class SymbolicLinkTest extends TestCase
{
    use RemoveDirTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phel-symbolic-link-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/target', 0o755, true);
        file_put_contents($this->root . '/target/keep.txt', 'keep');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_a_link_to_a_file_is_removed_and_the_file_kept(): void
    {
        symlink($this->root . '/target/keep.txt', $this->root . '/link');

        self::assertTrue(SymbolicLink::remove($this->root . '/link'));

        self::assertFalse(is_link($this->root . '/link'));
        self::assertFileExists($this->root . '/target/keep.txt');
    }

    public function test_a_link_to_a_directory_is_removed_and_the_directory_kept(): void
    {
        symlink($this->root . '/target', $this->root . '/link');

        self::assertTrue(SymbolicLink::remove($this->root . '/link'));

        self::assertFalse(is_link($this->root . '/link'));
        self::assertFileExists($this->root . '/target/keep.txt');
    }

    public function test_a_link_to_a_missing_file_is_removed(): void
    {
        touch($this->root . '/gone.txt');
        symlink($this->root . '/gone.txt', $this->root . '/link');
        unlink($this->root . '/gone.txt');

        self::assertTrue(SymbolicLink::remove($this->root . '/link'));

        self::assertFalse(is_link($this->root . '/link'));
    }

    public function test_a_regular_file_is_refused_and_left_alone(): void
    {
        self::assertFalse(SymbolicLink::remove($this->root . '/target/keep.txt'));

        self::assertFileExists($this->root . '/target/keep.txt');
    }

    public function test_a_directory_is_refused_and_left_alone(): void
    {
        self::assertFalse(SymbolicLink::remove($this->root . '/target'));

        self::assertFileExists($this->root . '/target/keep.txt');
    }

    public function test_a_missing_path_is_refused(): void
    {
        self::assertFalse(SymbolicLink::remove($this->root . '/absent'));
    }
}
