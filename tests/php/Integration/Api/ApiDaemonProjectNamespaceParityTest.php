<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Override;

/**
 * The dependency is a project namespace.
 */
final class ApiDaemonProjectNamespaceParityTest extends AbstractApiDaemonParityTestCase
{
    #[Override]
    protected function providerNamespace(): string
    {
        return 'parity.provider';
    }
}
