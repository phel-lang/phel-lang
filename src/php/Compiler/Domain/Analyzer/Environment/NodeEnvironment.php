<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel\Compiler\Domain\Analyzer\Ast\RecurFrame;
use Phel\Lang\Symbol;
use WeakMap;

use function array_key_exists;
use function array_search;
use function array_slice;
use function count;
use function is_array;

/**
 * @internal
 */
final class NodeEnvironment implements NodeEnvironmentInterface
{
    public const string CONTEXT_EXPRESSION = 'expression';

    public const string CONTEXT_STATEMENT = 'statement';

    public const string CONTEXT_RETURN = 'return';

    /** Use Registry::getDefinitionReference() instead of Registry::getDefinition() */
    private bool $globalReference = false;

    /**
     * Set by `DefSymbol` on a `def`-owned single-arity fn so
     * `FnSymbol::analyzeSingle` skips its inline return-type inference walk;
     * `DefSymbol` runs that walk once after grafting param tags.
     */
    private bool $returnInferenceDeferred = false;

    /** See {@see NodeEnvironmentInterface::withinTry()}. */
    private bool $withinTry = false;

    private int $recurFrameCountAtBoundTo = 0;

    private bool $selfCallBlocked = false;

    private string $defBoundTo = '';

    private ?Symbol $underscoreLocal = null;

    /**
     * Derived index of $locals keyed by name (the innermost binding), kept in
     * sync with $locals so lookups are O(1) instead of a linear scan.
     *
     * @var array<string, Symbol>
     */
    private array $localsByName;

    /**
     * Derived reverse index of $shadowed: shadow name => original local name,
     * so findLocalByShadowedName() is O(1) instead of an O(m*n) double loop.
     *
     * @var array<string, string>
     */
    private array $shadowedReverse;

    /** @var WeakMap<Symbol, array{constructor: string}|string> */
    private WeakMap $inferredTypes;

    /**
     * @param array<int, Symbol>                                      $locals        A list of local symbols
     * @param string                                                  $context       The current context (Expression, Statement or Return)
     * @param array<string, Symbol>                                   $shadowed      A mapping list of local variables to shadowed names
     * @param array<RecurFrame|null>                                  $recurFrames   A list of RecurFrame
     * @param string                                                  $boundTo       A variable this is bound to
     * @param WeakMap<Symbol, array{constructor: string}|string>|null $inferredTypes
     */
    public function __construct(
        private array $locals,
        private string $context,
        private array $shadowed,
        private array $recurFrames,
        private string $boundTo = '',
        ?WeakMap $inferredTypes = null,
    ) {
        $this->localsByName = $this->indexLocalsByName($locals);
        $this->shadowedReverse = $this->indexShadowedReverse($shadowed);
        if ($inferredTypes instanceof WeakMap) {
            $this->inferredTypes = $inferredTypes;
        } else {
            /** @var WeakMap<Symbol, array{constructor: string}|string> $newInferredTypes */
            $newInferredTypes = new WeakMap();
            $this->inferredTypes = $newInferredTypes;
        }
    }

    public static function empty(): NodeEnvironmentInterface
    {
        return new self([], self::CONTEXT_STATEMENT, [], []);
    }

    /**
     * @return array<int, Symbol>
     */
    public function getLocals(): array
    {
        return $this->locals;
    }

    public static function localKey(Symbol $symbol): string
    {
        return ($symbol->isGenerated() ? "\0" : '') . $symbol->getName();
    }

    public function findLocal(Symbol $symbol): ?Symbol
    {
        return $this->localsByName[self::localKey($symbol)] ?? null;
    }

    public function hasLocal(Symbol $x): bool
    {
        // A namespace-qualified symbol never names a local: locals are
        // introduced by binding forms, which take bare names. Consulting the
        // locals index by short name alone would let `(let [inc ...])` capture
        // `phel.core/inc`, defeating the fully-qualified reference that macro
        // expansions rely on.
        if ($x->getNamespace() !== null) {
            return false;
        }

        return isset($this->localsByName[self::localKey($x)]);
    }

    public function getShadowed(Symbol $local): ?Symbol
    {
        if ($this->isShadowed($local)) {
            return $this->shadowed[self::localKey($local)];
        }

        return null;
    }

    public function isShadowed(Symbol $local): bool
    {
        return array_key_exists(self::localKey($local), $this->shadowed);
    }

