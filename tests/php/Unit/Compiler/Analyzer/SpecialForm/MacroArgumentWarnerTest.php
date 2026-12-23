<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\MacroArgumentWarner;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use PhelTest\Support\CapturesCompilerWarningsTrait;
use PHPUnit\Framework\TestCase;

final class MacroArgumentWarnerTest extends TestCase
{
    use CapturesCompilerWarningsTrait;

    protected function setUp(): void
    {
        $this->startCapturingCompilerWarnings();
    }

    protected function tearDown(): void
    {
        $this->stopCapturingCompilerWarnings();
    }

    public function test_a_function_that_calls_the_macro(): void
    {
        MacroArgumentWarner::warnForCall($this->global('reduce'), [$this->global('and', isMacro: true)]);

        self::assertSame(
            ['and is a macro, so reduce gets the function that writes its code and not one that computes and (at /app/user.phel:3). Wrap it: #(and %1 %2), or use (every? identity xs)'],
            $this->capturedCompilerWarnings(),
        );
    }

    public function test_apply_with_the_arguments_only(): void
    {
        MacroArgumentWarner::warnForApply([$this->global('or', isMacro: true), $this->global('xs')]);

        self::assertCount(1, $this->capturedCompilerWarnings());
    }

    public function test_a_call_with_the_form_and_the_env_is_right(): void
    {
        $macro = $this->global('and', isMacro: true);
        $any = $this->global('x');

        MacroArgumentWarner::warnForApply([$macro, $any, $any, $any]);
        MacroArgumentWarner::warnForCall($this->global('partial'), [$macro, $any, $any]);

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    public function test_a_macro_that_is_only_handed_on(): void
    {
        $macro = $this->global('and', isMacro: true);

        MacroArgumentWarner::warnForCall($this->global('fn?'), [$macro]);
        MacroArgumentWarner::warnForCall($this->global('swap!'), [$this->global('registry'), $this->global('assoc'), $macro]);
        MacroArgumentWarner::warnForCall($this->global('reduce', namespace: 'app.main'), [$macro]);
        MacroArgumentWarner::warnForCall($this->global('map'), [$this->global('inc')]);

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    private function global(string $name, bool $isMacro = false, string $namespace = 'phel.core'): GlobalVarNode
    {
        $symbol = Symbol::create($name);
        $symbol->setStartLocation(new SourceLocation('/app/user.phel', 3, 5));

        return new GlobalVarNode(NodeEnvironment::empty(), $namespace, $symbol, Phel::map(Keyword::create('macro'), $isMacro));
    }
}
