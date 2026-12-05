<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application;

use Phel\Mcp\Application\ProjectIndexCache;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\CommandFacadeInterface;
use PHPUnit\Framework\TestCase;

use function clearstatcache;
use function file_put_contents;
use function filemtime;
use function glob;
use function is_dir;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;

final class ProjectIndexCacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-mcp-index-' . uniqid('', true);
        mkdir($this->directory);
        file_put_contents($this->directory . '/a.phel', '(ns a)');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function test_the_index_is_reused_while_no_phel_file_changes(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::once())->method('indexProject')->willReturn(new ProjectIndex([], []));
        $cache = new ProjectIndexCache($api, $this->command());

        $cache->get();
        $cache->get();
    }

    public function test_an_edited_added_or_removed_phel_file_rebuilds_the_index(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::exactly(4))->method('indexProject')->willReturn(new ProjectIndex([], []));
        $cache = new ProjectIndexCache($api, $this->command());

        $cache->get();
        // Same size, same mtime: only the content tells.
        $mtime = (int) filemtime($this->directory . '/a.phel');
        file_put_contents($this->directory . '/a.phel', '(ns z)');
        touch($this->directory . '/a.phel', $mtime);
        clearstatcache();
        $cache->get();
        file_put_contents($this->directory . '/b.phel', '(ns b)');
        $cache->get();
        unlink($this->directory . '/b.phel');
        $cache->get();
    }

    public function test_a_hash_taken_in_the_second_of_a_write_is_checked_again_later(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::exactly(2))->method('indexProject')->willReturn(new ProjectIndex([], []));
        $now = 1_700_000_000;
        $cache = new ProjectIndexCache($api, $this->command(), static function () use (&$now): int {
            return $now;
        });

        file_put_contents($this->directory . '/a.phel', '(ns a)');
        touch($this->directory . '/a.phel', $now);
        $cache->get();
        // A second same-size write in that second keeps the stat.
        file_put_contents($this->directory . '/a.phel', '(ns b)');
        touch($this->directory . '/a.phel', $now);
        clearstatcache();
        $now += 9;
        $cache->get();
    }

    public function test_an_edit_that_puts_back_size_and_mtime_is_caught_by_its_ctime(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::exactly(2))->method('indexProject')->willReturn(new ProjectIndex([], []));
        $ctime = 1_700_000_000;
        $cache = new ProjectIndexCache(
            $api,
            $this->command(),
            static fn(): int => 1_700_000_100,
            static function () use (&$ctime): array {
                return [1_700_000_000, 6, $ctime];
            },
        );

        $cache->get();
        // `cp -p` or `touch -r`: same size, old mtime, but the write moved ctime.
        file_put_contents($this->directory . '/a.phel', '(ns b)');
        $ctime = 1_700_000_050;
        $cache->get();
    }

    public function test_an_unchanged_stat_hashed_long_after_its_write_is_trusted(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::once())->method('indexProject')->willReturn(new ProjectIndex([], []));
        $cache = new ProjectIndexCache(
            $api,
            $this->command(),
            static fn(): int => 1_700_000_100,
            static fn(): array => [1_700_000_000, 6, 1_700_000_000],
        );

        $cache->get();
        $cache->get();
    }

    public function test_touching_a_file_without_changing_it_keeps_the_index(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::once())->method('indexProject')->willReturn(new ProjectIndex([], []));
        $cache = new ProjectIndexCache($api, $this->command());

        $cache->get();
        touch($this->directory . '/a.phel', time() + 10);
        $cache->get();
    }

    public function test_no_existing_directory_gives_an_empty_index_without_indexing(): void
    {
        $api = $this->createMock(ApiFacadeInterface::class);
        $api->expects(self::never())->method('indexProject');
        $command = $this->createStub(CommandFacadeInterface::class);
        $command->method('getSourceDirectories')->willReturn([$this->directory . '/missing']);
        $command->method('getTestDirectories')->willReturn([]);

        self::assertEquals(new ProjectIndex([], []), new ProjectIndexCache($api, $command)->get());
    }

    private function command(): CommandFacadeInterface
    {
        $command = $this->createStub(CommandFacadeInterface::class);
        $command->method('getSourceDirectories')->willReturn([$this->directory]);
        $command->method('getTestDirectories')->willReturn([]);

        return $command;
    }
}
