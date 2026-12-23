<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lsp\Application\Document;

use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\Document\DocumentStore;
use Phel\Lsp\Application\Document\SourceLines;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class SourceLinesTest extends TestCase
{
    private string $path;

    private DocumentStore $documents;

    private SourceLines $lines;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/' . uniqid('phel-lines-', true) . '.phel';
        file_put_contents($this->path, "one\r\ntwo\n");
        $this->documents = new DocumentStore();
        $this->lines = new SourceLines($this->documents, new UriConverter());
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function test_it_reads_a_file_that_is_not_open(): void
    {
        self::assertSame('one', $this->lines->lineOf($this->path, 1));
        self::assertSame('two', $this->lines->lineOf($this->path, 2));
        self::assertSame('', $this->lines->lineOf($this->path, 9));
        self::assertSame('', $this->lines->lineOf($this->path . '.missing', 1));
    }

    public function test_it_sees_a_file_that_changed(): void
    {
        $this->lines->lineOf($this->path, 1);
        file_put_contents($this->path, 'one more');

        self::assertSame('one more', $this->lines->lineOf($this->path, 1));
    }

    public function test_the_buffer_of_the_editor_wins(): void
    {
        $uri = new UriConverter()->toClientUri($this->path);
        $this->documents->open($uri, 'phel', 1, 'typed');

        self::assertSame('typed', $this->lines->lineOf($this->path, 1));
        self::assertSame('typed', $this->lines->lineOf($uri, 1));
    }
}
