<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Compile;

use Phel\Phel;
use Phel\Run\Infrastructure\Command\CompileCommand;
use Phel\Run\Infrastructure\PhpStdinReader;
use PhelTest\Integration\Run\Command\AbstractTestCommand;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

use function sprintf;

final class CompileCommandTest extends AbstractTestCommand
{
    public static function setUpBeforeClass(): void
    {
        Phel::bootstrap(__DIR__);
    }

    public function test_compile_inline_expression_emits_php(): void
    {
        $tester = new CommandTester(new CompileCommand());
        $tester->execute(['source' => '(php/+ 2 3)']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('(2 + 3)', $tester->getDisplay());
    }

    public function test_compile_known_core_call_reads_the_registry(): void
    {
        // Pre-fold path: a non-foldable arg keeps the runtime call shape so
        // the compile output still demonstrates the registry-cached form.
        // `php/getenv` is intentionally NOT in
        // `PhpFunctionReturnTypes`, so the analyser cannot prove
        // `int|float` and the typed-arith specialiser bails to dispatch.
        $tester = new CommandTester(new CompileCommand());
        $tester->execute(['source' => '(+ (php/getenv "HOME") 2)']);

        $tester->assertCommandIsSuccessful();
        // `+` is not `^:dynamic`, so the read goes to the registry root
        // rather than through the dynamic-scope gate (#3179).
        self::assertStringContainsString('::readRoot("phel.core", "+"))->__invoke(', $tester->getDisplay());
    }

    public function test_compile_folds_pure_arithmetic_to_literal(): void
    {
        $tester = new CommandTester(new CompileCommand());
        $tester->execute(['source' => '(+ 1 2)'], ['capture_stderr_separately' => true]);

        // Folded literal is elided in statement context by `LiteralEmitter`, so
        // no PHP statement reaches stdout; the discarded value is reported on
        // stderr instead via an expression-context re-compile.
        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('no PHP emitted', $tester->getErrorOutput());
        self::assertStringContainsString('`3`', $tester->getErrorOutput());
    }

    public function test_compile_unbalanced_parentheses_fails(): void
    {
        $tester = new CommandTester(new CompileCommand());
        $exitCode = $tester->execute(['source' => '(broken'], ['capture_stderr_separately' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unbalanced parentheses', $tester->getErrorOutput());
    }

    public function test_compile_unknown_target_fails(): void
    {
        $tester = new CommandTester(new CompileCommand());
        $exitCode = $tester->execute([
            'source' => '(+ 1 2)',
            '--target' => 'ast',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unsupported target "ast"', $tester->getErrorOutput());
    }

    public function test_compile_reads_from_stdin_when_dash_argument(): void
    {
        $command = new CompileCommand($this->stdinReader('(php/* 4 5)'));
        $tester = new CommandTester($command);
        $tester->execute(['source' => '-']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('(4 * 5)', $tester->getDisplay());
    }

    public function test_compile_reads_from_file_path(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phel-compile-cmd-');
        self::assertNotFalse($path);
        file_put_contents($path, '(php/- 9 4)');

        try {
            $tester = new CommandTester(new CompileCommand());
            $tester->execute(['source' => $path]);

            $tester->assertCommandIsSuccessful();
            self::assertStringContainsString('(9 - 4)', $tester->getDisplay());
        } finally {
            @unlink($path);
        }
    }

    public function test_compile_empty_source_succeeds_with_no_output(): void
    {
        $tester = new CommandTester(new CompileCommand());
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertSame('', $tester->getDisplay());
    }

    public function test_compile_does_not_evaluate_side_effecting_forms(): void
    {
        $tester = new CommandTester(new CompileCommand());

        ob_start();
        $tester->execute(['source' => '(println "compile-time-leak")']);
        $phpStdout = (string) ob_get_clean();

        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString('compile-time-leak', $phpStdout);
        self::assertStringContainsString('"println"', $tester->getDisplay());
    }

    public function test_a_call_is_checked_against_what_two_definitions_of_a_name_have_in_common(): void
    {
        $either = '(if (php/function_exists "strlen") (defn either [x] (str x "!")) (defn either %s))';
        $tester = new CommandTester(new CompileCommand());

        self::assertSame(0, $tester->execute(['source' => sprintf($either, '[x y] y') . ' (either 1) (either 1 2)']), $tester->getDisplay());
        self::assertSame(0, $tester->execute(['source' => sprintf($either, '[x] (php/+ x 1)') . ' (either "a")']), $tester->getDisplay());
        self::assertSame(1, $tester->execute(['source' => sprintf($either, '[x] (php/+ x 1)') . ' (either "a" "b")']));
        self::assertStringContainsString('Wrong number of arguments', $tester->getDisplay());
    }

    public function test_a_declaration_before_a_definition_takes_no_check_away(): void
    {
        $tester = new CommandTester(new CompileCommand());

        self::assertSame(1, $tester->execute(['source' => '(declare declared) (defn declared [x] x) (declared 1 2)']));
        self::assertStringContainsString('Wrong number of arguments', $tester->getDisplay());
    }

    public function test_target_option_completes_supported_targets(): void
    {
        $tester = new CommandCompletionTester(new CompileCommand());
        $suggestions = $tester->complete(['--target', '']);

        self::assertSame(['php'], $suggestions);
    }

    private function stdinReader(string $contents): PhpStdinReader
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return new PhpStdinReader($stream);
    }
}
