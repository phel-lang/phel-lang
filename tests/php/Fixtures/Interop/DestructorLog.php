<?php

declare(strict_types=1);

namespace PhelTest\Fixtures\Interop;

final class DestructorLog
{
    /** @var list<string> */
    public static array $events = [];

    public function __construct(
        private readonly string $name,
    ) {}

    public function __destruct()
    {
        self::$events[] = 'destruct ' . $this->name;
    }
}
