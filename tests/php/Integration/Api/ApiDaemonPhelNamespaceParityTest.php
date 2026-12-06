<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Override;

/**
 * The dependency sits under the `phel.` prefix the stdlib uses.
 */
final class ApiDaemonPhelNamespaceParityTest extends AbstractApiDaemonParityTestCase
{
    #[Override]
    protected function providerNamespace(): string
    {
        return 'phel.parity-provider';
    }
}
