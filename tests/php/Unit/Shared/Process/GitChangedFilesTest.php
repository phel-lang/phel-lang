<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Process;

use Phel\Shared\Process\GitChangedFiles;
use Phel\Shared\Process\GitUnavailableException;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function chdir;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function getcwd;
use function mkdir;
use function realpath;
use function sort;
use function sys_get_temp_dir;
use function uniqid;

final class GitChangedFilesTest extends TestCase
{
    use RemoveDirTrait;

    private string $repo;

    protected function setUp(): void
    {
        $this->repo = sys_get_temp_dir() . '/phel-git-changed-' . uniqid();
        mkdir($this->repo . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->repo);
    }

    public function test_a_directory_outside_git_is_rejected(): void
    {
        $this->expectException(GitUnavailableException::class);

        new GitChangedFiles()->changedFiles(null, $this->repo . '/src');
    }

    public function test_a_missing_directory_is_rejected_inside_another_checkout(): void
    {
        $cwd = (string) getcwd();
        chdir(dirname(__DIR__, 5));

        try {
            $this->expectException(GitUnavailableException::class);

            new GitChangedFiles()->changedFiles(null, $this->repo . '/missing');
        } finally {
            chdir($cwd);
        }
    }

    public function test_uncommitted_and_untracked_files_are_listed_from_a_subdirectory(): void
    {
        $this->initRepository();
        file_put_contents($this->repo . '/src/committed.phel', '(changed)');
        file_put_contents($this->repo . '/src/new.phel', '(new)');

        $files = new GitChangedFiles()->changedFiles(null, $this->repo . '/src');
        sort($files);

        self::assertSame([$this->root() . '/src/committed.phel', $this->root() . '/src/new.phel'], $files);
    }

    public function test_a_clean_tree_lists_the_changes_since_the_default_branch(): void
    {
        $this->initRepository();
        $this->git('checkout -q -b feature');
        file_put_contents($this->repo . '/src/feature.phel', '(feature)');
        $this->git('add .');
        $this->git('-c user.name=t -c user.email=t@t commit -q -m feature');

        self::assertSame(
            [$this->root() . '/src/feature.phel'],
            new GitChangedFiles()->changedFiles(null, $this->repo),
        );
    }

    public function test_a_ref_lists_the_changes_since_that_ref(): void
    {
        $this->initRepository();
        file_put_contents($this->repo . '/src/committed.phel', '(changed)');

        self::assertSame(
            [$this->root() . '/src/committed.phel'],
            new GitChangedFiles()->changedFiles('main', $this->repo),
        );
    }

    public function test_an_unknown_ref_is_rejected(): void
    {
        $this->initRepository();

        $this->expectException(GitUnavailableException::class);
        $this->expectExceptionMessage('git does not know the ref "no-such-ref".');

        new GitChangedFiles()->changedFiles('no-such-ref', $this->repo);
    }

    private function initRepository(): void
    {
        file_put_contents($this->repo . '/src/committed.phel', '(committed)');
        $this->git('init -q -b main');
        $this->git('add .');
        $this->git('-c user.name=t -c user.email=t@t commit -q -m init');
    }

    private function git(string $arguments): void
    {
        exec('git -C ' . escapeshellarg($this->repo) . ' ' . $arguments, $output, $status);
        self::assertSame(0, $status, 'git ' . $arguments);
    }

    private function root(): string
    {
        return (string) realpath($this->repo);
    }
}
