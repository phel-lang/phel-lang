<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use JsonException;

use function array_is_list;
use function is_array;
use function json_decode;
use function rtrim;
use function strlen;
use function substr;

/**
 * The JSON a `--format=json` command printed last. Project code that runs
 * while the command loads (top-level code, `phel-config.php`) may print
 * before it, even on the same line when its output has no trailing newline,
 * so the JSON is the balanced value that ends stdout.
 *
 * @internal
 */
final class TrailingJson
{
    /**
     * @return list<mixed>|null
     */
    public static function list(string $stdout): ?array
    {
        $decoded = self::decodeTail($stdout, '[');

        return is_array($decoded) && array_is_list($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function object(string $stdout): ?array
    {
        $decoded = self::decodeTail($stdout, '{');
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return null;
        }

        $object = [];
        foreach ($decoded as $key => $value) {
            $object[(string) $key] = $value;
        }

        return $object;
    }

    /**
     * Walks back from the last closer to the opener that balances it, skipping
     * strings, so one decode covers the tail however much was printed before.
     */
    private static function decodeTail(string $stdout, string $opener): mixed
    {
        $closer = $opener === '[' ? ']' : '}';
        $end = strlen(rtrim($stdout)) - 1;
        if ($end < 0 || $stdout[$end] !== $closer) {
            return null;
        }

        $depth = 0;
        $inString = false;
        for ($i = $end; $i >= 0; --$i) {
            $char = $stdout[$i];
            if ($inString) {
                if ($char === '"' && self::unescaped($stdout, $i)) {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === ']' || $char === '}') {
                ++$depth;
            } elseif (($char === '[' || $char === '{') && --$depth === 0) {
                try {
                    $decoded = json_decode(substr($stdout, $i, $end - $i + 1), true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    return null;
                }

                return is_array($decoded) ? $decoded : null;
            }
        }

        return null;
    }

    private static function unescaped(string $text, int $quote): bool
    {
        $backslashes = 0;
        for ($i = $quote - 1; $i >= 0 && $text[$i] === '\\'; --$i) {
            ++$backslashes;
        }

        return $backslashes % 2 === 0;
    }
}
