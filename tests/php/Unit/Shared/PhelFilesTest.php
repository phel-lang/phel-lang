<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use LogicException;
use Phel\Shared\PhelFiles;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

use function array_map;
use function basename;
use function chmod;
use function file_put_contents;
use function is_readable;
use function iterator_to_array;
use function mkdir;
use function sort;
use function str_repeat;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

final class PhelFilesTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phel-files-' . uniqid();
        mkdir($this->dir . '/nested', 0777, true);
        touch($this->dir . '/a.phel');
        touch($this->dir . '/b.txt');
        touch($this->dir . '/nested/c.phel');
        file_put_contents($this->dir . '/nested/d.cljc', "; shared\n(ns app.d\n");
        file_put_contents($this->dir . '/nested/data_readers.cljc', '{my/tag my.app/read-tag}');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    public function test_it_finds_the_files_below_a_directory(): void
    {
        self::assertSame(['a.phel', 'c.phel'], $this->names(iterator_to_array(PhelFiles::under($this->dir), false)));
    }

    public function test_a_directory_that_cannot_be_opened_raises_before_the_first_file(): void
    {
        $this->expectException(UnexpectedValueException::class);

        PhelFiles::under($this->dir . '/missing');
    }

    public function test_only_the_readable_walk_leaves_out_a_directory_below_that_cannot_be_opened(): void
    {
        chmod($this->dir . '/nested', 0o000);
        if (is_readable($this->dir . '/nested')) {
            self::markTestSkipped('This user can read every directory.');
        }

        try {
            self::assertSame(['a.phel'], $this->names(iterator_to_array(PhelFiles::readableUnder($this->dir), false)));

            $this->expectException(UnexpectedValueException::class);
            iterator_to_array(PhelFiles::under($this->dir), false);
        } finally {
            chmod($this->dir . '/nested', 0o755);
        }
    }

    public function test_it_lists_a_file_once_and_leaves_out_a_missing_path(): void
    {
        $files = PhelFiles::inPaths(
            [$this->dir . '/a.phel', $this->dir, $this->dir . '/missing'],
            static fn(string $directory): never => throw new LogicException('Cannot walk ' . $directory),
        );

        self::assertSame(['a.phel', 'c.phel', 'd.cljc'], $this->names($files));
    }

    public function test_a_cljc_that_cannot_be_read_stays_for_the_reader_to_report(): void
    {
        $file = $this->dir . '/nested/data_readers.cljc';
        chmod($file, 0o000);
        if (is_readable($file)) {
            self::markTestSkipped('This user can read every file.');
        }

        $files = PhelFiles::inPaths(
            [$this->dir],
            static fn(string $directory): never => throw new LogicException('Cannot walk ' . $directory),
        );

        self::assertContains('data_readers.cljc', $this->names($files));
    }

    public function test_a_long_comment_does_not_hide_the_ns_form(): void
    {
        $file = $this->dir . '/long.cljc';
        file_put_contents($file, str_repeat("; a line\n", 20_000) . str_repeat(' ', 20_000) . '(ns app.long)');

        self::assertTrue(PhelFiles::startsWithNsForm($file));
    }

    public function test_a_named_file_counts_whatever_its_extension(): void
    {
        $files = PhelFiles::inPaths(
            [$this->dir . '/b.txt', $this->dir . '/nested/data_readers.cljc'],
            static fn(string $directory): never => throw new LogicException('Cannot walk ' . $directory),
        );

        self::assertSame(['b.txt', 'data_readers.cljc'], $this->names($files));
    }

    /**
     * @param array<string> $files
     *
     * @return list<string>
     */
    private function names(array $files): array
    {
        $names = array_map(basename(...), $files);
        sort($names);

        return $names;
    }
}
