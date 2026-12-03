<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\Deconstructor;

use Phel\Compiler\Domain\Analyzer\Environment\UnderscoreLocal;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\DeconstructorInterface;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;

/**
 * @phpstan-import-type BindingTuple from DeconstructorInterface
 *
 * @internal
 */
final class SymbolBindingDeconstructor implements BindingDeconstructorInterface
{
    /**
     * @param list<BindingTuple>                       $bindings
     * @param Symbol                                   $binding  The binding form
     * @param bool|float|int|string|TypeInterface|null $value    The value form
     */
    public function deconstruct(array &$bindings, $binding, $value): void
    {
        $bindings[] = [UnderscoreLocal::isUnderscore($binding) ? UnderscoreLocal::freshFor($binding) : $binding, $value];
    }
}
