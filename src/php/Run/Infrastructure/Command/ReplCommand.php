<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel;
use Phel\Compiler\Domain\Parser\Exceptions\UnfinishedParserException;
use Phel\Run\Domain\Repl\ExitException;
use Phel\Run\Domain\Repl\InputResult;
use Phel\Run\Domain\Repl\ReplCommandIoInterface;
use Phel\Run\Domain\Repl\ReplHistory;
use Phel\Run\Domain\Repl\ReplPrompt;
use Phel\Run\RunConfig;
use Phel\Run\RunFacade;
use Phel\Run\RunFactory;
use Phel\Run\Runtime\PromptNamespace;
use Phel\Shared\ColorStyleInterface;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Printer\PrinterInterface;
use Phel\Shared\ReplConstants;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_reverse;
use function count;
use function explode;
use function sprintf;

/**
 * @method RunFacade  getFacade()
 * @method RunFactory getFactory()
 * @method RunConfig  getConfig()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: RunFacade::class)]
#[ServiceMap(method: 'getFactory', className: RunFactory::class)]
#[ServiceMap(method: 'getConfig', className: RunConfig::class)]
final class ReplCommand extends Command
{
    use ServiceResolverAwareTrait;

    private const string ENABLE_BRACKETED_PASTE = "\e[?2004h";

    private const string DISABLE_BRACKETED_PASTE = "\e[?2004l";

    private const string EXIT_REPL = 'exit';

    // Matched here rather than defined in phel\core: the surface frozen by
    // docs/spec/language-surface.md has no `exit`. `(exit 2)` exits with status 2.
    private const string EXIT_PATTERN = '/^(?:exit|quit|\(\s*(?:exit|quit)(?:\s+(\d+))?\s*\))$/';

    private InputResult $previousResult;

    private readonly ReplCommandIoInterface $io;

    private readonly ColorStyleInterface $style;

    private readonly PrinterInterface $printer;

    private readonly CompilerFacadeInterface $compilerFacade;

    private readonly ReplPrompt $prompt;

    private ?ReplHistory $history = null;

    private ?string $replStartupFile = null;

    /** @var list<string> */
    private array $inputBuffer = [];

    private int $lineNumber = 1;

    private bool $showInternalFrames = false;

    public function __construct()
    {
        parent::__construct('repl');

        $this->previousResult = InputResult::empty();
        $this->io = $this->getFactory()->createReplCommandIo();
        $this->style = $this->getFactory()->createColorStyle();
        $this->printer = $this->getFactory()->createPrinter();
        $this->compilerFacade = $this->getFactory()->getCompilerFacade();
        $this->prompt = $this->getFactory()->createReplPrompt();
    }

    /**
     * @internal for testing purposes
     */
    public function setReplStartupFile(string $replStartupFile): self
    {
        $this->replStartupFile = $replStartupFile;

        return $this;
    }

    protected function configure(): void
    {
        $this->setDescription('Start a Repl')
            ->setHelp(<<<'HELP'
Starts an interactive Phel REPL with history, completion, and *1/*2/*3/*e.

<info>Example:</info>
  <comment>phel repl</comment>
HELP);

        StackTraceOption::addTo($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->showInternalFrames = StackTraceOption::isEnabled($input);
        $this->replStartupFile = $this->getReplStartupFile();

        $this->io->readHistory();

        $this->io->writeln($this->style->yellow(
            sprintf('Welcome to the Phel Repl (%s)', $this->getFacade()->getVersion()),
        ));

        $this->io->writeln('Type (exit) or press Ctrl-D to exit.');

        try {
            Phel::setupRuntimeArgs('repl', []);

            $this->getFacade()->loadPhelNamespaces($this->replStartupFile);
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::REPL_MODE, true);
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
            $this->registerDefaultTap();

            $history = $this->getFactory()->createReplHistory();
            $this->history = $history;
            $history->register();

            return $this->loopReadLineAndAnalyze();
        } catch (Throwable $throwable) {
            $this->io->writeReplError($throwable, $this->showInternalFrames);
            return self::FAILURE;
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::REPL_MODE, false);
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, false);
        }
    }

    private function getReplStartupFile(): string
    {
        return $this->replStartupFile ?? $this->getConfig()->getReplStartupFile();
    }

    /**
     * Registers `phel.repl/print-tap` so `(tap> x)` output is visible in the
     * REPL out of the box. Skipped when the startup file did not define it
     * (a custom startup ns can register its own tap instead). Detachable at
     * the prompt via `(remove-tap print-tap)`.
     */
    private function registerDefaultTap(): void
    {
        if (Phel::getDefinition('phel.repl', 'print-tap') === null) {
            return;
        }

        $this->getFacade()->eval('(phel.core/add-tap phel.repl/print-tap)', new CompileOptions());
    }

    private function loopReadLineAndAnalyze(): int
    {
        $status = self::SUCCESS;

        while (true) {
            try {
                $this->addLineFromPromptToBuffer();
                $this->checkExitInputBuffer();
                $this->analyzeInputBuffer();
            } catch (ExitException $exitException) {
                $status = $exitException->status();
                break;
            } catch (Throwable $e) {
                $this->inputBuffer = [];
                $this->io->writeReplError($e, $this->showInternalFrames);
            }
        }

        $this->io->writeln($this->style->yellow('Bye!'));

        return $status;
    }

    private function addLineFromPromptToBuffer(): void
    {
        if ($this->io->isBracketedPasteSupported()) {
            $this->io->write(self::ENABLE_BRACKETED_PASTE);
        }

        $isInitialInput = $this->inputBuffer === [];
        $prompt = $isInitialInput
            ? $this->prompt->initial($this->lineNumber)
            : $this->prompt->continuation($this->lineNumber);
        $input = $this->io->readline($prompt);

        if ($this->io->isBracketedPasteSupported()) {
            $this->io->write(self::DISABLE_BRACKETED_PASTE);
        }

        ++$this->lineNumber;

        if ($input === null && $isInitialInput) {
            // Ctrl+D will exit the repl
            $this->inputBuffer[] = self::EXIT_REPL;
        } elseif ($input === null) {
            // Ctrl+D will empty the buffer
            $this->inputBuffer = [];
            $this->io->writeln();
        } else {
            $this->inputBuffer[] = $input;
        }
    }

    /**
     * @throws ExitException
     */
    private function checkExitInputBuffer(): void
    {
        $firstInput = trim($this->inputBuffer[0] ?? '');

        if (preg_match(self::EXIT_PATTERN, $firstInput, $matches) === 1) {
            throw ExitException::fromRepl(isset($matches[1]) ? (int) $matches[1] : 0);
        }
    }

    private function analyzeInputBuffer(): void
    {
        if ($this->inputBuffer === []) {
            return;
        }

        $rawInput = implode(PHP_EOL, $this->inputBuffer);
        if (!$this->compilerFacade->hasBalancedParentheses($rawInput)) {
            return;
        }

        $fullInput = $this->previousResult->readBuffer($this->inputBuffer);

        $options = new CompileOptions()
            ->setStartingLine($this->lineNumber - count($this->inputBuffer));

        try {
            $result = $this->evaluate($fullInput, $options);
            $this->previousResult = InputResult::fromAny($result);
            $this->history?->recordResult($result);

            $this->addHistory($fullInput);
            $this->io->writeln($this->printer->print($result));

            $this->inputBuffer = [];
        } catch (UnfinishedParserException) {
            // The input is valid but more input is missing to finish the parsing.
        } catch (CompiledCodeIsMalformedException $e) {
            if ($e->getPrevious() instanceof Throwable) {
                $e = $e->getPrevious();
            }

            $this->history?->recordException($e);
            $exceptionClass = array_reverse(explode('\\', $e::class))[0];
            $this->io->writeln(
                sprintf(
                    '%s: %s',
                    $this->style->red($exceptionClass),
                    $e->getMessage() !== '' ? $e->getMessage() : '*no message*',
                ),
            );
            $this->addHistory($fullInput);
            $this->inputBuffer = [];
        } catch (CompilerException $e) {
            $this->history?->recordException($e->getNestedException());
            $this->io->writeLocatedException($e->getNestedException(), $e->getCodeSnippet());
            $this->addHistory($fullInput);
            $this->inputBuffer = [];
        } catch (Throwable $e) {
            $this->history?->recordException($e);
            $this->io->writeReplError($e, $this->showInternalFrames);
            $this->addHistory($fullInput);
            $this->inputBuffer = [];
        }
    }

    private function evaluate(string $input, CompileOptions $options): mixed
    {
        $environment = $this->compilerFacade->getGlobalEnvironment();
        $here = PromptNamespace::here($environment);
        try {
            $result = $this->getFacade()->eval($input, $options);
        } catch (Throwable $throwable) {
            PromptNamespace::backTo($here, $environment);

            throw $throwable;
        }

        PromptNamespace::goBack($options->getSource());

        return $result;
    }

    private function addHistory(string $input): void
    {
        if ($input !== '') {
            $this->io->addHistory($input);
        }
    }
}
