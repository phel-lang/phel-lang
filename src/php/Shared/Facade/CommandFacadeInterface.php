<?php

declare(strict_types=1);

namespace Phel\Shared\Facade;

use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\ExceptionPrinterInterface;
use Phel\Shared\Exceptions\Hint\ExceptionHintResolver;
use Phel\Shared\Exceptions\RuntimeErrorDetails;
use Phel\Shared\Parser\ReadModel\CodeSnippet;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @phpstan-type CompiledFileLineMap array{filename: string, lines: array<int, int>}
 */
interface CommandFacadeInterface
{
    public function writeLocatedException(
        OutputInterface $output,
        AbstractLocatedException $locatedException,
        CodeSnippet $snippet,
    ): void;

    public function writeStackTrace(OutputInterface $output, Throwable $e, bool $showInternalFrames = false): void;

    /**
     * The report `writeStackTrace()` writes, for callers that own where the
     * text goes (the REPL and `phel eval` print to their own stream).
     */
    public function getRuntimeErrorReport(Throwable $e, bool $showInternalFrames = false): string;

    /**
     * The parts of that report, for callers with a layout of their own.
     */
    public function getRuntimeErrorDetails(Throwable $e): RuntimeErrorDetails;

    public function getExceptionString(AbstractLocatedException $e, CodeSnippet $codeSnippet): string;

    public function getStackTraceString(Throwable $e): string;

    /**
     * Appends the full, unfiltered trace to the error log the collapsed-trace
     * marker points at.
     */
    public function logStackTrace(Throwable $e): void;

    public function getExceptionPrinter(): ExceptionPrinterInterface;

    public function getExceptionHintResolver(): ExceptionHintResolver;

    /**
     * All src, tests, and vendor directories.
     *
     * @return list<string>
     */
    public function getAllPhelDirectories(): array;

    /**
     * @return list<string>
     */
    public function getSourceDirectories(): array;

    /**
     * Source directories configured by the user — excludes phel's own
     * bundled stdlib directory that is prepended for runtime namespace
     * resolution.
     *
     * @return list<string>
     */
    public function getProjectSourceDirectories(): array;

    /**
     * @return list<string>
     */
    public function getTestDirectories(): array;

    /**
     * @return list<string>
     */
    public function getVendorSourceDirectories(): array;

    /**
     * Relative path to the output directory result of the build command.
     */
    public function getOutputDirectory(): string;

    /**
     * @return array<string,mixed>
     */
    public function readPhelConfig(string $absolutePath): array;

    /**
     * Reports a PHP warning, notice or deprecation raised by compiled Phel
     * code at the `.phel` file and line, instead of the eval temp file or the
     * compiled cache. Installs a process-wide error handler.
     */
    public function reportWarningsAtPhelSource(): void;

    /**
     * Maps every mapped generated line of a compiled PHP file back to its Phel
     * source, for coverage reporting. Empty filename when no source map.
     *
     * @return CompiledFileLineMap
     */
    public function getCompiledFileLineMap(string $compiledFile): array;
}
