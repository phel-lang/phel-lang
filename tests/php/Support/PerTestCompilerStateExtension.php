<?php

declare(strict_types=1);

namespace PhelTest\Support;

use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Compiler\Domain\Diagnostic\ErrorNotice;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Clears the Compiler's process-wide notice state before every test: which
 * warnings and deprecations were already printed, whether deprecations are
 * on, and where error notices go. A test then never depends on what an earlier
 * one compiled, whatever the order.
 *
 * The global environment and the evaluator's cache are left alone: test
 * classes build them once in `setUpBeforeClass` and share them.
 */
final class PerTestCompilerStateExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(
            new class() implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    DeprecationWarnings::reset();
                    CompilerWarnings::reset();
                    ErrorNotice::reset();
                }
            },
        );
    }
}
