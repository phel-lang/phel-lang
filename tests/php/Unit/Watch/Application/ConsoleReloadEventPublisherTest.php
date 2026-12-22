<?php

declare(strict_types=1);

namespace PhelTest\Unit\Watch\Application;

use Phel\Lang\SourceLocation;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Parser\ReadModel\CodeSnippet;
use Phel\Watch\Application\ConsoleReloadEventPublisher;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

final class ConsoleReloadEventPublisherTest extends TestCase
{
    public function test_an_error_of_the_compiler_is_printed_with_its_place(): void
    {
        $output = new BufferedOutput();
        $location = new SourceLocation('src/main.phel', 1, 0);
        $error = new CompilerException(
            $this->createStub(AbstractLocatedException::class),
            new CodeSnippet($location, $location, '(nope)'),
        );
        $runFacade = $this->createMock(RunFacadeInterface::class);
        $runFacade->expects($this->once())->method('writeLocatedException')->with($output, $error);
        $runFacade->expects($this->never())->method('writeStackTrace');

        new ConsoleReloadEventPublisher($output, $runFacade)->publishFailure($error);
    }

    public function test_an_error_of_the_running_code_is_printed_with_its_trace(): void
    {
        $output = new BufferedOutput();
        $error = new RuntimeException('boom');
        $runFacade = $this->createMock(RunFacadeInterface::class);
        $runFacade->expects($this->once())->method('writeStackTrace')->with($output, $error);
        $runFacade->expects($this->never())->method('writeLocatedException');

        new ConsoleReloadEventPublisher($output, $runFacade)->publishFailure($error);
    }
}
