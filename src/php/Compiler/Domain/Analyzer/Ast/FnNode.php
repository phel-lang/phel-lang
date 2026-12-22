<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Ast;

use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;

use function count;

/**
 * @internal
 */
final class FnNode extends AbstractNode implements FnNodeInterface
{
    private bool $isDefinition = false;

    private bool $isMultiArityChild = false;

    /**
     * @param list<Symbol>                          $params
     * @param list<Symbol>                          $uses
     * @param PersistentVectorInterface<mixed>|null $sourceParams
     */
    public function __construct(
        NodeEnvironmentInterface $env,
        private array $params,
        private readonly AbstractNode $body,
        private readonly array $uses,
        private readonly bool $isVariadic,
        private readonly bool $recurs,
        ?SourceLocation $sourceLocation = null,
        private readonly ?Symbol $name = null,
        private ?string $returnType = null,
        private readonly ?PersistentVectorInterface $sourceParams = null,
    ) {
        parent::__construct($env, $sourceLocation);
    }

    public function getReturnType(): ?string
    {
        return $this->returnType;
    }

    /**
     * Sets an inferred return type after construction, used by `DefSymbol`
     * once param-tag grafting has filled the locals the inferrer reads.
     * No-op if the fn already carries a declared or previously inferred
     * type so we never weaken an explicit contract.
     */
    public function fillInferredReturnType(?string $returnType): self
    {
        if ($this->returnType === null && $returnType !== null && $returnType !== '') {
            $this->returnType = $returnType;
        }

        return $this;
    }

    public function getName(): ?Symbol
    {
        return $this->name;
    }

    public function markAsMultiArityChild(): self
    {
        $this->isMultiArityChild = true;

        return $this;
    }

    public function isMultiArityChild(): bool
    {
        return $this->isMultiArityChild;
    }

    public function markAsDefinition(): self
    {
        $this->isDefinition = true;

        return $this;
    }

    public function isDefinition(): bool
    {
        return $this->isDefinition;
    }

    /**
     * @return list<Symbol>
     */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * Whether the argument at this place comes by reference (`^:by-ref`). Null
     * when no argument can stand there. The rest arguments never do.
     */
    public function takesReferenceAt(int $position): ?bool
    {
        if ($position >= $this->getMinArity()) {
            return $this->isVariadic ? false : null;
        }

        return $this->params[$position]->getMeta()?->find(Keyword::create('by-ref')) === true;
    }

    /**
     * @return PersistentVectorInterface<mixed>|null
     */
    public function getSourceParams(): ?PersistentVectorInterface
    {
        return $this->sourceParams;
    }

    public function replaceParam(Symbol $original, Symbol $replacement): void
    {
        foreach ($this->params as $index => $param) {
            if ($param === $original) {
                $this->params[$index] = $replacement;
                return;
            }
        }
    }

    public function getBody(): AbstractNode
    {
        return $this->body;
    }

    /**
     * @return list<Symbol>
     */
    public function getUses(): array
    {
        return $this->uses;
    }

    public function isVariadic(): bool
    {
        return $this->isVariadic;
    }

    public function getMinArity(): int
    {
        $arity = count($this->params);
        if ($this->isVariadic) {
            --$arity;
        }

        return $arity;
    }

    public function getRecurs(): bool
    {
        return $this->recurs;
    }

    public function arityFor(int $argCount): ?self
    {
        return !$this->isVariadic && count($this->params) === $argCount
            ? $this
            : null;
    }
}
