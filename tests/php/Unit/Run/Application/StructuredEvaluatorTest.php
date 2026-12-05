<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application;

use DivisionByZeroError;
use InvalidArgumentException;
use ParseError;
use Phel;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Evaluator\Exceptions\EvaluatedCodeException;
use Phel\Compiler\Domain\Parser\Exceptions\UnfinishedParserException;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Run\Application\StructuredEvaluator;
use Phel\Shared\CompileOptions;
use Phel\Shared\Eval\EvalResult;
use Phel\Shared\Eval\StackFrame;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\Token;
use Phel\Shared\Parser\ReadModel\CodeSnippet;
use PhelTest\Support\Fixtures\PhpInterop\ArrayArgumentFixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TypeError;

final class StructuredEvaluatorTest extends TestCase
{
    protected function setUp(): void
    {
        GlobalEnvironmentSingleton::reset();
    }

    public function test_php_array_argument_error_keeps_the_structured_error_contract(): void
    {
        try {
            new ArrayArgumentFixture()->takeOptions(Phel::map('x', 1));
            self::fail('The PHP call must reject a Phel map.');
        } catch (TypeError $typeError) {
            $facade = $this->compilerFacadeMock();
            $facade->method('eval')->willThrowException($typeError);
            $result = $this->eval($facade, '(php/array_keys {})');
            self::assertFalse($result->success);
            self::assertSame('', $result->output);
            self::assertNotNull($result->error);
            self::assertSame('TypeError', $result->error->exceptionClass);
            self::assertSame('PHEL402', $result->error->errorCode);
            self::assertSame($typeError->getMessage(), $result->error->message);
            self::assertSame('runtime', $result->error->phase);
            self::assertSame(['exceptionClass', 'message', 'errorCode', 'file', 'line', 'column', 'endLine', 'endColumn', 'codeSnippet', 'stackTrace', 'phase', 'frames'], array_keys(get_object_vars($result->error)));
        }
    }

    public function test_eval_success(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturn(42);

        $result = $this->eval($facade, '(+ 1 1)');

        self::assertTrue($result->success);
        self::assertSame(42, $result->value);
        self::assertSame('', $result->output);
    }

    public function test_eval_captures_printed_output(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function (): mixed {
            echo "hello\n";

            return null;
        });

        $result = $this->eval($facade, '(println "hello")');

