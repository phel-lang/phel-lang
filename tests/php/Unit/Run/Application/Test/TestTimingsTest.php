<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Test;

use Phel\Run\Application\Test\TestTimings;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_get_contents;
use function file_put_contents;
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
        $timings->record(['app.a' => 0.1, 'app.b' => 3.0, 'app.c' => 0.5]);

        self::assertSame([1, 2, 0], $timings->longestFirst([
            $this->namespace('app.a'),
            $this->namespace('app.b'),
            $this->namespace('app.c'),
        ]));
    }

    public function test_namespaces_without_a_time_start_first_by_file_size(): void
    {
        $timings = new TestTimings($this->path);
        $timings->record(['app.recorded' => 9.0]);

        self::assertSame([2, 1, 0], $timings->longestFirst([
            $this->namespace('app.recorded'),
            $this->namespace('app.small', 10),
            $this->namespace('app.large', 500),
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
        $timings->record(['app.b' => 2.0, 'app.a' => 1.0]);
        $timings->record(['app.b' => 0.12345]);

        self::assertSame('{"app.a":1.0,"app.b":0.123}' . "\n", file_get_contents($this->path));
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

        $timings->record(['app.a' => 1.5]);
        self::assertStringContainsString('"app.a":1.5', (string) file_get_contents($this->path));
    }

    public function test_a_path_that_cannot_be_written_is_ignored(): void
    {
        file_put_contents($this->dir . '/state', 'a file where the directory should be');

        new TestTimings($this->path)->record(['app.a' => 1.0]);

        self::assertFileDoesNotExist($this->path);
    }

    private function namespace(string $name, int $bytes = 0): NamespaceInformation
    {
        $file = $this->dir . '/' . $name . '.phel';
        file_put_contents($file, str_repeat(';', $bytes));

        return new NamespaceInformation($file, $name, []);
    }
}
