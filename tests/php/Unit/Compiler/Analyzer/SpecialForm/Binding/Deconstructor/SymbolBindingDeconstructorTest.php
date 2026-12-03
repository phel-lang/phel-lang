<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm\Binding\Deconstructor;

use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\Deconstructor\SymbolBindingDeconstructor;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;

final class SymbolBindingDeconstructorTest extends TestCase
{
    private const string EXAMPLE_VALUE = 'example value';

    private SymbolBindingDeconstructor $deconstructor;

    protected function setUp(): void
    {
        Symbol::resetGen();

        $this->deconstructor = new SymbolBindingDeconstructor();
    }

    public function test_deconstruct(): void
    {
        $bindings = [];
        $binding = Symbol::create('test');

        $this->deconstructor->deconstruct($bindings, $binding, self::EXAMPLE_VALUE);

        self::assertEquals([
            [$binding, self::EXAMPLE_VALUE],
        ], $bindings);
    }

    public function test_with_underscore_symbol(): void
    {
        $bindings = [];
        $binding = Symbol::create('_');

        $this->deconstructor->deconstruct($bindings, $binding, self::EXAMPLE_VALUE);

        self::assertCount(1, $bindings);
        [$fresh, $value] = $bindings[0];
        self::assertSame('__phel_1', $fresh->getName());
        self::assertTrue($fresh->isGenerated());
        self::assertSame(self::EXAMPLE_VALUE, $value);
    }
}
