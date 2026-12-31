<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Parser\ExpressionParser;

use Phel\Compiler\Domain\Parser\Exceptions\StringParserException;

use function chr;

/**
 * The UTF-8 bytes of the code point that an escape in a string or a character
 * literal names.
 *
 * @internal
 */
final class CodepointEncoder
{
    private const int MAX_CODEPOINT = 0x10FFFF;

    /**
     * @throws StringParserException when it is no Unicode scalar value
     */
    public static function toUtf8(int $codepoint): string
    {
        if ($codepoint < 0 || $codepoint > self::MAX_CODEPOINT || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
            throw new StringParserException('Invalid UTF-8 codepoint escape sequence: Not a Unicode scalar');
        }

        if ($codepoint <= 0x7F) {
            return chr($codepoint);
        }

        if ($codepoint <= 0x7FF) {
            return chr(($codepoint >> 6) + 0xC0) . chr(($codepoint & 0x3F) + 0x80);
        }

        if ($codepoint <= 0xFFFF) {
            return chr(($codepoint >> 12) + 0xE0) . chr((($codepoint >> 6) & 0x3F) + 0x80) . chr(($codepoint & 0x3F) + 0x80);
        }

        return chr(($codepoint >> 18) + 0xF0) . chr((($codepoint >> 12) & 0x3F) + 0x80)
            . chr((($codepoint >> 6) & 0x3F) + 0x80) . chr(($codepoint & 0x3F) + 0x80);
    }
}
