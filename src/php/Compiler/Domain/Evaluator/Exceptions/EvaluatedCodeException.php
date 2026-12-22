<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Evaluator\Exceptions;

use Gacela\Framework\Attribute\PublicApi;
use Phel\Shared\SourceMap\InlineSourceMapComments;
use Phel\Shared\SourceMap\SourceMapConsumer;
use RuntimeException;
use Throwable;

use function explode;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Wraps a Throwable raised while running compiled Phel code via eval().
 * Carries the original Phel source location resolved through the embedded source map,
 * so error reporting can point to the user's `.phel` line instead of the eval'd code.
 *
 * @internal
 */
#[PublicApi]
final class EvaluatedCodeException extends RuntimeException
{
    private function __construct(
        Throwable $original,
        private readonly string $phelFile,
        private readonly int $phelLine,
        private readonly ?int $snippetLine,
    ) {
        parent::__construct($original->getMessage(), 0, $original);
    }

    public static function fromThrowableAndCompiledCode(
        Throwable $original,
        string $compiledCode,
        int $headerOffset = 0,
    ): self {
        [$file, $line] = self::extractSourceLocation($compiledCode, $original->getLine() - $headerOffset);

        return new self($original, $file, $line, self::snippetLine($original, $compiledCode, $headerOffset));
    }

    public function getPhelFile(): string
    {
        return $this->phelFile;
    }

    public function getPhelLine(): int
    {
        return $this->phelLine;
    }

    /**
     * The line, in the evaluated source, of the frame that belongs to it:
     * where the throw is when it sits in that source, else the call that
     * led out of it, such as `(f)` for a throw inside `f`'s body defined
     * elsewhere. Null when the source map does not cover that frame.
     * `getPhelLine()` maps the throw site through this source's map even
     * when the throw is in other code, so it can name an unrelated line.
     */
    public function getSnippetLine(): ?int
    {
        return $this->snippetLine;
    }

    public function getOriginalException(): Throwable
    {
        $previous = $this->getPrevious();

        return $previous ?? $this;
    }

    /**
     * The innermost `eval()` frame runs this code. When it is the first
     * frame the throw is in this code; otherwise the frame above it is the
     * call this code made.
     */
    private static function snippetLine(Throwable $original, string $compiledCode, int $headerOffset): ?int
    {
        $trace = $original->getTrace();
        foreach ($trace as $index => $frame) {
            // PHP always sets `function`, but Psalm's stub marks it optional
            // and PHPStan's required (as in `TextExceptionPrinter`).
            // @phpstan-ignore nullCoalesce.offset
            if (($frame['function'] ?? null) !== 'eval' || isset($frame['class'])) {
                continue;
            }

            $line = $index === 0 ? $original->getLine() : ($trace[$index - 1]['line'] ?? null);

            return $line === null ? null : self::mappedLine($compiledCode, $line - $headerOffset);
        }

        return null;
    }

    private static function mappedLine(string $compiledCode, int $generatedLine): ?int
    {
        $sourceMapComment = explode("\n", $compiledCode, 3)[1] ?? '';
        if (!str_starts_with($sourceMapComment, InlineSourceMapComments::MAPPINGS_PREFIX)) {
            return null;
        }

        $mappings = trim(substr($sourceMapComment, strlen(InlineSourceMapComments::MAPPINGS_PREFIX)));

        return $mappings === '' ? null : new SourceMapConsumer(';;' . $mappings)->getOriginalLine($generatedLine);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function extractSourceLocation(string $compiledCode, int $generatedLine): array
    {
        $file = InlineSourceMapComments::parseFilenameComment(explode("\n", $compiledCode, 2)[0]) ?? 'string';

        // The two metadata comment lines sit above the generated code, so the
        // `;;` padding in `mappedLine()` shifts the mapping by two lines and
        // lets the consumer take raw eval line numbers directly.
        return [$file, self::mappedLine($compiledCode, $generatedLine) ?? $generatedLine];
    }
}
