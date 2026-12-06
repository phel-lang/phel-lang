<?php

declare(strict_types=1);

namespace PhelTest\Fixtures\Interop;

final class MethodCallArgumentTarget
{
    /** @var list<int> */
    public static array $shared = [];

    /** @var list<int> */
    public array $items = [];

    /**
     * @param list<int> $values
     */
    public function sortInPlace(array &$values): void
    {
        sort($values);
    }

    /**
     * @return list<mixed>
     */
    public function collect(mixed ...$values): array
    {
        return array_values($values);
    }
}
