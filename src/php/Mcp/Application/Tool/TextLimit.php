<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use function sprintf;
use function strlen;
use function substr;
use function trim;

/**
 * Keeps text a tool returns small enough for a model's context: a log keeps
 * its end, where the error is; program output keeps its start.
 *
 * @internal
 */
final class TextLimit
{
    public const int LOG_BYTES = 8_192;

    public const int OUTPUT_BYTES = 65_536;

    public static function tail(string $text, int $maxBytes = self::LOG_BYTES): string
    {
        $text = trim($text);

        return strlen($text) > $maxBytes
            ? sprintf("[%d bytes cut]\n", strlen($text) - $maxBytes) . substr($text, -$maxBytes)
            : $text;
    }

    public static function head(string $text, int $maxBytes = self::OUTPUT_BYTES): string
    {
        return strlen($text) > $maxBytes
            ? substr($text, 0, $maxBytes) . sprintf("\n[%d bytes cut]", strlen($text) - $maxBytes)
            : $text;
    }
}
