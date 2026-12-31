<?php

declare(strict_types=1);

namespace Phel\Api\Domain;

use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;

/**
 * One thing that a form does with names, in the order the compiler does it.
 *
 * @internal
 */
final readonly class BindingStep
{
    /**
     * @param list<self> $steps
     */
    private function __construct(
        public BindingStepKind $kind,
        public mixed $form,
        public array $steps = [],
    ) {}

    /**
     * An expression. It sees the names bound so far.
     */
    public static function reads(mixed $form): self
    {
        return new self(BindingStepKind::Reads, $form);
    }

    /**
     * A name that the steps after it see.
     */
    public static function binds(Symbol $name): self
    {
        return new self(BindingStepKind::Binds, $name);
    }

    /**
     * A part that keeps its names to itself, such as one arity of a function.
     *
     * @param TypeInterface|null $form  the form that holds the part, or null when it has none of its own
     * @param list<self>         $steps
     */
    public static function scope(?TypeInterface $form, array $steps): self
    {
        return new self(BindingStepKind::Scope, $form, $steps);
    }
}
