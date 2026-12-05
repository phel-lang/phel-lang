<?php

declare(strict_types=1);

namespace Phel\Lang;

use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function restore_error_handler;
use function set_error_handler;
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

    /**
     * Returns why PCRE rejects the delimited `$pattern`, or null when it compiles.
     */
    public static function compileError(string $pattern): ?string
    {
        $problem = null;
        set_error_handler(static function (int $level, string $message) use (&$problem): bool {
            $problem = $message;

            return true;
        });

        try {
            $result = preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }

        if ($result !== false) {
            return null;
        }

        $message = $problem ?? preg_last_error_msg();

        return preg_replace('/^preg_match\(\): (Compilation failed: )?/', '', $message) ?? $message;
    }
}
