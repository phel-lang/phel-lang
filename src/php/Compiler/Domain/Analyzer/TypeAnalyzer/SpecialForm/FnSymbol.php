<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurFrame;
use Phel\Compiler\Domain\Analyzer\Ast\Reference\LocalVarReferences;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\InlinedCalls;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\TailCallRewriter;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\ReadModel\FnSymbolTuple;
use Phel\Compiler\Domain\Emitter\OutputEmitter\ByRefLocalCollector;
use Phel\Compiler\Domain\Emitter\OutputEmitter\YieldDetector;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\TagResolver;

use function array_any;
use function array_filter;
use function array_flip;
use function array_intersect;
use function count;
use function in_array;
use function sprintf;
use function strtolower;

/**
 * (fn name? [params] body) or (fn name? ([params] body)+).
 *
 * Creates an anonymous function (closure). When a leading name symbol is
 * supplied (Clojure-style `(fn name ...)`), the name is bound as a local
 * inside the body so the function can refer to itself for recursion
 * (e.g. `(fn fact [n] (if (zero? n) 1 (* n (fact (dec n)))))`).
 *
 * @internal
 */
final readonly class FnSymbol implements SpecialFormAnalyzerInterface
{
    private FnPrePostConditionRewriter $prePostRewriter;

    public function __construct(
        private AnalyzerInterface $analyzer,
        bool $assertsEnabled = true,
        private ReturnTypeInferrer $returnTypeInferrer = new ReturnTypeInferrer(),
        private TailCallRewriter $tailCallRewriter = new TailCallRewriter(),
    ) {
        $this->prePostRewriter = new FnPrePostConditionRewriter($assertsEnabled);
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): AbstractNode
    {
        if (count($list) < 2) {
            throw AnalyzerException::wrongArity($list, '(fn [params] body ...)');
        }

        [$name, $list] = $this->extractOptionalName($list);
        if (count($list) < 2) {
            throw AnalyzerException::wrongArity($list, '(fn name? [params] body ...)');
        }

        $second = $list->get(1);
        if ($second instanceof PersistentVectorInterface) {
            return $this->analyzeSingle($list, $env, $name);
        }

        if (!($second instanceof PersistentListInterface)) {
            throw AnalyzerException::withLocation("Second argument of 'fn must be a vector", $list, errorCode: ErrorCode::TYPE_ERROR);
        }

        // Children compile to methods of the multi-arity class
        // (`MultiFnAsClassEmitter`), never in the parent's own position, so
        // they are analyzed in expression context rather than inheriting a
        // return context meant for the parent.
        $childEnv = $env->withExpressionContext();
        // Nested in a def'd fn, this compiles to its own class, so `$this` in
        // its arities is this fn, not the def: a call to the def's name must
        // not resolve as a self-call (#3983).
        if ($env->hasRecurFrameSinceBoundTo()) {
            $childEnv = $childEnv->withoutSelfCall();
        }

        $fnNodes = [];
        $fixedArities = [];
        $hasVariadic = false;
        $count = count($list);
        for ($i = 1; $i < $count; ++$i) {
            $clause = $list->get($i);
            if (!($clause instanceof PersistentListInterface)) {
                throw AnalyzerException::withLocation('Invalid fn clause', $list);
            }

            $fnNode = $this->analyzeSingle(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN)->copyLocationFrom($clause),
                    ...$clause->toArray(),
                ])->copyLocationFrom($clause),
                $childEnv,
                $name,
            );

            if ($name instanceof Symbol) {
                $fnNode->markAsMultiArityChild();
            }

            if ($fnNode->isVariadic()) {
                if ($hasVariadic) {
                    throw AnalyzerException::withLocation('Only one variadic overload allowed', $clause, errorCode: ErrorCode::INVALID_SPECIAL_FORM);
                }

                if ($i !== $count - 1) {
                    throw AnalyzerException::withLocation('Variadic overload must be the last one', $clause, errorCode: ErrorCode::INVALID_SPECIAL_FORM);
                }

                $hasVariadic = true;
            } else {
                // Each fixed arity compiles to its own `invokeArityN` method.
                $arity = count($fnNode->getParams());
                if (isset($fixedArities[$arity])) {
                    $signature = $clause->first();
                    throw AnalyzerException::withLocation(
                        "Can't have 2 overloads with the same arity",
                        $signature instanceof PersistentVectorInterface ? $signature : $clause,
                        errorCode: ErrorCode::INVALID_SPECIAL_FORM,
                    );
                }

                $fixedArities[$arity] = true;
            }

            $fnNodes[] = $fnNode;
        }

        $node = new MultiFnNode($env, $fnNodes, $list->getStartLocation(), $name);
        LostReferenceWarner::warn($node);

        return $node;
    }

    /**
     * Clojure's `fn` allows an optional leading name symbol:
     *   `(fn name? [params] body)` or `(fn name? ([params] body)+)`.
     *
     * Extracts the name (if present) and returns it alongside a rebuilt list
     * that has the name removed so the rest of the pipeline can process the
     * arguments uniformly. The rebuilt list reuses the source location of the
     * original so error reporting still points at the user's form.
     *
     * @param PersistentListInterface<mixed> $list
     *
     * @return array{0: ?Symbol, 1: PersistentListInterface<mixed>}
     */
    private function extractOptionalName(PersistentListInterface $list): array
    {
        $second = $list->get(1);
        if (!($second instanceof Symbol)) {
            return [null, $list];
        }

        $elements = [];
        $count = count($list);
        for ($i = 0; $i < $count; ++$i) {
            if ($i === 1) {
                continue;
            }

            $elements[] = $list->get($i);
        }

        return [$second, Phel::list($elements)->copyLocationFrom($list)];
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private function analyzeSingle(
        PersistentListInterface $list,
        NodeEnvironmentInterface $env,
        ?Symbol $name = null,
    ): FnNode {
        $list = $this->canonicalizeTags($list);
        $paramVector = $this->verifyArguments($list);

        $fnSymbolTuple = FnSymbolTuple::createWithTuple($list);
        $recurFrame = new RecurFrame($fnSymbolTuple->params());

        // If the fn's name collides with one of its parameters, the parameter
        // shadows the self-reference in the body — there is no way to reach
        // the outer fn from within its own body. Drop the self-binding so we
        // don't emit a colliding `use (&$name)` / `$name = $this;`.
        $effectiveName = $this->resolveEffectiveName($name, $fnSymbolTuple->bindingParams());

        $selfBinding = $effectiveName instanceof Symbol && LocalBindingName::isReserved($effectiveName)
            ? Symbol::gen('__phel_self_')->copyLocationFrom($effectiveName)
            : $effectiveName;

        $declaredReturnType = $this->extractReturnType($paramVector);
        $inlinedBefore = InlinedCalls::count();
        $body = $this->analyzeBody($fnSymbolTuple, $recurFrame, $env, $declaredReturnType === 'void', $effectiveName, $selfBinding);
        if ($declaredReturnType !== null && !TagCompatibility::holdsAnInlinedCall(array_last($fnSymbolTuple->parentListBody()), $inlinedBefore)) {
            $tailType = TagCompatibility::tailLiteralType($body);
            // A `void` call answers nil, so a nil tail (an empty body included)
            // contradicts nothing; a no-op interface method is written that way.
            $isVoidAnsweringNil = $declaredReturnType === 'void' && $tailType === 'nil';
            if ($tailType !== null && !$isVoidAnsweringNil && !TagCompatibility::accepts($declaredReturnType, $tailType)) {
                throw AnalyzerException::withLocation(
                    sprintf("Fn return type '%s' is incompatible with tail expression of type '%s'", $declaredReturnType, $tailType),
                    $list,
                    errorCode: ErrorCode::TYPE_ERROR,
                );
            }
        }

        [$selfNs, $selfNameStr] = $this->splitBoundTo($env->getBoundTo());

        // A fn nested in the def'd fn's body inherits its boundTo, but a call
        // to the def name there is a call to the outer fn, not a jump in this
        // one: rewriting it as `recur` loops forever (#3959).
        if ($this->analyzer->getOptimizationLevel() >= 2
            && !$env->hasRecurFrameSinceBoundTo()
            && $selfNs !== null
            && $selfNameStr !== null
            && !$fnSymbolTuple->isVariadic()
            && !$name instanceof Symbol
            && !array_any($fnSymbolTuple->params(), static fn(Symbol $param): bool => in_array(TagResolver::fromMeta($param->getMeta()), ['int', 'float'], true))
            && !new YieldDetector(failClosed: false)->containsYield($body)
            && array_intersect($this->paramsCheckedOnACall($fnSymbolTuple->params()), new ByRefLocalCollector()->collect($body)) === []
        ) {
            [$body] = $this->tailCallRewriter->rewrite(
                $body,
                $recurFrame,
                $selfNs,
                $selfNameStr,
                count($fnSymbolTuple->params()),
                $fnSymbolTuple->isVariadic(),
                $this->paramsCheckedOnACall($fnSymbolTuple->params()),
            );
        }

        $declaredTypes = [];
        $params = $fnSymbolTuple->params();
        $restIndex = $fnSymbolTuple->isVariadic() ? count($params) - 1 : null;
        foreach ($params as $i => $param) {
            $tag = TagResolver::fromMeta($param->getMeta());
            if ($i !== $restIndex && in_array($tag, ['int', 'float'], true)) {
                $declaredTypes[$param->getName()] = $tag;
            }
        }

        $stableTypes = new BindingTypeInferrer()->stableRecurTypes($body, $fnSymbolTuple->params(), $declaredTypes);
        foreach ($body->getEnv()->getLocals() as $local) {
            if (isset($stableTypes[$local->getName()])) {
                $body->getEnv()->publishInferredType($local, $stableTypes[$local->getName()]);
            }
        }

        $returnType = $declaredReturnType
            ?? $this->returnTypeInferrer->infer(
                $body,
                $fnSymbolTuple->params(),
                $fnSymbolTuple->isVariadic(),
                $selfNs,
                $selfNameStr,
            );

        return new FnNode(
            $env,
            $fnSymbolTuple->params(),
            $body,
            $this->buildUsesFromEnv($env, $fnSymbolTuple, $body, $effectiveName),
            $fnSymbolTuple->isVariadic(),
            $recurFrame->isActive(),
            $list->getStartLocation(),
            $selfBinding,
            $returnType,
            $paramVector,
        );
    }

    /**
     * A jump assigns the arguments: PHP checks no type then, and writes through
     * a `^:by-ref` parameter into the variable of the caller.
     *
     * @param list<Symbol> $params
     *
     * @return array<int, string>
     */
    private function paramsCheckedOnACall(array $params): array
    {
        $checked = [];
        foreach ($params as $i => $param) {
            if (TagResolver::fromMeta($param->getMeta()) !== null || $param->getMeta()?->find(Keyword::create('by-ref')) === true) {
                $checked[$i] = $param->getName();
            }
        }

        return $checked;
    }

    /**
     * Splits a `boundTo` string of the form `"namespace\\name"` (set by
     * `DefSymbol` when analyzing a `(defn ...)` body) into the analyzer's
     * dot-separated namespace + bare name. Returns `[null, null]` when
     * the fn is anonymous: cross-fn self-skip needs both halves to fire.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function splitBoundTo(string $boundTo): array
    {
        if ($boundTo === '') {
            return [null, null];
        }

        $pos = strrpos($boundTo, '\\');
        if ($pos === false) {
            return [null, null];
        }

        $ns = str_replace('\\', '.', substr($boundTo, 0, $pos));
        $name = substr($boundTo, $pos + 1);
        if ($ns === '' || $name === '') {
            return [null, null];
        }

        return [$ns, $name];
    }

    /**
     * Resolves the params' and return tag's `:use` imports against this
     * namespace before anything reads them ({@see TagCanonicalizer}).
     *
     * @param PersistentListInterface<mixed> $list
     *
     * @return PersistentListInterface<mixed>
     */
    private function canonicalizeTags(PersistentListInterface $list): PersistentListInterface
    {
        $paramVector = $this->verifyArguments($list);
        $this->rejectReturnOnlyParamTags($paramVector);
        $canonical = TagCanonicalizer::paramVector($paramVector, $this->analyzer);
        TypeTagGuard::assertParamVector($canonical, $this->analyzer);
        if ($canonical === $paramVector) {
            return $list;
        }

        $elements = $list->toArray();
        $elements[1] = $canonical;

        return Phel::list($elements)
            ->copyLocationFrom($list)
            ->withMeta($list->getMeta());
    }

    /**
     * PHP accepts `void` and `never` only as return types.
     *
     * @param PersistentVectorInterface<mixed> $paramVector
     */
    private function rejectReturnOnlyParamTags(PersistentVectorInterface $paramVector): void
    {
        foreach ($paramVector as $param) {
            if (!$param instanceof Symbol) {
                continue;
            }

            $tag = TagResolver::fromMeta($param->getMeta());
            if ($tag !== null && in_array(strtolower($tag), ['void', 'never'], true)) {
                throw AnalyzerException::withLocation(
                    sprintf('Parameter %s cannot be tagged ^%s: PHP allows %s only as a return type', $param->getName(), $tag, $tag),
                    $param,
                    errorCode: ErrorCode::INVALID_SPECIAL_FORM,
                );
            }
        }
    }

    /**
     * @param PersistentVectorInterface<mixed> $paramVector
     */
    private function extractReturnType(PersistentVectorInterface $paramVector): ?string
    {
        return TagResolver::fromMeta($paramVector->getMeta());
    }

    /**
     * @param list<Symbol> $params
     */
    private function resolveEffectiveName(?Symbol $name, array $params): ?Symbol
    {
        if (!$name instanceof Symbol) {
            return null;
        }

        foreach ($params as $param) {
            if (NodeEnvironment::localKey($param) === NodeEnvironment::localKey($name)) {
                return null;
            }
        }

        return $name;
    }

    /**
     * @param PersistentListInterface<mixed> $list
     *
     * @return PersistentVectorInterface<mixed>
     */
    private function verifyArguments(PersistentListInterface $list): PersistentVectorInterface
    {
        if (count($list) < 2) {
            throw AnalyzerException::wrongArity($list, '(fn [params] body ...)');
        }

        $paramVector = $list->get(1);
        if (!$paramVector instanceof PersistentVectorInterface) {
            throw AnalyzerException::withLocation("Second argument of 'fn must be a vector", $list, errorCode: ErrorCode::TYPE_ERROR);
        }

        return $paramVector;
    }

    /**
     * A `^void` fn compiles to a PHP `: void` function, which may not return a
     * value, so its body is analysed in statement context: the tail runs for
     * effect and the call answers nil (#3363).
     */
    private function analyzeBody(
        FnSymbolTuple $fnSymbolTuple,
        RecurFrame $recurFrame,
        NodeEnvironmentInterface $env,
        bool $isVoid,
        ?Symbol $name,
        ?Symbol $selfBinding,
    ): AbstractNode {
        $listBody = $fnSymbolTuple->parentListBody();

        $body = $this->prePostRewriter->rewrite(
            $listBody,
            fn(array $strippedBody): PersistentListInterface => $fnSymbolTuple->lets() === []
                ? $this->createDoTupleWithBody($strippedBody)
                : $this->createLetTupleWithBody($fnSymbolTuple, $strippedBody),
        );

        $locals = [];
        $generated = $fnSymbolTuple->generatedParams();
        $params = $fnSymbolTuple->params();
        $restIndex = $fnSymbolTuple->isVariadic() ? count($params) - 1 : null;
        foreach ($params as $i => $param) {
            $tag = TagResolver::fromMeta($param->getMeta());
            if ($tag !== null && ($i === $restIndex || in_array($tag, ['int', 'float'], true))) {
                // A rest tag types each argument, not the collected rest; and
                // parameter types hold at entry, while recur can rebind a promoted value.
                $param = $param->withMeta($param->getMeta()?->remove(Keyword::create('tag')));
            }

            $locals[] = $generated[$i] ?? $param;
            if (isset($generated[$i])) {
                $params[$i] = $param;
            }
        }

        if ($name instanceof Symbol) {
            // Bind the fn's own name as a local inside the body so self-recursion
            // resolves to a LocalVarNode (which the emitter turns into the
            // self-binding variable / $this) instead of a global lookup.
            $locals = [$name, ...$locals];
        }

        $withLocals = $env->withMergedLocals($locals);
        foreach ($generated as $i => $original) {
            $withLocals = $withLocals->withShadowedLocal($original, $params[$i]);
        }

        if ($name instanceof Symbol && $selfBinding instanceof Symbol && $name !== $selfBinding) {
            $withLocals = $withLocals->withShadowedLocal($name, $selfBinding);
        }

        $bodyEnv = ($isVoid ? $withLocals->withStatementContext() : $withLocals->withReturnContext())
            ->withAddedRecurFrame($recurFrame)
            // A fn body is a PHP frame of its own.
            ->withinTry(false);

        return $this->analyzer->analyze($body, $bodyEnv);
    }

    /**
     * @param array<int, mixed> $body
     *
     * @return PersistentListInterface<mixed>
     */
    private function createDoTupleWithBody(array $body): PersistentListInterface
    {
        return Phel::list([
            (Symbol::create(Symbol::NAME_DO))->copyLocationFrom($body),
            ...$body,
        ])->copyLocationFrom($body);
    }

    /**
     * @param array<int, mixed> $listBody
     *
     * @return PersistentListInterface<mixed>
     */
    private function createLetTupleWithBody(FnSymbolTuple $fnSymbolTuple, array $listBody): PersistentListInterface
    {
        return Phel::list([
            (Symbol::create(Symbol::NAME_LET))->copyLocationFrom($listBody),
            Phel::vector($fnSymbolTuple->lets())->copyLocationFrom($listBody),
            ...$listBody,
        ])->copyLocationFrom($listBody);
    }

    /**
     * @return list<Symbol>
     */
    private function buildUsesFromEnv(
        NodeEnvironmentInterface $env,
        FnSymbolTuple $fnSymbolTuple,
        AbstractNode $body,
        ?Symbol $name = null,
    ): array {
        $excluded = $fnSymbolTuple->bindingParams();
        if ($name instanceof Symbol) {
            // The fn's own name is introduced into the body's local scope but
            // must never be captured as a `use (...)` for the compiled closure:
            // it is provided by the self-binding emission path instead.
            $excluded = [$name, ...$excluded];
        }

        $excludedKeys = array_flip(array_map(NodeEnvironment::localKey(...), $excluded));
        $candidates = array_values(array_filter(
            $env->getLocals(),
            static fn(Symbol $local): bool => !isset($excludedKeys[NodeEnvironment::localKey($local)]),
        ));

        // A captured value lives as long as the closure, so capture only the
        // locals the body names. A body with a node the scanner cannot read
        // keeps every local. A reference to a shadowed local carries the
        // shadow's name, not the source name.
        $referenced = LocalVarReferences::collect($body);
        if ($referenced === null) {
            return $candidates;
        }

        $referenced = array_flip($referenced);

        return array_values(array_filter(
            $candidates,
            static fn(Symbol $local): bool => isset($referenced[$local->getName()])
                || isset($referenced[$env->getShadowed($local)?->getName() ?? '']),
        ));
    }

}
