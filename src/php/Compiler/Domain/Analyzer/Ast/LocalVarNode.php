<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Ast;

use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\TagResolver;

/**
 * @internal
 */
final class LocalVarNode extends AbstractNode
{
    public function __construct(
        NodeEnvironmentInterface $env,
        private readonly Symbol $name,
        ?SourceLocation $sourceLocation = null,
        private readonly ?Symbol $declaration = null,
    ) {
        parent::__construct($env, $sourceLocation);
    }

    public function getName(): Symbol
    {
        return $this->name;
    }

    public function getDeclaration(): ?Symbol
    {
        return $this->declaration;
    }

    /**
     * Inferred type for this reference, derived from the binding's `:tag`
     * meta (set by `defn` param tags, `let` / `loop` `^Type` annotations,
     * the `ParamTypeInferrer`, and the `BindingTypeInferrer`). Returns
     * `null` when the binding has no known type — the call site falls back
     * to runtime dispatch.
     *
     * `AnalyzeSymbol` builds this node's `Symbol` from `env->getShadowed(...)`,
     * so for a `let` / `loop` reference it is the binding's **unique shadow**
     * symbol (e.g. `a_3` for `(let [a 0] ...)`), and for an fn param — which
     * is not shadowed — the reference symbol itself. The binding's `:tag` is
     * mirrored onto that shadow, so reading the reference symbol's own meta
     * resolves the tag **exactly**, even when the name is reused in a nested
     * scope. A by-name env lookup would instead resolve a shadowed inner
     * reference to the wrong (outer) binding of the same name. A param's
     * reference symbol carries no meta, so its tag is matched by name against
     * the declared local in scope.
     */
    public function getInferredType(bool $includeConstructorTypes = true): ?string
    {
        $ownTag = $this->tagOf($this->name->getMeta());
        if ($ownTag !== null) {
            return $ownTag;
        }

        // A macro can reuse one symbol object for an outer binding and this
        // read, so a fact published on the read symbol may belong to another
        // binding: the declaration it was resolved to decides.
        if ($this->declaration instanceof Symbol) {
            return $this->tagOf($this->declaration->getMeta())
                ?? $this->getEnv()->inferredTypeOf($this->declaration, $includeConstructorTypes);
        }

        $publishedType = $this->getEnv()->inferredTypeOf($this->name, $includeConstructorTypes);
        if ($publishedType !== null) {
            return $publishedType;
        }

        $name = $this->name->getName();
        foreach ($this->getEnv()->getLocals() as $local) {
            if ($local->getName() === $name) {
                return $this->tagOf($local->getMeta())
                    ?? $this->getEnv()->inferredTypeOf($local, $includeConstructorTypes);
            }
        }

        return null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    private function tagOf(?PersistentMapInterface $meta): ?string
    {
        return TagResolver::fromMeta($meta);
    }
}
