<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Bench;

use Phel\Run\Application\Bench\ChildProcess;
use Phel\Run\Application\Bench\TemporaryWorktree;
use Phel\Shared\PathContainment;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function mkdir;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

final class TemporaryWorktreeTest extends TestCase
{
    use RemoveDirTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phel-worktree-' . uniqid();
        mkdir($this->root . '/tree/src', 0o755, true);
        touch($this->root . '/tree/src/main.phel');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_a_windows_path_in_the_repository_has_a_counterpart_and_a_sibling_sharing_its_prefix_has_none(): void
    {
        $worktree = $this->worktreeOf('C:\\repo', new PathContainment(windows: true));

        self::assertSame($this->root . '/tree/src/main.phel', $worktree->counterpartOf('C:\\repo\\src\\main.phel'));
        self::assertSame($this->root . '/tree', $worktree->counterpartOf('C:\\repo'));
        self::assertNull($worktree->counterpartOf('C:\\repo-other\\src\\main.phel'));
    }

    public function test_a_posix_file_name_with_a_backslash_maps_to_itself_not_to_a_nested_path(): void
    {
        mkdir($this->root . '/tree/bench');
        touch($this->root . '/tree/bench/case.phel');
        touch($this->root . '/tree/bench\\case.phel');
        $worktree = $this->worktreeOf('/repo', new PathContainment(windows: false));

        self::assertSame($this->root . '/tree/bench\\case.phel', $worktree->counterpartOf('/repo/bench\\case.phel'));
        self::assertSame($this->root . '/tree/bench/case.phel', $worktree->counterpartOf('/repo/bench/case.phel'));
    }

    private function worktreeOf(string $repositoryRoot, PathContainment $paths): TemporaryWorktree
    {
        $class = new ReflectionClass(TemporaryWorktree::class);
        $worktree = $class->newInstanceWithoutConstructor();
        $class->getConstructor()?->invoke($worktree, new ChildProcess(), $repositoryRoot, $this->root, 'abc123', $paths);

        return $worktree;
    }
}
