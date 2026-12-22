<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Parser\ExpressionParser;

use Phel\Compiler\Domain\Parser\Exceptions\StringParserException;
use Phel\Shared\Parser\Node\StringNode;
use Phel\Shared\Parser\Node\Token;

use function chr;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final class StringParser
{
    private const string ESCAPE_SEQUENCE_PATTERN = '~\\\\([\\\\$nrtfve]|[xX][0-9a-fA-F]{1,2}|[0-7]{1,3}|u\{([0-9a-fA-F]+)\}|u([0-9a-fA-F]{4}))~';

    private const string SURROGATE_ESCAPE_SEQUENCE_PATTERN = '~\\\\([\\\\$nrtfve]|[xX][0-9a-fA-F]{1,2}|[0-7]{1,3}|u\{([0-9a-fA-F]+)\}|u([0-9a-fA-F]{4})(?:\\\\u([dD][c-fC-F][0-9a-fA-F]{2}))?)~';

    /**
     * The widest value chr() accepts. Above it PHP 8.5 deprecates the call and
     * silently constrains the value with % 256, which changes the character.
     */
    private const int MAX_BYTE = 0xFF;

    private const int MAX_CODEPOINT = 0x10FFFF;

    private const int BRACED_UNICODE_ESCAPE_MATCH = 2;

    private const int FIXED_UNICODE_ESCAPE_MATCH = 3;

    private const int LOW_SURROGATE_ESCAPE_MATCH = 4;

    private const array STRING_REPLACEMENTS = [
        '\\' => '\\',
        '$' => '$',
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'f' => "\f",
        'v' => "\v",
        'e' => "\x1B",
    ];

    /**
     * @throws StringParserException
     */
    public function parse(Token $token): StringNode
    {
        return new StringNode(
            $token->getCode(),
            $token->getStartLocation(),
            $token->getEndLocation(),
            $this->parseEscapedString(substr($token->getCode(), 1, -1)),
        );
    }

    private function parseEscapedString(string $str): string
    {
        $str = str_replace('\\"', '"', $str);
        $pattern = str_contains($str, '\\uD') || str_contains($str, '\\ud')
            ? self::SURROGATE_ESCAPE_SEQUENCE_PATTERN
            : self::ESCAPE_SEQUENCE_PATTERN;

        $result = preg_replace_callback(
            $pattern,
            $this->replaceEscapeSequence(...),
            $str,
        );

        if ($result === null) {
            throw new StringParserException('Invalid escape sequence.');
        }

        return $result;
    }

    /**
     * @param array<array-key, string> $matches
     *
     * @throws StringParserException
     */
    private function replaceEscapeSequence(array $matches): string
    {
        $sequence = $matches[1];

        if (isset(self::STRING_REPLACEMENTS[$sequence])) {
            return self::STRING_REPLACEMENTS[$sequence];
        }

        if ($sequence[0] === 'x' || $sequence[0] === 'X') {
            return chr(((int) hexdec(substr($sequence, 1))) & self::MAX_BYTE);
        }

        if ($sequence[0] === 'u') {
            return $this->parseUnicodeEscape($matches);
        }

        $octal = (int) octdec($sequence);

        if ($octal < 0 || $octal > self::MAX_BYTE) {
            throw new StringParserException(
                sprintf('Octal escape sequence out of range: \\%s is above \\377.', $sequence),
            );
        }

        return chr($octal);
    }

    /**
     * @param array<array-key, string> $matches
     *
     * @throws StringParserException
     */
    private function parseUnicodeEscape(array $matches): string
    {
        $hexCodepoint = $matches[self::BRACED_UNICODE_ESCAPE_MATCH] ?? '';

        if ($hexCodepoint === '') {
            $hexCodepoint = $matches[self::FIXED_UNICODE_ESCAPE_MATCH] ?? '';
        }

        $significantDigits = ltrim($hexCodepoint, '0');
        if (strlen($significantDigits) > 6) {
            throw new StringParserException('Invalid UTF-8 codepoint escape sequence: Codepoint too large');
        }

        $codepoint = (int) hexdec($significantDigits === '' ? '0' : $significantDigits);
        $lowSurrogate = $matches[self::LOW_SURROGATE_ESCAPE_MATCH] ?? '';
        if ($lowSurrogate !== '') {
            if ($codepoint < 0xD800 || $codepoint > 0xDBFF) {
                throw new StringParserException('Invalid UTF-8 codepoint escape sequence: Unexpected low surrogate');
            }

            $codepoint = 0x10000 + (($codepoint - 0xD800) << 10) + ((int) hexdec($lowSurrogate) - 0xDC00);
        }

        return $this->codePointToUtf8($codepoint);
    }

    private function codePointToUtf8(int $num): string
    {
        if ($num < 0 || $num > self::MAX_CODEPOINT || ($num >= 0xD800 && $num <= 0xDFFF)) {
            throw new StringParserException('Invalid UTF-8 codepoint escape sequence: Not a Unicode scalar');
        }

        if ($num <= 0x7F) {
            return chr($num);
        }

        if ($num <= 0x7FF) {
            return chr(($num >> 6) + 0xC0) . chr(($num & 0x3F) + 0x80);
        }

        if ($num <= 0xFFFF) {
            return chr(($num >> 12) + 0xE0) . chr((($num >> 6) & 0x3F) + 0x80) . chr(($num & 0x3F) + 0x80);
        }

        return chr(($num >> 18) + 0xF0) . chr((($num >> 12) & 0x3F) + 0x80)
            . chr((($num >> 6) & 0x3F) + 0x80) . chr(($num & 0x3F) + 0x80);
    }
}
