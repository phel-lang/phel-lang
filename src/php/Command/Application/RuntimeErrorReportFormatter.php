<?php

declare(strict_types=1);

namespace Phel\Command\Application;

use Phel\Command\Domain\Exceptions\AnchorFrame;
use Phel\Command\Domain\Exceptions\EvaluatedCodeLocation;
use Phel\Command\Domain\Exceptions\Extractor\FilePositionExtractorInterface;
use Phel\Command\Domain\Exceptions\Extractor\ReadModel\FilePosition;
use Phel\Command\Domain\Exceptions\InternalPathDetector;
use Phel\Command\Domain\Exceptions\RuntimeArityMessage;
use Phel\Compiler\Domain\Evaluator\Exceptions\EvaluatedCodeException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\ExceptionInfo;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Exceptions\ExceptionPrinterInterface;
use Phel\Shared\Exceptions\Hint\ExceptionHintResolver;
use Phel\Shared\Exceptions\Hint\PhpArrayArgumentHint;
use Phel\Shared\Exceptions\RuntimeErrorCodeResolver;
use Phel\Shared\Exceptions\RuntimeErrorDetails;
use Phel\Shared\PathContainment;
use Phel\Shared\Printer\PrinterInterface;
use Throwable;

use function array_keys;
use function count;
use function getcwd;
use function implode;
use function is_array;
use function is_string;
use function mb_strcut;
use function preg_replace;
use function preg_replace_callback;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sprintf;
use function str_ends_with;
use function strlen;
use function trim;

use const COUNT_RECURSIVE;
use const PHP_EOL;

/**
 * The one report every uncaught runtime error gets, whichever command reports
 * it (`phel run`, `phel eval`, the REPL):
 *
 *     [<error code>] <message>
 *       at <the innermost frame of the user's own code>
 *       data: <the map of an uncaught ex-info>
 *     <the user-visible frames>
 *        ... N internal frames (<the way out>)
 *     hint: <when one matches>
 *
 * Every section but the message and the `at` line is optional, and the order
 * never changes: three commands used to print three layouts of the same
 * failure, so a reader could not learn one shape (#3264).
 *
 * @internal
 */
