<?php

declare(strict_types=1);

namespace Phel\Command;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Config\ConfigReader\PhpConfigReader;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Command\Application\CommandExceptionWriter;
use Phel\Command\Application\DirectoryFinder;
use Phel\Command\Application\RuntimeErrorReportFormatter;
use Phel\Command\Application\TextExceptionPrinter;
use Phel\Command\Domain\CommandExceptionWriterInterface;
use Phel\Command\Domain\ErrorLogInterface;
use Phel\Command\Domain\Exceptions\CompiledFnName;
use Phel\Command\Domain\Exceptions\ExceptionArgsPrinter;
use Phel\Command\Domain\Exceptions\Extractor\FilePositionExtractor;
use Phel\Command\Domain\Exceptions\InternalPathDetector;
use Phel\Command\Domain\Exceptions\RuntimeArityMessage;
use Phel\Command\Domain\Finder\DirectoryFinderInterface;
use Phel\Command\Domain\Finder\VendorDirectoriesFinderInterface;
use Phel\Command\Infrastructure\ComposerVendorDirectoriesFinder;
use Phel\Command\Infrastructure\ErrorLog;
use Phel\Command\Infrastructure\SourceMapExtractor;
use Phel\Shared\Exceptions\ExceptionPrinterInterface;
use Phel\Shared\Exceptions\Hint\ArgumentCountHint;
use Phel\Shared\Exceptions\Hint\ClassNotFoundHint;
use Phel\Shared\Exceptions\Hint\ExceptionHintInterface;
use Phel\Shared\Exceptions\Hint\ExceptionHintResolver;
use Phel\Shared\Exceptions\Hint\MissingLibraryHint;
use Phel\Shared\Exceptions\Hint\MissingNsFormHint;
use Phel\Shared\Exceptions\Hint\NotCallableHint;
use Phel\Shared\Exceptions\Hint\PhpArrayArgumentHint;
use Phel\Shared\Exceptions\Hint\UndefinedSymbolHint;
use Phel\Shared\Exceptions\SourceMappedErrorHandler;
use Phel\Shared\Munge;
use Phel\Shared\NoColor;
use Phel\Shared\Printer\Printer;
use Phel\Shared\ScalarCoercion;

use function array_key_exists;
use function basename;
use function implode;

/**
 * @extends AbstractFactory<CommandConfig>
 *
 * @internal
 */
#[ServiceMap(method: 'getConfig', className: CommandConfig::class)]
final class CommandFactory extends AbstractFactory
{
    private const int MAX_REPORTED_VALUES = 2000;

    public function createCommandExceptionWriter(): CommandExceptionWriterInterface
    {
        return new CommandExceptionWriter(
            $this->createExceptionPrinter(),
            $this->createErrorLog(),
            $this->createExceptionHintResolver(),
            $this->createRuntimeErrorReportFormatter(),
        );
    }

    /**
     * The mapping is built on the first warning, not at startup, so a command
     * that raises none never pays for it. Each position is looked up once per
     * process: a warning in a loop would otherwise decode the source map on
     * every pass.
     */
    public function createSourceMappedErrorHandler(): SourceMappedErrorHandler
    {
        $detector = null;
        $extractor = null;
        /** @var array<string, array{0: string, 1: int}|null> $positions */
        $positions = [];

        return new SourceMappedErrorHandler(function (string $file, int $line) use (&$detector, &$extractor, &$positions): ?array {
            $key = $file . ':' . $line;
            if (array_key_exists($key, $positions)) {
                return $positions[$key];
            }

            $detector ??= $this->createInternalPathDetector();
            if (!$detector->isInternalArtifact($file)) {
                return $positions[$key] = null;
            }

            $extractor ??= $this->createFilePositionExtractor();
            $position = $extractor->getOriginal($file, $line);

            return $positions[$key] = $position->filename() === $file
                ? null
                : [$position->filename(), $position->line()];
        });
    }

    public function createRuntimeErrorReportFormatter(): RuntimeErrorReportFormatter
    {
        $vendorDir = $this->getConfig()->getVendorDir();

        return new RuntimeErrorReportFormatter(
            $this->createExceptionPrinter(),
            $this->createFilePositionExtractor(),
            $this->createInternalPathDetector(),
            $this->createExceptionHintResolver(),
            new Printer(readable: true, realizedOnly: true, maxValues: self::MAX_REPORTED_VALUES),
            new RuntimeArityMessage(new CompiledFnName(new Munge())),
            $this->getConfig()->getStaleOutputHint(),
            $vendorDir === '' ? '' : $this->getConfig()->getAppRootDir() . '/' . $vendorDir,
        );
    }

    public function createExceptionHintResolver(): ExceptionHintResolver
    {
        return new ExceptionHintResolver($this->createExceptionHints());
    }

    /**
     * @return list<ExceptionHintInterface>
     */
    public function createExceptionHints(): array
    {
        return [
            new MissingNsFormHint(),
            new NotCallableHint(),
            new ArgumentCountHint(),
            new PhpArrayArgumentHint(),
            new UndefinedSymbolHint(),
            new ClassNotFoundHint(),
            new MissingLibraryHint(),
        ];
    }

    public function createExceptionPrinter(): ExceptionPrinterInterface
    {
        return new TextExceptionPrinter(
            new ExceptionArgsPrinter(new Printer(readable: true, realizedOnly: true, maxValues: self::MAX_REPORTED_VALUES)),
            NoColor::style(),
            new CompiledFnName(new Munge()),
            $this->createFilePositionExtractor(),
            $this->createErrorLog(),
            $this->getConfig()->getCollapsedTraceHint(),
        );
    }

    public function createErrorLog(): ErrorLogInterface
    {
        return new ErrorLog(
            $this->getConfig()->getErrorLogFile(),
            $this->currentCommandLine(),
        );
    }

    public function createFilePositionExtractor(): FilePositionExtractor
    {
        return new FilePositionExtractor(new SourceMapExtractor());
    }

    public function createDirectoryFinder(): DirectoryFinderInterface
    {
        return new DirectoryFinder(
            $this->getConfig()->getAppRootDir(),
            $this->getConfig()->getCodeDirs(),
            $this->createComposerVendorDirectoriesFinder(),
        );
    }

    public function getPhpConfigReader(): PhpConfigReader
    {
        /** @var PhpConfigReader $reader */
        $reader = $this->getProvidedDependency(CommandProvider::PHP_CONFIG_READER);

        return $reader;
    }

    /**
     * Names the run that produced a log entry. `basename()` so `bin/phel`,
     * `vendor/bin/phel` and a global install all read as `phel`.
     */
    private function currentCommandLine(): string
    {
        $argv = ScalarCoercion::toStringList($_SERVER['argv'] ?? null);
        if ($argv === []) {
            return PHP_SAPI;
        }

        $argv[0] = basename($argv[0]);

        return implode(' ', $argv);
    }

    private function createInternalPathDetector(): InternalPathDetector
    {
        return new InternalPathDetector(
            $this->getConfig()->getPhelInternalSrcDir(),
            $this->getConfig()->getCacheDir(),
        );
    }

    private function createComposerVendorDirectoriesFinder(): VendorDirectoriesFinderInterface
    {
        return new ComposerVendorDirectoriesFinder(
            $this->getConfig()->getAppRootDir() . '/' . $this->getConfig()->getVendorDir(),
            $this->getPhpConfigReader(),
        );
    }
}
