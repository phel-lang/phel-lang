<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Convert;

use Phel\Lsp\Application\Document\SourceLines;
use Phel\Shared\Api\Location;

use function max;
use function mb_substr;
use function preg_match;
use function preg_match_all;

/**
 * Phel counts lines and columns from 1, and a column is a character. LSP counts
 * from 0, and in UTF-16 units: a 😀 is two of them. So a place needs the text
 * of its line, which the file behind `$uri` gives.
 *
 * Canonical home for the LSP wire shapes built from positions; other
 * classes `@phpstan-import-type` them from here.
 *
 * @phpstan-type Position array{line: int, character: int}
 * @phpstan-type Range array{start: Position, end: Position}
 * @phpstan-type TextEdit array{range: Range, newText: string}
 * @phpstan-type LspLocation array{uri: string, range: Range}
 *
 * @internal
 */
final readonly class PositionConverter
{
    public function __construct(
        private ?SourceLines $lines = null,
    ) {}

    /**
     * @return Position
     */
    public function toLspPosition(int $line, int $column, string $uri = ''): array
    {
        $character = max(0, $column - 1);

        return [
            'line' => max(0, $line - 1),
            'character' => $character + $this->wideCharactersBefore($line, $character, $uri),
        ];
    }

    /**
     * @return Range
     */
    public function toLspRange(int $startLine, int $startCol, int $endLine, int $endCol, string $uri = ''): array
    {
        $effectiveEndLine = $endLine > 0 ? $endLine : $startLine;
        $effectiveEndCol = $endCol > 0 ? $endCol : $startCol + 1;

        return [
            'start' => $this->toLspPosition($startLine, $startCol, $uri),
            'end' => $this->toLspPosition($effectiveEndLine, $effectiveEndCol, $uri),
        ];
    }

    /**
     * What the source has there, an empty string when the file cannot be read.
     */
    public function textAt(Location $place): string
    {
        return mb_substr($this->lines?->lineOf($place->uri, $place->line) ?? '', $place->col - 1, $place->endCol - $place->col);
    }

    private function wideCharactersBefore(int $line, int $column, string $uri): int
    {
        if ($uri === '' || !$this->lines instanceof SourceLines) {
            return 0;
        }

        $text = $this->lines->lineOf($uri, $line);

        // The first byte of a character that takes two UTF-16 units.
        return preg_match('/[\xF0-\xF4]/', $text) === 1
            ? (int) preg_match_all('/[\xF0-\xF4]/', mb_substr($text, 0, $column))
            : 0;
    }
}