    public function findLocalByShadowedName(string $shadowedName): ?Symbol
    {
        $originalName = $this->shadowedReverse[$shadowedName] ?? null;
        if ($originalName === null) {
            return null;
        }

        return $this->localsByName[$originalName] ?? null;
    }

    public function publishInferredType(Symbol $symbol, string $type, bool $fromConstructor = false): void
    {
        $this->inferredTypes[$symbol] = $fromConstructor ? ['constructor' => $type] : $type;
    }

    public function inferredTypeOf(Symbol $symbol, bool $includeConstructorTypes = true): ?string
    {
        $type = $this->inferredTypes[$symbol] ?? null;
        if (is_array($type)) {
            return $includeConstructorTypes ? $type['constructor'] : null;
        }

        return $type;
    }

    public function isContext(string $context): bool
    {
        return $this->context === $context;
    }

    public function getContext(): string
    {
        return $this->context;
    }

    public function withMergedLocals(array $locals): NodeEnvironmentInterface
    {
        // One entry per name, at the position the name first appeared, holding
        // the innermost binding: a by-name lookup (`LocalVarNode`'s tag
        // fallback) must find a rebinding parameter, not the outer local.
        $positions = [];
        $allLocalSymbols = [];

        foreach ([...$this->locals, ...$locals] as $local) {
            $name = self::localKey($local);
            if (isset($positions[$name])) {
                $allLocalSymbols[$positions[$name]] = $local;
                continue;
            }

            $positions[$name] = count($allLocalSymbols);
            $allLocalSymbols[] = $local;
        }

        $result = $this->withoutShadowedLocals($locals);
        $result->locals = $allLocalSymbols;
        $result->localsByName = $this->indexLocalsByName($allLocalSymbols);

        foreach ($locals as $local) {
            if (UnderscoreLocal::isBinding($local)) {
                $result->underscoreLocal = $local;
            }
        }

        return $result;
    }

    public function getUnderscoreLocal(): ?Symbol
    {
        return $this->underscoreLocal;
    }

    public function withShadowedLocal(Symbol $local, Symbol $shadow): NodeEnvironmentInterface
    {
        $result = clone $this;
        $result->shadowed = array_merge($this->shadowed, [self::localKey($local) => $shadow]);
        $result->shadowedReverse = $this->indexShadowedReverse($result->shadowed);

        return $result;
    }

    public function withLocalAndShadow(Symbol $local, Symbol $shadow): NodeEnvironmentInterface
    {
        $result = clone $this;
        $name = self::localKey($local);

        // As `withMergedLocals`: a rebinding keeps the name's position and
        // holds the new symbol. `let` merges its bindings first, so the usual
        // case finds the symbol installed and skips the search.
        $installed = $this->localsByName[$name] ?? null;
        if ($installed !== $local) {
            if ($installed instanceof Symbol) {
                $result->locals[array_search($installed, $this->locals, true)] = $local;
            } else {
                $result->locals[] = $local;
            }

            $result->localsByName[$name] = $local;
        }

        // The forward map is last-wins for a repeated name: `withMergedLocals`
        // drops the current shadow (`withoutShadowedLocals`) and
        // `withShadowedLocal` re-appends it at the end. Replicate that so the
        // array — and its insertion order — stays identical to the rebuild.
        $shadowed = $this->shadowed;
        $reverse = $this->shadowedReverse;
        if (isset($shadowed[$name])) {
            unset($reverse[$shadowed[$name]->getName()], $shadowed[$name]);
        }

        $shadowed[$name] = $shadow;

        // Reverse index keeps the FIRST original name per shadow name, exactly
        // as `indexShadowedReverse`. The dropped old entry above (rebind case)
        // frees this name's previous shadow; for a brand-new shadow name the
        // guard is a no-op since fresh gensyms never collide. The guard only
        // matters in the (gensym-impossible) event that two locals share a
        // shadow name — there the first wins, matching the rebuild.
        $shadowName = $shadow->getName();
        $reverse[$shadowName] ??= $name;

        $result->shadowed = $shadowed;
        $result->shadowedReverse = $reverse;

        if (UnderscoreLocal::isBinding($local)) {
            $result->underscoreLocal = $local;
        }

        return $result;
    }

    /**
     * @param array<int, Symbol> $locals
     */
    public function withoutShadowedLocals(array $locals): self
    {
        $result = clone $this;
        foreach ($locals as $local) {
            unset($result->shadowed[self::localKey($local)]);
        }

        $result->shadowedReverse = $this->indexShadowedReverse($result->shadowed);

        return $result;
    }

