<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\Deconstructor;

use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\DeconstructorInterface;

/**
 * @phpstan-import-type BindingTuple from DeconstructorInterface
 *
 * @internal
 */
interface BindingDeconstructorInterface
{
    /**
     * Destructure a symbol $binding and add the result to $bindings.
     *
     * @param list<BindingTuple> $bindings A reference to already defined bindings
     * @param mixed              $binding  The binding form
     * @param mixed              $value    The value form
     */
    public function deconstruct(array &$bindings, mixed $binding, $value): void;
}
