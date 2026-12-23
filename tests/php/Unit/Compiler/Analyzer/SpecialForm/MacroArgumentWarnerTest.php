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

    public function test_a_macro_among_the_arguments(): void
    {
        MacroArgumentWarner::warn(Symbol::create('reduce'), [$this->global('and', isMacro: true)], NodeEnvironment::empty());

        self::assertSame(
            ['and is a macro, so reduce gets the function that writes its code and not one that computes and (at /app/user.phel:3). Wrap it: #(and %1 %2), or use (every? identity xs)'],
            $this->capturedCompilerWarnings(),
        );
    }

    public function test_a_function_is_fine(): void
    {
        MacroArgumentWarner::warn('apply', [$this->global('max', isMacro: false)], NodeEnvironment::empty());

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    public function test_the_body_of_a_macro_can_pass_one_on(): void
    {
        $env = NodeEnvironment::empty()->withLocals([Symbol::create('&form')]);

        MacroArgumentWarner::warn('apply', [$this->global('and', isMacro: true)], $env);

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    private function global(string $name, bool $isMacro): GlobalVarNode
    {
        $symbol = Symbol::create($name);
        $symbol->setStartLocation(new SourceLocation('/app/user.phel', 3, 5));

        return new GlobalVarNode(NodeEnvironment::empty(), 'phel.core', $symbol, Phel::map(Keyword::create('macro'), $isMacro));
    }
}
