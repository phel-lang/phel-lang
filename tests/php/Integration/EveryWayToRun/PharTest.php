<?php

declare(strict_types=1);

namespace PhelTest\Integration\EveryWayToRun;

use PhelTest\Support\BuiltPhar;

final class PharTest extends EveryWayToRunTestCase
{
    private static string $archive;

    public static function setUpBeforeClass(): void
    {
        self::$archive = BuiltPhar::pathOrSkip();
    }

    protected function launcher(): string
    {
        return self::$archive;
    }
}
