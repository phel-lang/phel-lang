<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Test;

use InvalidArgumentException;

/**
 * @internal
 */
final class JunitOutputException extends InvalidArgumentException
{
    public function __construct(string $path)
    {
        parent::__construct('Cannot write the JUnit report to "' . $path . '". Choose a writable file in an existing directory.');
    }
}
