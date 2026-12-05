<?php

declare(strict_types=1);

namespace Phel\Lang;

use function strlen;

/**
 * @internal
 *
 * Wraps a PCRE pattern body in `/` delimiters the way a `#"..."` literal is
 * compiled, so `#"..."`, `#regex "..."` and `re-pattern` agree on the string.
 */
final class RegexDelimiter
{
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
}
