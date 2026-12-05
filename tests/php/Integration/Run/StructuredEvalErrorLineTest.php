<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run;

use Phel;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Symbol;
use Phel\Run\RunFacade;
use Phel\Shared\CompileOptions;
use Phel\Shared\Eval\EvalError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * A runtime error from structured eval (nREPL, MCP `eval`) names the line of
 * the evaluated source that led to it: the throw itself, or the call out of
 * the source when the throw is in a function body.
 */
final class StructuredEvalErrorLineTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideSnippets(): iterable
    {
        yield 'throw at the top level' => ["(+ 1 2)\n(throw (InvalidArgumentException. \"top\"))", 'InvalidArgumentException', 2];
        yield 'throw inside a function body' => ["(ns app)\n(defn f []\n  (throw (InvalidArgumentException. \"bad\")))\n\n(f)", 'InvalidArgumentException', 5];
        yield 'division inside a function body' => ["(defn g [a]\n  (/ a 0))\n(g 1)", 'DivisionByZeroError', 3];
    }

    #[DataProvider('provideSnippets')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_the_error_line_is_in_the_evaluated_source(string $code, string $exceptionClass, int $line): void
    {
        Phel::bootstrap(__DIR__);
        Phel::clear();
        Symbol::resetGen();
        GlobalEnvironmentSingleton::initializeNew();
        $run = new RunFacade();
        $run->loadPhelNamespaces();

        $error = $run->structuredEval($code, new CompileOptions()->setStartingLine(1))->error;

        self::assertInstanceOf(EvalError::class, $error);
        self::assertSame($exceptionClass, $error->exceptionClass);
        self::assertSame('runtime', $error->phase);
        self::assertSame($line, $error->line);
    }
}
