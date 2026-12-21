<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Test;

use Phel\Run\Application\Test\Counts;
use Phel\Run\Application\Test\MeasuredTimes;
use Phel\Run\Application\Test\TestTimings;
use Phel\Run\Application\Test\WorkerResult;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function mkdir;
use function random_bytes;
use function str_repeat;
use function sys_get_temp_dir;

final class TestTimingsTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phel-timings-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->path = $this->dir . '/state/test-timings.json';
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    public function test_the_longest_recorded_namespace_starts_first(): void
    {
        $timings = new TestTimings($this->path);
        $timings->record($this->times(['app.a' => 0.1, 'app.b' => 3.0, 'app.c' => 0.5]));

        self::assertSame([1, 2, 0], $timings->longestFirst([
            $this->namespace('app.a'),
            $this->namespace('app.b'),
            $this->namespace('app.c'),
        ]));
    }

    public function test_without_any_time_the_largest_file_starts_first(): void
    {
        self::assertSame([1, 2, 0], new TestTimings($this->path)->longestFirst([
            $this->namespace('app.small', 10),
            $this->namespace('app.large', 500),
            $this->namespace('app.medium', 90),
        ]));
    }

    public function test_a_namespace_without_a_time_is_placed_by_the_pace_of_the_others(): void
    {
        $timings = new TestTimings($this->path);
        // 0.01 s per byte: the new files are expected to take 5 s and 0.5 s.
        $timings->record($this->times(['app.long' => 9.0, 'app.short' => 1.0]));

        self::assertSame([0, 3, 1, 2], $timings->longestFirst([
            $this->namespace('app.long', 500),
            $this->namespace('app.short', 500),
            $this->namespace('app.new-small', 50),
            $this->namespace('app.new-large', 500),
        ]));
    }

    public function test_a_known_long_namespace_does_not_wait_for_new_ones_of_its_size(): void
    {
        $timings = new TestTimings($this->path);
        $timings->record($this->times(['app.known' => 20.0]));

        self::assertSame([2, 0, 1], $timings->longestFirst([
            $this->namespace('app.new-a', 100),
            $this->namespace('app.new-b', 100),
            $this->namespace('app.known', 100),
        ]));
    }

    public function test_a_namespace_never_starts_before_one_it_requires(): void
    {
        $timings = new TestTimings($this->path);
        $timings->record($this->times(['app.base' => 0.1, 'app.middle' => 0.2, 'app.other' => 3.0, 'app.top' => 9.0]));

        self::assertSame([0, 1, 3, 2], $timings->longestFirst([
            $this->namespace('app.base'),
            $this->namespace('app.middle', requires: ['app.base']),
            $this->namespace('app.other', requires: ['phel.test']),
            $this->namespace('app.top', requires: ['app.middle']),
        ]));
    }

    public function test_equal_namespaces_keep_their_order(): void
    {
        self::assertSame([0, 1, 2], new TestTimings('')->longestFirst([
            $this->namespace('app.c'),
            $this->namespace('app.a'),
            $this->namespace('app.b'),
        ]));
    }

    public function test_a_partial_run_keeps_the_other_times(): void
    {
        $timings = new TestTimings($this->path);
        $timings->record($this->times(['app.b' => 2.0, 'app.a' => 1.0]));
        $timings->record($this->times(['app.b' => 0.12345]));

        self::assertSame('{"app.a":1.0,"app.b":0.123}' . "\n", file_get_contents($this->path));
    }

    public function test_it_leaves_no_temporary_file_behind(): void
    {
        new TestTimings($this->path)->record($this->times(['app.a' => 1.0]));

        self::assertSame([$this->path], glob($this->dir . '/state/*'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'cut short' => ['{"app.a": 1'];
        yield 'not an object' => ['7'];
        yield 'values of other types' => ['{"app.a": "long", "app.b": null, "3": 4}'];
    }

    #[DataProvider('brokenFiles')]
    public function test_a_broken_file_counts_as_no_times(string $contents): void
    {
        mkdir($this->dir . '/state');
        file_put_contents($this->path, $contents);
        $timings = new TestTimings($this->path);

        self::assertSame([1, 0], $timings->longestFirst([
            $this->namespace('app.a', 1),
            $this->namespace('app.b', 2),
        ]));

        $timings->record($this->times(['app.a' => 1.5]));
        self::assertStringContainsString('"app.a":1.5', (string) file_get_contents($this->path));
    }

    public function test_a_path_that_cannot_be_written_is_ignored(): void
    {
        file_put_contents($this->dir . '/state', 'a file where the directory should be');

        new TestTimings($this->path)->record($this->times(['app.a' => 1.0]));

        self::assertFileDoesNotExist($this->path);
    }

    /**
     * @param array<string, float> $seconds
     */
    private function times(array $seconds): MeasuredTimes
    {
        $times = new MeasuredTimes();
        foreach ($seconds as $namespace => $value) {
            $times->add(new WorkerResult(0, $namespace, true, '', [], new Counts(pass: 1, total: 1), seconds: $value));
        }

        return $times;
    }

    /**
     * @param list<string> $requires
     */
    private function namespace(string $name, int $bytes = 0, array $requires = []): NamespaceInformation
    {
        $file = $this->dir . '/' . $name . '.phel';
        file_put_contents($file, str_repeat(';', $bytes));

        return new NamespaceInformation($file, $name, $requires);
    }
}
