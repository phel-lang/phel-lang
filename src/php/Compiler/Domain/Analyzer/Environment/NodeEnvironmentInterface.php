<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Gacela\Framework\Attribute\PublicApi;
use Phel\Compiler\Domain\Analyzer\Ast\RecurFrame;
use Phel\Lang\Symbol;

/**
 * @internal
 */
#[PublicApi]
interface NodeEnvironmentInterface extends ContextualEnvironmentInterface
{
    /**
     * @return array<int, Symbol>
     */
    public function getLocals(): array;

    public function hasLocal(Symbol $x): bool;

    /**
     * The innermost declaration bound to `$symbol`, or null.
     */
    public function findLocal(Symbol $symbol): ?Symbol;

    /**
     * The innermost `_` local in scope, which a read of `_` refers to.
     */
    public function getUnderscoreLocal(): ?Symbol;

    public function getShadowed(Symbol $local): ?Symbol;

    public function isShadowed(Symbol $local): bool;

    /**
     * Reverse-lookup helper: given the **shadowed** name of a binding
     * (e.g. `a_3` for `(let [a 0] ...)`), return the original user-facing
     * local `Symbol` (with its `:tag` meta intact) when one exists in
     * scope; otherwise `null`.
     *
     * Lets a reference whose AST stores the shadowed identifier (as
     * produced by {@see \Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzeSymbol})
     * still recover the binding's analyser metadata - in particular the
     * `^int` / `^float` tag the call-site specialisers consult.
     */
    public function findLocalByShadowedName(string $shadowedName): ?Symbol;

    public function publishInferredType(Symbol $symbol, string $type, bool $fromConstructor = false): void;

    public function inferredTypeOf(Symbol $symbol, bool $includeConstructorTypes = true): ?string;

    /**
     * @param array<int, Symbol> $locals
     */
    public function withMergedLocals(array $locals): self;

    public function withShadowedLocal(Symbol $local, Symbol $shadow): self;

    /**
     * Appends one local and its shadow in a single O(1) step, updating the
     * derived `localsByName` / `shadowedReverse` indexes incrementally.
     * Equivalent to `withMergedLocals([$local])->withShadowedLocal($local, $shadow)`
     * but without rebuilding either index from scratch per binding (which is
     * O(N) and makes a wide `let`/`loop` O(N^2)).
     */
    public function withLocalAndShadow(Symbol $local, Symbol $shadow): self;

    /**
     * @param array<int, Symbol> $locals
     */
    public function withoutShadowedLocals(array $locals): self;

    /**
     * @param array<int, Symbol> $locals
     */
    public function withLocals(array $locals): self;

    public function withUseGlobalReference(bool $useGlobalReference): self;

    public function withAddedRecurFrame(RecurFrame $frame): self;

    public function withDisallowRecurFrame(): self;

    public function withBoundTo(string $boundTo): self;

    /**
     * Names a `let`/`loop` binding's init after the current boundTo
     * (`ns\f.x`), keeping the def it belongs to for self-calls.
     */
    public function withBoundToBinding(string $name): self;

    /**
     * Marks a scope whose `$this` is not the def'd fn (a nested multi-arity
     * fn's class, a reify or struct method), so a call to the def's name
     * there is an ordinary call.
     */
    public function withoutSelfCall(): self;

    /**
     * The `ns\name` a call resolves to `$this` for, or null when none does.
     */
    public function getSelfCallTarget(): ?string;

    /**
     * Marks the env of a `def`-owned single-arity fn whose return-type
     * inference is deferred to `DefSymbol`. Set so `FnSymbol::analyzeSingle`
     * skips its inline {@see \Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\ReturnTypeInferrer}
     * walk (one body traversal), letting `DefSymbol` run it once after
     * param tags are grafted. Anonymous, multi-arity, and nested fns leave
     * it `false`.
     */
    public function withReturnInferenceDeferred(bool $deferred): self;

    public function getCurrentRecurFrame(): ?RecurFrame;

    /**
     * Whether a fn body or `loop` opened between the form that set boundTo
     * and this environment.
     */
    public function hasRecurFrameSinceBoundTo(): bool;

    public function getBoundTo(): string;

    public function isReturnInferenceDeferred(): bool;

    /**
     * Inside a `try` body or `catch` of the current PHP frame, where a
     * `return` does not end the frame: a `catch` or `finally` still runs in
     * it and sees its variables. A fn body starts a frame of its own.
     */
    public function withinTry(bool $withinTry): self;

    public function isWithinTry(): bool;

    public function useGlobalReference(): bool;

    public function withReturnContext(): self;

    public function withStatementContext(): self;

    public function withExpressionContext(): self;

    public function withEnvContext(ContextualEnvironmentInterface $env): self;
}
