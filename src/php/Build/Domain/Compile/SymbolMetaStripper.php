<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel;
use Phel\Lang\Keyword;

use function array_slice;
use function count;
use function implode;
use function in_array;
use function is_array;

/**
 * Removes the metadata of definitions (source locations, docstrings, arguments,
 * tags) from compiled code. The compiler reads it while other namespaces build,
 * and a built app only runs the definitions. On the library that is 28% of the
 * size and 40% of the time a cold start takes to load it.
 *
 * Two flags stay, because they do not describe a definition but decide what code
 * does: `binding` asks for `:dynamic`, and `eval` has to know what is a `:macro`.
 *
 * It reads tokens, so a parenthesis in a docstring does no harm. A build itself
 * runs the whole code (see {@see ArtifactWriter::writeAndLoad()}).
 *
 * @internal
 */
final readonly class SymbolMetaStripper
{
    private const array FLAGS = [
        '\\' . Keyword::class . '::create("dynamic"),true',
        '\\' . Keyword::class . '::create("macro"),true',
    ];

    private function __construct() {}

    public static function strip(string $phpCode): string
    {
        $tokens = token_get_all('<?php ' . $phpCode);
        $n = count($tokens);
        $out = [];
        // token_get_all injected the opening tag as the first token; skip it.
        for ($i = 1; $i < $n; ++$i) {
            $t = $tokens[$i];

            if ($t === ',' && ($skipTo = self::metaArgumentEnd($tokens, $n, $i)) !== null) {
                $out[] = self::flags(array_slice($tokens, $i + 1, $skipTo - $i));
                $i = $skipTo;
                continue;
            }

            $out[] = is_array($t) ? $t[1] : $t;
        }

        return implode('', $out);
    }

    /**
     * The argument with the flags of the definition only, or '' without any.
     *
     * @param list<array{int, string, int}|string> $metaArgument
     */
    private static function flags(array $metaArgument): string
    {
        $texts = [];
        foreach ($metaArgument as $token) {
            if (!is_array($token) || ($token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT)) {
                $texts[] = is_array($token) ? $token[1] : $token;
            }
        }

        $flags = [];
        $depth = 0;
        foreach ($texts as $index => $text) {
            $depth += match ($text) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            // Deeper ones are part of a value, such as the map of an `:example`.
            if ($depth === 1 && $text === '\\' . Keyword::class) {
                $entry = implode('', array_slice($texts, $index, 8));
                if (in_array($entry, self::FLAGS, true)) {
                    $flags[] = $entry;
                }
            }
        }

        return $flags === [] ? '' : ', static fn() => \\' . Phel::class . '::map(' . implode(', ', $flags) . ')';
    }

    /**
     * When the token at `$commaIndex` starts a
     * `, static fn() => \Phel::locationMeta( ... )` argument, returns the
     * index of its closing paren; `null` otherwise.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function metaArgumentEnd(array $tokens, int $tokenCount, int $commaIndex): ?int
    {
        $j = $commaIndex + 1;
        while ($j < $tokenCount && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            ++$j;
        }

        $j = self::thunkBody($tokens, $tokenCount, $j);

        if (
            $j === null
            || $j + 3 >= $tokenCount
            || !is_array($tokens[$j]) || $tokens[$j][1] !== '\Phel'
            || !is_array($tokens[$j + 1]) || $tokens[$j + 1][0] !== T_DOUBLE_COLON
            || !is_array($tokens[$j + 2]) || $tokens[$j + 2][1] !== 'locationMeta'
            || $tokens[$j + 3] !== '('
        ) {
            return null;
        }

        $depth = 0;
        for ($k = $j + 3; $k < $tokenCount; ++$k) {
            if ($tokens[$k] === '(') {
                ++$depth;
            } elseif ($tokens[$k] === ')') {
                --$depth;
                if ($depth === 0) {
                    return $k;
                }
            }
        }

        return null;
    }

    /**
     * The meta argument is emitted as `static fn() => \Phel::locationMeta(…)`
     * so loading a namespace does not build a map per definition (DefEmitter).
     * Returns the index of what the function returns; `null` for anything else,
     * such as a value of the program that has the shape of a location.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function thunkBody(array $tokens, int $tokenCount, int $index): ?int
    {
        $expected = [T_STATIC, T_FN];
        $j = $index;

        foreach ($expected as $tokenType) {
            if ($j >= $tokenCount || !is_array($tokens[$j]) || $tokens[$j][0] !== $tokenType) {
                return null;
            }

            ++$j;
            while ($j < $tokenCount && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                ++$j;
            }
        }

        if ($j + 1 >= $tokenCount || $tokens[$j] !== '(' || $tokens[$j + 1] !== ')') {
            return null;
        }

        $j += 2;
        while ($j < $tokenCount && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            ++$j;
        }

        if ($j >= $tokenCount || !is_array($tokens[$j]) || $tokens[$j][0] !== T_DOUBLE_ARROW) {
            return null;
        }

        ++$j;
        while ($j < $tokenCount && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            ++$j;
        }

        return $j;
    }
}
