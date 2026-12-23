<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Shared\Api\Location;

use function explode;
use function implode;
use function mb_substr;
use function usort;

/**
 * Another text for a place within one line.
 *
 * @internal
 */
final readonly class Replacement
{
    public function __construct(
        public Location $place,
        public string $text,
    ) {}

    /**
     * @param list<self> $replacements that do not overlap
     */
    public static function applyAll(string $source, array $replacements): string
    {
        // From the end, so that the places in front stay right.
        usort($replacements, static fn(self $a, self $b): int => [$b->place->line, $b->place->col] <=> [$a->place->line, $a->place->col]);

        $lines = explode("\n", $source);
        foreach ($replacements as $replacement) {
            $place = $replacement->place;
            $line = $lines[$place->line - 1] ?? '';
            $lines[$place->line - 1] = mb_substr($line, 0, $place->col - 1) . $replacement->text . mb_substr($line, $place->endCol - 1);
        }

        return implode("\n", $lines);
    }
}