        self::assertTrue($result->success);
        self::assertNull($result->value);
        self::assertSame("hello\n", $result->output);
    }

    public function test_eval_incomplete(): void
    {
        $loc = new SourceLocation('string', 1, 0);
        $snippet = new CodeSnippet($loc, $loc, '(+ 1');
        $token = new Token(Token::T_EOF, '', $loc, $loc);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(
            UnfinishedParserException::forSnippet($snippet, $token, 'Unexpected end of input'),
        );

        $result = $this->eval($facade, '(+ 1');

        self::assertFalse($result->success);
        self::assertTrue($result->incomplete);
    }

    public function test_eval_compiler_exception(): void
    {
        $startLoc = new SourceLocation('test.phel', 3, 5);
        $endLoc = new SourceLocation('test.phel', 3, 10);

        $nested = new AnalyzerException(
            'Cannot resolve symbol',
            $startLoc,
            $endLoc,
        );

        $snippet = new CodeSnippet(
            $startLoc,
            $endLoc,
            '(unknown-fn)',
        );

        $compilerException = new CompilerException($nested, $snippet);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException($compilerException);

        $result = $this->eval($facade, '(unknown-fn)');

        self::assertFalse($result->success);
        self::assertFalse($result->incomplete);
        self::assertNotNull($result->error);
        self::assertSame('AnalyzerException', $result->error->exceptionClass);
        self::assertSame('Cannot resolve symbol', $result->error->message);
        self::assertSame('compile', $result->error->phase);
        self::assertSame('test.phel', $result->error->file);
        self::assertSame(3, $result->error->line);
        self::assertSame(5, $result->error->column);
        self::assertSame('(unknown-fn)', $result->error->codeSnippet);
    }

    public function test_eval_malformed_code(): void
    {
        $prev = new ParseError('syntax error', 0);
        $exception = CompiledCodeIsMalformedException::fromThrowable($prev);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException($exception);

        $result = $this->eval($facade, 'bad code');

        self::assertFalse($result->success);
        self::assertNotNull($result->error);
        self::assertSame('ParseError', $result->error->exceptionClass);
        self::assertSame('eval', $result->error->phase);
    }

    public function test_eval_runtime_exception(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(new RuntimeException('division by zero'));

        $result = $this->eval($facade, '(/ 1 0)');

        self::assertFalse($result->success);
        self::assertNotNull($result->error);
        self::assertSame('RuntimeException', $result->error->exceptionClass);
        self::assertSame('division by zero', $result->error->message);
        self::assertSame('runtime', $result->error->phase);
        self::assertNull($result->error->errorCode, 'A plain RuntimeException names no PHEL code');
        self::assertSame('', $result->output);
    }

    public function test_a_throw_from_compiled_code_reports_the_thrown_class_at_its_phel_location(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(
            EvaluatedCodeException::fromThrowableAndCompiledCode(new InvalidArgumentException('bad'), "<?php\nthrow 1;"),
        );

        $result = $this->eval($facade, '(throw (InvalidArgumentException. "bad"))');

        self::assertNotNull($result->error);
        self::assertSame('InvalidArgumentException', $result->error->exceptionClass);
        self::assertSame('bad', $result->error->message);
        self::assertSame('string', $result->error->file, 'the Phel source name, not the wrapper class file');
        self::assertSame('runtime', $result->error->phase);
    }

    public function test_a_recognised_runtime_error_carries_its_code(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(new DivisionByZeroError('Division by zero'));

        $result = $this->eval($facade, '(/ 1 0)');

        self::assertNotNull($result->error);
        self::assertSame('PHEL404', $result->error->errorCode);
        self::assertSame('runtime', $result->error->phase);
    }

    public function test_eval_captures_output_on_failure(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function (): never {
            echo 'partial output';
            throw new RuntimeException('boom');
        });

        $result = $this->eval($facade, '(do (print "partial output") (/ 1 0))');

        self::assertFalse($result->success);
        self::assertNotNull($result->error);
        self::assertSame('partial output', $result->output);
    }

    public function test_eval_preserves_nested_output_buffering(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function (): mixed {
            echo 'inner';

            return null;
        });

        ob_start();
        echo 'outer-before:';
        $result = $this->eval($facade, '(print "inner")');
        echo ':outer-after';
        $outerOutput = ob_get_clean();

        self::assertSame('inner', $result->output);
        self::assertSame('outer-before::outer-after', $outerOutput);
    }

    public function test_runtime_exception_produces_non_empty_frames(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(new RuntimeException('division by zero'));

        $result = $this->eval($facade, '(/ 1 0)');

        self::assertNotNull($result->error);
        self::assertNotEmpty($result->error->frames);
        self::assertContainsOnlyInstancesOf(StackFrame::class, $result->error->frames);
    }

    public function test_runtime_exception_frames_have_file_and_line(): void
    {
        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(new RuntimeException('error'));

        $result = $this->eval($facade, '(error)');

        self::assertNotNull($result->error);
        $firstFrame = $result->error->frames[0];
        self::assertNotEmpty($firstFrame->file);
        self::assertGreaterThan(0, $firstFrame->line);
    }

    public function test_compiler_exception_produces_frames(): void
    {
        $startLoc = new SourceLocation('test.phel', 3, 5);
        $endLoc = new SourceLocation('test.phel', 3, 10);

        $nested = new AnalyzerException(
            'Cannot resolve symbol',
            $startLoc,
            $endLoc,
        );

        $snippet = new CodeSnippet($startLoc, $endLoc, '(unknown-fn)');
        $compilerException = new CompilerException($nested, $snippet);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException($compilerException);

        $result = $this->eval($facade, '(unknown-fn)');

        self::assertNotNull($result->error);
        self::assertIsArray($result->error->frames);
        self::assertContainsOnlyInstancesOf(StackFrame::class, $result->error->frames);
    }

    public function test_malformed_code_exception_produces_frames(): void
    {
        $prev = new ParseError('syntax error', 0);
        $exception = CompiledCodeIsMalformedException::fromThrowable($prev);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException($exception);

        $result = $this->eval($facade, 'bad code');

        self::assertNotNull($result->error);
        self::assertIsArray($result->error->frames);
        self::assertContainsOnlyInstancesOf(StackFrame::class, $result->error->frames);
    }

    public function test_eval_does_not_rollback_on_success(): void
    {
        $env = GlobalEnvironmentSingleton::initializeNew();
        $env->setNs('test-ns');
        $env->addRequireAlias('test-ns', Symbol::create('a'), Symbol::create('alias-ns'));

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function () use ($env): mixed {
            $env->addRequireAlias('test-ns', Symbol::create('b'), Symbol::create('other-ns'));

            return 42;
        });

        $result = $this->eval($facade, '(require alias-ns :as b)');

        self::assertTrue($result->success);
        self::assertTrue($env->hasRequireAlias('test-ns', Symbol::create('a')));
        self::assertTrue($env->hasRequireAlias('test-ns', Symbol::create('b')));
    }

    public function test_eval_rolls_back_namespace_on_runtime_error(): void
    {
        $env = GlobalEnvironmentSingleton::initializeNew();
        $env->setNs('original-ns');

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function () use ($env): never {
            $env->setNs('dirty-ns');
            throw new RuntimeException('boom');
        });

        $result = $this->eval($facade, '(ns dirty-ns)');

        self::assertFalse($result->success);
        self::assertSame('original-ns', $env->getNs());
    }

    public function test_eval_rolls_back_alias_on_compiler_error(): void
    {
        $env = GlobalEnvironmentSingleton::initializeNew();
        $env->setNs('test-ns');

        $startLoc = new SourceLocation('string', 1, 0);
        $endLoc = new SourceLocation('string', 1, 10);
        $nested = new AnalyzerException('fail', $startLoc, $endLoc);
        $snippet = new CodeSnippet($startLoc, $endLoc, '(ns ...)');
        $compilerException = new CompilerException($nested, $snippet);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function () use ($env, $compilerException): never {
            $env->addRequireAlias('test-ns', Symbol::create('dirty'), Symbol::create('dirty-ns'));
            throw $compilerException;
        });

        $result = $this->eval($facade, '(ns test-ns (:require dirty-ns :as dirty))');

        self::assertFalse($result->success);
        self::assertFalse($env->hasRequireAlias('test-ns', Symbol::create('dirty')));
    }

    public function test_eval_rolls_back_a_claimed_php_class_on_compiler_error(): void
    {
        $env = GlobalEnvironmentSingleton::initializeNew();
        $env->setNs('test-ns');

        $startLoc = new SourceLocation('string', 1, 0);
        $endLoc = new SourceLocation('string', 1, 10);
        $nested = new AnalyzerException('fail', $startLoc, $endLoc);
        $snippet = new CodeSnippet($startLoc, $endLoc, '(do (defstruct thing [x]) (undefined-zzz))');
        $compilerException = new CompilerException($nested, $snippet);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function () use ($env, $compilerException): never {
            $env->addPhpClass('test-ns', Symbol::create('thing'));
            throw $compilerException;
        });

        $result = $this->eval($facade, '(do (defstruct thing [x]) (undefined-zzz))');
        $env->addPhpClass('test-ns', Symbol::create('Thing'));

        self::assertFalse($result->success);
    }

    public function test_eval_rolls_back_on_malformed_code(): void
    {
        $env = GlobalEnvironmentSingleton::initializeNew();
        $env->setNs('test-ns');

        $prev = new ParseError('syntax error', 0);
        $exception = CompiledCodeIsMalformedException::fromThrowable($prev);

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willReturnCallback(static function () use ($env, $exception): never {
            $env->addUseAlias('test-ns', Symbol::create('DirtyClass'), Symbol::create('\\Dirty\\Class'));
            throw $exception;
        });

        $result = $this->eval($facade, 'bad code');

        self::assertFalse($result->success);
        self::assertFalse($env->hasUseAlias('test-ns', Symbol::create('DirtyClass')));
    }

    public function test_eval_works_without_initialized_environment(): void
    {
        GlobalEnvironmentSingleton::reset();

        $facade = $this->compilerFacadeMock();
        $facade->method('eval')->willThrowException(new RuntimeException('boom'));

        $result = $this->eval($facade, '(/ 1 0)');

        self::assertFalse($result->success);
        self::assertSame('RuntimeException', $result->error->exceptionClass);
    }

    private function eval(CompilerFacadeInterface $facade, string $code): EvalResult
    {
        return new StructuredEvaluator($facade)->eval($code, new CompileOptions());
    }

    /**
     * Build a `CompilerFacadeInterface` mock whose env-related methods read
     * straight from the live `GlobalEnvironmentSingleton`, so callers can
     * stub `eval()` while the snapshot/restore path keeps observing the
     * environment the test set up.
     */
    private function compilerFacadeMock(): CompilerFacadeInterface
    {
        $facade = $this->createStub(CompilerFacadeInterface::class);
        $facade->method('isGlobalEnvironmentInitialized')
            ->willReturnCallback(static fn(): bool => GlobalEnvironmentSingleton::isInitialized());
        $facade->method('getGlobalEnvironment')
            ->willReturnCallback(static fn(): GlobalEnvironmentInterface => GlobalEnvironmentSingleton::getInstance());

        return $facade;
    }
}
