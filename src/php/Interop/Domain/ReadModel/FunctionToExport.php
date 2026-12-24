<?php

declare(strict_types=1);

namespace Phel\Interop\Domain\ReadModel;

use Phel\Lang\FnInterface;

/**
 * @internal
 */
final readonly class FunctionToExport
{
    /**
     * @param mixed       $attributes the `:php/attr` metadata spec (a vector of
     *                                attribute specs), or null when none is present
     * @param string|null $returnTag  the return-type `:tag` string from the definition
     *                                metadata, or null when the fn is untagged
     * @param string|null $definedAs  the name of the definition, which an alias
     *                                gives to the same fn a second time
     */
    public function __construct(
        private FnInterface $fn,
        private mixed $attributes = null,
        private ?string $returnTag = null,
        private ?string $definedAs = null,
    ) {}

    public function definedAs(): ?string
    {
        return $this->definedAs;
    }

    public function fn(): FnInterface
    {
        return $this->fn;
    }

    public function attributes(): mixed
    {
        return $this->attributes;
    }

    public function returnTag(): ?string
    {
        return $this->returnTag;
    }
}
