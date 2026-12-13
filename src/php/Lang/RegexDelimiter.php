<?php

declare(strict_types=1);

namespace Phel\Lang;

use function addcslashes;
use function ord;
use function rtrim;
use function sprintf;
use function str_contains;
use function strlen;
use function substr;

/**
 * @internal
 *
 * Wraps a PCRE pattern body in `/` delimiters the way a `#"..."` literal is
 * compiled, so `#"..."`, `#regex "..."` and `re-pattern` agree on the string.
 */
final class RegexDelimiter
{
    private const int EXCERPT_BYTES = 200;

    public static function wrap(string $pattern): string
    {
        // `phel.string/replace` reads `//` as the literal two-slash string (#4026).
        if ($pattern === '') {
            return '/(?:)/u';
        }

        // A callout string or an extended-mode comment can hold a `\Q` PCRE reads as text, so those keep the plain escaping.
        if (str_contains($pattern, '\\Q')
            && !str_contains($pattern, '(?C')
            && (!str_contains($pattern, '#') || preg_match('/\(\?\^?[A-Za-z-]*x/', $pattern) !== 1)
        ) {
            return '/' . self::escapeWithQuotes($pattern) . '/u';
        }

        $escaped = '';
        $oddBackslashes = false;

        for ($i = 0, $length = strlen($pattern); $i < $length; ++$i) {
            $char = $pattern[$i];
            if ($char === '/' && !$oddBackslashes) {
                $escaped .= '\\';
            }

            $escaped .= $char;
            $oddBackslashes = $char === '\\' && !$oddBackslashes;
        }

        return '/' . $escaped . '/u';
    }

    public static function matchWrappedShape(string $pattern): int|false
    {
        // Check the bytes so a literal string can contain invalid UTF-8.
        return preg_match('~\A/(?:[^\\\\/]++|\\\\.)++/u?\z~s', $pattern);
    }

    /**
     * Returns why `$pattern` cannot be wrapped, or null when it can: a body
     * ending in an odd run of backslashes escapes the closing delimiter, so the
     * pattern would never match. Other invalid bodies are left to PCRE, since a
     * caller may still append a flag such as `J` that makes them valid.
     */
    public static function delimiterProblem(string $pattern): ?string
    {
        $trailingBackslashes = strlen($pattern) - strlen(rtrim($pattern, '\\'));
        if ($trailingBackslashes % 2 === 0) {
            return null;
        }

        $excerpt = $pattern;
        if (strlen($pattern) > self::EXCERPT_BYTES) {
            $end = self::EXCERPT_BYTES;
            // Keep the first omitted byte off UTF-8 continuation bytes.
            while ($end > 0 && (ord($pattern[$end]) & 0xC0) === 0x80) {
                --$end;
            }

            $excerpt = substr($pattern, 0, $end) . '…';
        }

        return sprintf(
            'invalid pattern "%s": it ends in a lone backslash, which escapes the closing delimiter',
            addcslashes($excerpt, '"\\'),
        );
    }

    /**
     * Inside `\Q...\E` a backslash is literal, so a `/` there cannot be escaped
     * in place: the quote is closed around an escaped slash and reopened.
     */
    private static function escapeWithQuotes(string $pattern): string
    {
        $escaped = '';
        $oddBackslashes = false;
        $quoted = false;
        $comment = false;
        $controlOperand = false;

        for ($i = 0, $length = strlen($pattern); $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($quoted) {
                if ($char === '\\' && ($pattern[$i + 1] ?? '') === 'E') {
                    $escaped .= '\\E';
                    ++$i;
                    $quoted = false;
                } elseif ($char === '/') {
                    $escaped .= '\\E\\/\\Q';
                } else {
                    $escaped .= $char;
                }

                continue;
            }

            if ($comment) {
                $comment = $char !== ')';
            } elseif ($char === '(' && !$oddBackslashes
                && (substr($pattern, $i + 1, 2) === '?#' || preg_match('/\G\*[A-Z:]/', $pattern, $verb, 0, $i + 1) === 1)
            ) {
                $comment = true;
            } elseif ($char === '\\' && !$oddBackslashes && !$controlOperand && ($pattern[$i + 1] ?? '') === 'Q') {
                $escaped .= '\\Q';
                ++$i;
                $quoted = true;
                continue;
            }

            if ($char === '/' && !$oddBackslashes) {
                $escaped .= '\\';
            }

            $escaped .= $char;
            // The byte after `\c` is its operand, so a `\Q` there opens no quote.
            $controlOperand = $char === 'c' && $oddBackslashes;
            $oddBackslashes = $char === '\\' && !$oddBackslashes;
        }

        return $escaped;
    }
}