    public function withLocals(array $locals): NodeEnvironmentInterface
    {
        $result = clone $this;
        $result->locals = $locals;
        $result->localsByName = $this->indexLocalsByName($locals);

        return $result;
    }

    public function withReturnContext(): self
    {
        return $this->withContext(self::CONTEXT_RETURN);
    }

    public function withStatementContext(): self
    {
        return $this->withContext(self::CONTEXT_STATEMENT);
    }

    public function withExpressionContext(): self
    {
        return $this->withContext(self::CONTEXT_EXPRESSION);
    }

    public function withEnvContext(ContextualEnvironmentInterface $env): self
    {
        return $this->withContext($env->getContext());
    }

    public function withContext(string $context): static
    {
        if ($this->context === $context) {
            return $this;
        }

        $result = clone $this;
        $result->context = $context;

        return $result;
    }

    public function withUseGlobalReference(bool $useGlobalReference): NodeEnvironmentInterface
    {
        if ($this->globalReference === $useGlobalReference) {
            return $this;
        }

        $result = clone $this;
        $result->globalReference = $useGlobalReference;

        return $result;
    }

    public function withAddedRecurFrame(RecurFrame $frame): NodeEnvironmentInterface
    {
        $result = clone $this;
        $result->recurFrames = [...$this->recurFrames, $frame];

        return $result;
    }

    public function withDisallowRecurFrame(): NodeEnvironmentInterface
    {
        $result = clone $this;
        $result->recurFrames = [...$this->recurFrames, null];

        return $result;
    }

    public function withBoundTo(string $boundTo): NodeEnvironmentInterface
    {
        if ($this->boundTo === $boundTo && $this->defBoundTo === $boundTo && !$this->selfCallBlocked) {
            return $this;
        }

        $result = clone $this;
        $result->boundTo = $boundTo;
        $result->defBoundTo = $boundTo;
        $result->recurFrameCountAtBoundTo = count($this->recurFrames);
        $result->selfCallBlocked = false;

        return $result;
    }

    public function withBoundToBinding(string $name): NodeEnvironmentInterface
    {
        $result = clone $this;
        $result->boundTo = $this->boundTo . '.' . $name;

        return $result;
    }

    public function withoutSelfCall(): NodeEnvironmentInterface
    {
        if ($this->selfCallBlocked) {
            return $this;
        }

        $result = clone $this;
        $result->selfCallBlocked = true;

        return $result;
    }

    public function getSelfCallTarget(): ?string
    {
        return $this->selfCallBlocked || $this->defBoundTo === '' ? null : $this->defBoundTo;
    }

    public function withReturnInferenceDeferred(bool $deferred): NodeEnvironmentInterface
    {
        if ($this->returnInferenceDeferred === $deferred) {
            return $this;
        }

        $result = clone $this;
        $result->returnInferenceDeferred = $deferred;

        return $result;
    }

    public function isReturnInferenceDeferred(): bool
    {
        return $this->returnInferenceDeferred;
    }

    public function withinTry(bool $withinTry): NodeEnvironmentInterface
    {
        if ($this->withinTry === $withinTry) {
            return $this;
        }

        $result = clone $this;
        $result->withinTry = $withinTry;

        return $result;
    }

    public function isWithinTry(): bool
    {
        return $this->withinTry;
    }

    public function getCurrentRecurFrame(): ?RecurFrame
    {
        return array_last($this->recurFrames);
    }

    public function hasRecurFrameSinceBoundTo(): bool
    {
        return array_any(
            array_slice($this->recurFrames, $this->recurFrameCountAtBoundTo),
            static fn(?RecurFrame $frame): bool => $frame instanceof RecurFrame,
        );
    }

    public function getBoundTo(): string
    {
        return $this->boundTo;
    }

    public function useGlobalReference(): bool
    {
        return $this->globalReference;
    }

    /**
     * @param array<int, Symbol> $locals
     *
     * @return array<string, Symbol>
     */
    private function indexLocalsByName(array $locals): array
    {
        $index = [];
        foreach ($locals as $local) {
            $name = self::localKey($local);
            $index[$name] ??= $local;
        }

        return $index;
    }

    /**
     * @param array<string, Symbol> $shadowed
     *
     * @return array<string, string>
     */
    private function indexShadowedReverse(array $shadowed): array
    {
        $reverse = [];
        foreach ($shadowed as $originalName => $shadowSymbol) {
            $shadowName = $shadowSymbol->getName();
            $reverse[$shadowName] ??= $originalName;
        }

        return $reverse;
    }
}
