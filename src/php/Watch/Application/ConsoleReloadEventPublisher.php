<?php

declare(strict_types=1);

namespace Phel\Watch\Application;

use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Prints why a file did not load, as `phel run` does.
 *
 * @internal
 */
final readonly class ConsoleReloadEventPublisher implements ReloadEventPublisherInterface
{
    public function __construct(
        private OutputInterface $output,
        private RunFacadeInterface $runFacade,
    ) {}

    public function publish(array $events, array $reloadedNamespaces): void {}

    public function publishFailure(Throwable $error): void
    {
        if ($error instanceof CompilerException) {
            $this->runFacade->writeLocatedException($this->output, $error);

            return;
        }

        $this->runFacade->writeStackTrace($this->output, $error);
    }
}
