<?php

declare(strict_types=1);

namespace PhelTest\Fixtures\Interop;

use function count;

final class MethodCallArgumentTarget
{
    /** @var list<int> */
    public static array $shared = [];

    /** @var list<int> */
    public array $items = [];

    public function __construct(
        public readonly string $name = '',
    ) {}

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public function __call(string $method, array $args): array
    {
        return [$method, ...$args];
    }

    /**
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    public static function __callStatic(string $method, array $args): array
    {
        return ['static ' . $method, ...$args];
    }

    /**
     * @param array<mixed> $query
     *
     * @return array<mixed> the previous `$_GET`
     */
    public static function replaceQuery(array $query): array
    {
        $previous = $_GET;
        $_GET = $query;

        return $previous;
    }

    /**
     * @return list<int>
     */
    public static function &sharedByReference(): array
    {
        return self::$shared;
    }

    /**
     * @return list<int>
     */
    public function &itemsByReference(): array
    {
        return $this->items;
    }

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

    public function countArgs(mixed ...$values): int
    {
        return count($values);
    }

    /**
     * @return list<mixed>
     */
    public function collectNamed(mixed ...$values): array
    {
        return [$this->name, ...array_values($values)];
    }

    /**
     * @return list<mixed>
     */
    public static function staticCollect(mixed ...$values): array
    {
        return array_values($values);
    }
}
