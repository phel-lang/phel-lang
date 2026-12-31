<?php

declare(strict_types=1);

namespace PhelTest\Integration\EveryWayToRun;

use function dirname;

final class SourceInstallTest extends EveryWayToRunTestCase
{
    protected function launcher(): string
    {
        return dirname(__DIR__, 4) . '/bin/phel';
    }
}
