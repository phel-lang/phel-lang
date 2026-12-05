<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use function array_slice;
use function count;
use function max;

/**
 * Caps a list result so one reply stays small enough for an agent's context:
 * the first entries under `$key`, and how many were left out under
 * `<key>Omitted`, as `test` does with `failedOmitted`.
 *
 * @internal
 */
final class ListLimit
{
    public const int COMPLETIONS = 100;

    public const int DIAGNOSTICS = 200;

    public const int MATCHES = 30;

    public const int REFERENCES = 200;

    /**
     * @param list<mixed> $list
     *
     * @return array<string, mixed>
     */
    public static function payload(string $key, array $list, int $max): array
    {
        return [
            $key => array_slice($list, 0, $max),
            $key . 'Omitted' => max(0, count($list) - $max),
        ];
    }
}
