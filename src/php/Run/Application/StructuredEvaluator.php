<?php

declare(strict_types=1);

namespace Phel\Run\Application;

use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Evaluator\Exceptions\EvaluatedCodeException;
use Phel\Compiler\Domain\Parser\Exceptions\UnfinishedParserException;
use Phel\Run\Runtime\PromptNamespace;
use Phel\Shared\CompileOptions;
use Phel\Shared\Eval\EvalError;
use Phel\Shared\Eval\EvalResult;
use Phel\Shared\Eval\StackFrame;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\RuntimeErrorCodeResolver;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Throwable;

use function array_reverse;
use function explode;
use function ob_get_clean;
use function ob_start;

/**
 * @phpstan-import-type EnvironmentSnapshot from GlobalEnvironmentInterface
 *
 * @internal
 */
final readonly class StructuredEvaluator
{
    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
        private ?CommandFacadeInterface $commandFacade = null,
    ) {}

    public function eval(string $phelCode, CompileOptions $compileOptions): EvalResult
    {
        $env = $this->captureEnvironment();
        $snapshot = $env?->snapshot();

        ob_start();

        try {
            $result = $this->compilerFacade->eval($phelCode, $compileOptions);
            $output = (string) ob_get_clean();

            return EvalResult::success($result, $output);
        } catch (UnfinishedParserException) {
            $output = (string) ob_get_clean();
            $this->restoreIfNeeded($env, $snapshot);

            return EvalResult::incomplete($output);
        } catch (CompilerException $e) {
            $output = (string) ob_get_clean();
            $this->restoreIfNeeded($env, $snapshot);

            $nested = $e->getNestedException();
            $snippet = $e->getCodeSnippet();
            $startLoc = $nested->getStartLocation();
            $endLoc = $nested->getEndLocation();

            return EvalResult::failure(new EvalError(
                exceptionClass: array_reverse(explode('\\', $nested::class))[0],
                message: $nested->getMessage(),
                errorCode: $nested->getErrorCode()?->value,
                file: $startLoc?->getFile(),
                line: $startLoc?->getLine(),
                column: $startLoc?->getColumn(),
                endLine: $endLoc?->getLine(),
                endColumn: $endLoc?->getColumn(),
                codeSnippet: $snippet->getCode(),
                stackTrace: $nested->getTraceAsString(),
                phase: 'compile',
                frames: $this->extractFrames($nested),
            ), $output);
        } catch (CompiledCodeIsMalformedException $e) {
            $output = (string) ob_get_clean();
            $this->restoreIfNeeded($env, $snapshot);

            $prev = $e->getPrevious() instanceof Throwable ? $e->getPrevious() : $e;

            return EvalResult::failure($this->errorFromThrowable($prev, 'eval'), $output);
        } catch (Throwable $e) {
            $output = (string) ob_get_clean();
            $this->restoreIfNeeded($env, $snapshot);

            return EvalResult::failure($this->errorFromThrowable($e, 'runtime'), $output);
        } finally {
            PromptNamespace::goBack($compileOptions->getSource());
        }
    }

    /**
     * Builds an `EvalError` from a non-located throwable (eval/runtime phases).
     * Located compiler failures are handled inline because they additionally
     * carry source coordinates and a code snippet.
     */
    private function errorFromThrowable(Throwable $t, string $phase): EvalError
    {
        // Compiled code that throws arrives wrapped: report what it threw,
        // at the line of the evaluated source that led to it, not the wrapper.
        $thrown = $t instanceof EvaluatedCodeException ? $t->getOriginalException() : $t;
        [$file, $line] = $t instanceof EvaluatedCodeException
            ? $this->evaluatedCodeLocation($t, $thrown)
            : [$t->getFile(), $t->getLine()];

        return new EvalError(
            exceptionClass: array_reverse(explode('\\', $thrown::class))[0],
            message: $thrown->getMessage(),
            errorCode: RuntimeErrorCodeResolver::codeFor($t)?->value,
            file: $file,
            line: $line,
            column: null,
            endLine: null,
            endColumn: null,
            codeSnippet: null,
            stackTrace: $thrown->getTraceAsString(),
            phase: $phase,
            frames: $this->extractFrames($thrown),
        );
    }

    /**
     * The line of the evaluated code that led to the throw. A throw while a
     * required namespace loads has none: the source map of the compiled file
     * that threw then names the Phel file and line, as `phel run` reports it.
     *
     * @return array{string, ?int}
     */
    private function evaluatedCodeLocation(EvaluatedCodeException $wrapper, Throwable $thrown): array
    {
        $snippetLine = $wrapper->getSnippetLine();
        if ($snippetLine !== null || !$this->commandFacade instanceof CommandFacadeInterface) {
            return [$wrapper->getPhelFile(), $snippetLine];
        }

        $map = $this->commandFacade->getCompiledFileLineMap($thrown->getFile());
        $phelLine = $map['lines'][$thrown->getLine()] ?? null;
        if ($map['filename'] === '' || $phelLine === null) {
            return [$wrapper->getPhelFile(), null];
        }

        return [$map['filename'], $phelLine];
    }

    /**
     * @return list<StackFrame>
     */
    private function extractFrames(Throwable $e): array
    {
        $frames = [];

        /** @var array{file?: string, line?: int, class?: string, function?: string} $entry */
        foreach ($e->getTrace() as $entry) {
            $file = $entry['file'] ?? null;
            $line = $entry['line'] ?? null;
            if ($file === null) {
                continue;
            }

            if ($line === null) {
                continue;
            }

            $frames[] = new StackFrame(
                file: $file,
                line: $line,
                class: $entry['class'] ?? null,
                function: $entry['function'] ?? null,
            );
        }

        return $frames;
    }

    private function captureEnvironment(): ?GlobalEnvironmentInterface
    {
        return $this->compilerFacade->isGlobalEnvironmentInitialized()
            ? $this->compilerFacade->getGlobalEnvironment()
            : null;
    }

    /**
     * @param EnvironmentSnapshot|null $snapshot
     */
    private function restoreIfNeeded(?GlobalEnvironmentInterface $env, ?array $snapshot): void
    {
        if ($env instanceof GlobalEnvironmentInterface && $snapshot !== null) {
            $env->restore($snapshot);
        }
    }
}
