<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Run\Application\ReportFile;
use Phel\Run\Domain\Test\JunitOutputException;

/**
 * @internal
 */
final class JunitOutput
{
    public static function checkDestination(string $path): void
    {
        if (!ReportFile::canWrite($path)) {
            throw new JunitOutputException($path);
        }
    }

    public static function write(string $path, string $xml): void
    {
        if (!ReportFile::write($path, $xml)) {
            throw new JunitOutputException($path);
        }
    }
}
