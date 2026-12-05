<?php

declare(strict_types=1);

namespace Phel\Lang;

use function addcslashes;
use function mb_strcut;
use function rtrim;
use function sprintf;
use function strlen;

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
            return '/(?:)/';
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

        return '/' . $escaped . '/';
    }

    /**
     * Returns why `$pattern` cannot be wrapped, or null when it can: a body
     * ending in an odd run of backslashes escapes the closing delimiter, so the
     * pattern would never match. Other invalid bodies are left to PCRE, since a
     * caller may still append a flag such as `u` that makes them valid.
     */
    public static function delimiterProblem(string $pattern): ?string
    {
        $trailingBackslashes = strlen($pattern) - strlen(rtrim($pattern, '\\'));
        if ($trailingBackslashes % 2 === 0) {
            return null;
        }

        $excerpt = strlen($pattern) > self::EXCERPT_BYTES
            ? mb_strcut($pattern, 0, self::EXCERPT_BYTES) . '…'
            : $pattern;

        return sprintf(
            'invalid pattern "%s": it ends in a lone backslash, which escapes the closing delimiter',
            addcslashes($excerpt, '"\\'),
        );
    }
}
