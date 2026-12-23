<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lsp\Application\Convert;

use Phel\Lsp\Application\Convert\PositionConverter;
use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\Document\DocumentStore;
use Phel\Lsp\Application\Document\SourceLines;
use PHPUnit\Framework\TestCase;

final class PositionConverterTest extends TestCase
{
    public function test_it_counts_from_zero(): void
    {
        self::assertSame(['line' => 1, 'character' => 4], new PositionConverter()->toLspPosition(2, 5));
        self::assertSame(['line' => 0, 'character' => 0], new PositionConverter()->toLspPosition(0, 0));
    }

    public function test_an_emoji_before_the_place_counts_twice(): void
    {
        $documents = new DocumentStore();
        $documents->open('file:///a.phel', 'phel', 1, "(f \"é\" x)\n(f \"😀🚀\" x \"😀\")");
        $positions = new PositionConverter(new SourceLines($documents, new UriConverter()));

        // An é is one UTF-16 unit, a 😀 is two.
        self::assertSame(['line' => 0, 'character' => 7], $positions->toLspPosition(1, 8, '/a.phel'));
        self::assertSame(
            ['start' => ['line' => 1, 'character' => 10], 'end' => ['line' => 1, 'character' => 11]],
            $positions->toLspRange(2, 9, 2, 10, 'file:///a.phel'),
        );
        self::assertSame(['line' => 1, 'character' => 3], $positions->toLspPosition(2, 4, 'file:///a.phel'), 'before them');
    }
}
