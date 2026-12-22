<?php

declare(strict_types=1);

namespace Phel\Command\Application;

use Phel\Command\Domain\CommandExceptionWriterInterface;
use Phel\Command\Domain\ErrorLogInterface;
use Phel\Lang\ExceptionInfo;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\ExceptionPrinterInterface;
use Phel\Shared\Exceptions\Hint\ExceptionHintResolver;
use Phel\Shared\Parser\ReadModel\CodeSnippet;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Where a command's error text goes: the runtime error report from the
 * {@see RuntimeErrorReportFormatter} and the located-exception render from the
 * {@see ExceptionPrinterInterface} to the console, the full stack trace to the
 * {@see ErrorLogInterface}.
 *
 * @internal
 */
final readonly class CommandExceptionWriter implements CommandExceptionWriterInterface
{
    public function __construct(
        private ExceptionPrinterInterface $exceptionPrinter,
        private ErrorLogInterface $errorLog,
        private ExceptionHintResolver $hintResolver,
        private RuntimeErrorReportFormatter $reportFormatter,
    ) {}

    public function writeStackTrace(OutputInterface $output, Throwable $e, bool $showInternalFrames = false): void
    {
        $output->writeln($this->getRuntimeErrorReport($e, $showInternalFrames));
        $this->logStackTrace($e);
    }

    public function getRuntimeErrorReport(Throwable $e, bool $showInternalFrames = false): string
    {
        $compilerError = $this->compilerErrorIn($e);

        return $compilerError instanceof CompilerException
            ? $this->locatedReport($compilerError->getNestedException(), $compilerError->getCodeSnippet())
            : $this->reportFormatter->format($e, $showInternalFrames);
    }

    public function writeLocatedException(
        OutputInterface $output,
        AbstractLocatedException $e,
        CodeSnippet $codeSnippet,
    ): void {
        $output->writeln($this->locatedReport($e, $codeSnippet));
    }

    public function getExceptionString(AbstractLocatedException $e, CodeSnippet $codeSnippet): string
    {
        return $this->exceptionPrinter->getExceptionString($e, $codeSnippet);
    }

    public function getStackTraceString(Throwable $e): string
    {
        return $this->exceptionPrinter->getStackTraceString($e);
    }

    /**
     * The collapsed-trace marker promises the log holds the whole trace, so
     * every reporting path has to feed it, not only `writeStackTrace()`.
     */
    public function logStackTrace(Throwable $e): void
    {
        $this->errorLog->writeln($this->getStackTraceString($e));
    }

    private function locatedReport(AbstractLocatedException $e, CodeSnippet $codeSnippet): string
    {
        $hint = $this->hintResolver->hintFor($e);

        return $this->getExceptionString($e, $codeSnippet) . ($hint === null ? '' : PHP_EOL . 'hint: ' . $hint);
    }

    /**
     * A program can load a file that does not compile. The place in that file
     * helps, and the frames that lead to the compiler do not. An `ex-info` with
     * such a cause has a message of its own.
     */
    private function compilerErrorIn(Throwable $e): ?CompilerException
    {
        $error = $e instanceof CompilerException || $e instanceof ExceptionInfo ? $e : $e->getPrevious();

        return $error instanceof CompilerException ? $error : null;
    }
}
