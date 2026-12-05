<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use JsonException;

use function array_is_list;
use function is_array;
use function json_decode;
use function strpos;
use function substr;

/**
 * The JSON a `--format=json` command printed last. Project code that runs
 * while the command loads (top-level code, `phel-config.php`) may print
 * before it, even on the same line when its output has no trailing newline,
 * so the JSON is the longest tail of stdout that decodes.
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

    private static function decodeTail(string $stdout, string $opener): mixed
    {
        $offset = 0;
        while (($start = strpos($stdout, $opener, $offset)) !== false) {
            $offset = $start + 1;
            try {
                $decoded = json_decode(substr($stdout, $start), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