final readonly class RuntimeErrorReportFormatter
{
    private const int MAX_LOCATIONS = 5;

    private const int MAX_DATA_LENGTH = 1000;

    public function __construct(
        private ExceptionPrinterInterface $exceptionPrinter,
        private FilePositionExtractorInterface $filePositionExtractor,
        private InternalPathDetector $internalPathDetector,
        private ExceptionHintResolver $hintResolver,
        private PrinterInterface $printer,
        private RuntimeArityMessage $arityMessage,
        private string $staleOutputHint,
    ) {}

    public function format(Throwable $e, bool $showInternalFrames = false): string
    {
        $cause = $this->rootCause($e);
        $anchor = $this->anchorFrame($cause);

        $sections = [
            $this->messageLine($cause),
            $this->anchorLine($anchor),
        ];

        $data = $this->data($e);
        if ($data !== null) {
            $sections[] = '  data: ' . $data;
        }

        $trace = rtrim($this->exceptionPrinter->getUserFacingTraceString($cause, $showInternalFrames));
        if ($trace !== '') {
            $sections[] = $trace;
        }

        $hint = $this->hint($e, $anchor);
        if ($hint !== null) {
            $sections[] = 'hint: ' . $hint;
        }

        return implode(PHP_EOL, $sections);
    }

    /**
     * Unlike the report, it is about the exception as thrown: an exception with
     * a cause of its own keeps its message, and takes no code or hint from the
     * cause.
     */
    public function details(Throwable $e): RuntimeErrorDetails
    {
        $thrown = $e instanceof EvaluatedCodeException ? $e->getOriginalException() : $e;
        $hasCause = $thrown->getPrevious() instanceof Throwable;
        $data = $this->data($thrown);
        if ($data !== null && strlen($data) > self::MAX_DATA_LENGTH) {
            $data = mb_strcut($data, 0, self::MAX_DATA_LENGTH, 'UTF-8') . '...';
        }

        return new RuntimeErrorDetails(
            $hasCause && $thrown->getMessage() !== '' ? $thrown->getMessage() : $this->messageLine($thrown),
            $this->userCodeLocations($thrown),
            $data,
            $hasCause ? null : $this->hintResolver->hintFor($thrown),
        );
    }

    /**
     * The exception the report is about. A compiled-code wrapper carries the
     * real one in its previous slot, but `(ex-info msg data cause)` puts the
     * cause there too, and unwrapping that one would report the cause under
     * the `ex-info`'s own data map.
     */
    private function rootCause(Throwable $e): Throwable
    {
        if ($e instanceof ExceptionInfo) {
            return $e;
        }

        return $e->getPrevious() ?? $e;
    }

    private function messageLine(Throwable $cause): string
    {
        $message = $this->arityMessage->rewrite($cause) ?? $cause->getMessage();
        if ($message === '') {
            return $this->errorCodePrefix($cause) . '*no message*';
        }

        // PHP names the evaluator's temp path and an eval line number in the
        // messages it raises itself, neither of which the user can open.
        $cleaned = preg_replace('/ in [^\s]+\(\d+\)\s*:\s*eval\(\)\'d code on line \d+/', '', $message) ?? $message;
        $cleaned = preg_replace_callback(
            '/, called in (\S+) on line (\d+)$/',
            fn(array $m): string => $this->calledInTail($m[0], $m[1], (int) $m[2]),
            $cleaned,
        ) ?? $cleaned;

        return $this->errorCodePrefix($cause) . trim($cleaned);
    }

    /**
     * PHP names the file that made a call with a bad argument. When that is
     * the eval temp file or the compiled cache, the source map names the Phel
     * source instead, and with no source map the tail is dropped.
     */
    private function calledInTail(string $tail, string $file, int $line): string
    {
        if (!$this->internalPathDetector->isInternalArtifact($file)) {
            return $tail;
        }

        $position = $this->filePositionExtractor->getOriginal($file, $line);
        if ($position->filename() === $file) {
            return '';
        }

        return sprintf(', called in %s on line %d', $position->filename(), $position->line());
    }

    /**
     * The searchable identifier the message opens with, so a runtime failure
     * carries the same `[PHELxxx]` a compile error does and `phel explain`
     * has something to look up. An exception Phel does not recognise, a user's
     * own `ex-info` included, stays uncoded rather than being mislabelled.
     */
    private function errorCodePrefix(Throwable $cause): string
    {
        $code = $cause instanceof AbstractLocatedException
            ? $cause->getErrorCode()
            : RuntimeErrorCodeResolver::codeFor($cause);

        return $code instanceof ErrorCode ? sprintf('[%s] ', $code->value) : '';
    }

    /**
     * Names the location to go and look at, mapping the compiled PHP file and
     * line back to their Phel source through the source map when there is one.
     *
     * When the source map resolves to a different file, the original location
     * is shown alongside the compiled one, unless that compiled file is an
     * internal artifact (the eval temp file, the compiled cache), which means
     * nothing to a Phel user. A persistent build artifact under `out/` still
     * names its compiled file, which is what diagnosing a stale build needs.
     */
    private function anchorLine(AnchorFrame $anchor): string
    {
        if ($anchor->isReplInput()) {
            return '  at ' . EvaluatedCodeLocation::LABEL;
        }

        if (!$anchor->isMapped()) {
            return sprintf('  at %s:%d', $anchor->compiledFile, $anchor->compiledLine);
        }

        if ($this->internalPathDetector->isInternalArtifact($anchor->compiledFile)) {
            return sprintf('  at %s:%d', $anchor->position->filename(), $anchor->position->line());
        }

        return sprintf(
            '  at %s:%d (compiled: %s:%d)',
            $anchor->position->filename(),
            $anchor->position->line(),
            $anchor->compiledFile,
            $anchor->compiledLine,
        );
    }

    /**
     * The frame the `at` line points at: the throw site when it belongs to the
     * user, otherwise the innermost frame that does, be it a file of their own
     * project or what they typed at the prompt. An error raised inside the core
     * library names the caller rather than the core source, which is no place
     * for the user to act on (#3260). With no frame of the user's own, the
     * innermost Phel frame stands in, and the throw site is the last resort.
     */
    private function anchorFrame(Throwable $cause): AnchorFrame
    {
        $file = $cause->getFile();
        $line = $cause->getLine();
        $position = $this->filePositionExtractor->getOriginal($file, $line);

        // PHP parameter TypeErrors name the declaration rather than the Phel caller.
        if (!$this->isInternalPosition($position) && !new PhpArrayArgumentHint()->appliesTo($cause)) {
            return new AnchorFrame($position, $file, $line);
        }

        $innermostPhelFrame = null;

        foreach ($cause->getTrace() as $frame) {
            $frameFile = $frame['file'] ?? null;
            if (!is_string($frameFile)) {
                continue;
            }

            $frameLine = $frame['line'] ?? 0;
            $framePosition = $this->filePositionExtractor->getOriginal($frameFile, $frameLine);

            if ($this->isUserCode($framePosition)) {
                return new AnchorFrame($framePosition, $frameFile, $frameLine);
            }

            if (!$innermostPhelFrame instanceof AnchorFrame && str_ends_with($framePosition->filename(), '.phel')) {
                $innermostPhelFrame = new AnchorFrame($framePosition, $frameFile, $frameLine);
            }
        }

        return $innermostPhelFrame ?? new AnchorFrame($position, $file, $line);
    }

    /**
     * A value's own `__toString` can throw, a closed handle has no printed form
     * and a PHP array that holds itself never ends. The report must survive all.
     *
     * @param PersistentMapInterface<mixed, mixed> $data
     */
    private function printData(PersistentMapInterface $data): string
    {
        foreach ($data as $value) {
            if (is_array($value) && $this->holdsItself($value)) {
                return '#<unprintable: an array that contains itself>';
            }
        }

        try {
            return $this->printer->print($data);
        } catch (Throwable $throwable) {
            return '#<unprintable: ' . $throwable::class . '>';
        }
    }

    /**
     * @param array<array-key, mixed> $array
     */
    private function holdsItself(array $array): bool
    {
        $recursive = false;
        set_error_handler(static function () use (&$recursive): bool {
            $recursive = true;

            return true;
        });

        try {
            $elements = count($array, COUNT_RECURSIVE);
        } finally {
            restore_error_handler();
        }

        return $recursive && $elements > 0;
    }

    /**
     * Where the error passed through the user's own files, innermost first.
     * Each line counts once, so a recursion does not fill the list.
     *
     * @return list<string>
     */
    private function userCodeLocations(Throwable $thrown): array
    {
        $locations = [];
        $seen = [];
        foreach ([['file' => $thrown->getFile(), 'line' => $thrown->getLine()], ...$thrown->getTrace()] as $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? 0;
            if (!is_string($file) || isset($seen[$file . ':' . $line])) {
                continue;
            }

            $seen[$file . ':' . $line] = true;
            $position = $this->filePositionExtractor->getOriginal($file, $line);
            if (!str_ends_with($position->filename(), '.phel')
                || $this->isInternalPosition($position)
                || $this->isInstalledPackage($position->filename())
            ) {
                continue;
            }

            $locations[sprintf('%s:%d', $position->filename(), $position->line())] = true;
            if (count($locations) === self::MAX_LOCATIONS) {
                break;
            }
        }

        return array_keys($locations);
    }

    private function isInstalledPackage(string $file): bool
    {
        return new PathContainment()->isUnder($file, (getcwd() ?: '.') . '/vendor');
    }

    /**
     * A file of the user's own project, or the prompt they typed the form at:
     * the two places a Phel user can act on.
     */
    private function isUserCode(FilePosition $position): bool
    {
        if (EvaluatedCodeLocation::matches($position->filename())) {
            return true;
        }

        return str_ends_with($position->filename(), '.phel') && !$this->isInternalPosition($position);
    }

    private function isInternalPosition(FilePosition $position): bool
    {
        return $this->internalPathDetector->isInternalSource($position->filename());
    }

    /**
     * The data map carried by an `ex-info`, which otherwise has to be
     * inferred from the arguments of an `ex-info` frame in the trace.
     */
    private function data(Throwable $e): ?string
    {
        for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof ExceptionInfo && count($current->getData()) > 0) {
                return $this->printData($current->getData());
            }
        }

        return null;
    }

    /**
     * An actionable hint (undefined symbol, wrong arity, not callable, ...)
     * when one applies, and otherwise the stale-output recovery hint when the
     * report anchors on generated PHP with no Phel source left to map it back.
     */
    private function hint(Throwable $e, AnchorFrame $anchor): ?string
    {
        $hint = $this->hintResolver->hintFor($e);
        if ($hint !== null) {
            return $hint;
        }

        $isUnmappedGeneratedPhp = !$anchor->isMapped()
            && str_ends_with($anchor->compiledFile, '.php')
            && !$this->isInternalPosition($anchor->position);

        return $isUnmappedGeneratedPhp ? $this->staleOutputHint : null;
    }
}
