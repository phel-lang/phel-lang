<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\BindingNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\IfNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurNode;
use Phel\Compiler\Domain\Analyzer\Ast\Reference\LocalVarReferences;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\TagResolver;

use function array_all;
use function array_map;
use function count;
use function str_replace;
use function strrpos;
use function substr;

/**
 * Publishes inferred binding tags in the order the analyzer needs them.
 *
 * @internal
 */
final class BindingTypeInferrer
{
    /**
     * Graft inferred tags onto a `let`'s bindings. Processed in order so a
     * later binding's init can read an earlier sibling's freshly grafted tag.
     * `$boundTo` is the enclosing def's `"ns\name"` (empty when anonymous),
     * used to skip a binding's own recursive self-call return tag.
     *
     * MUST run before the `let`'s body is analyzed. A `let` nested in that body
     * infers its own bindings as it is analyzed, so it can only read an outer
     * tag that is already grafted (#3040). This is the opposite constraint to
     * {@see self::graftLoopBindings}, whose bindings need the `recur` fixpoint
     * and so cannot be typed until the body exists.
     *
     * A type that comes from `new` waits for
     * {@see self::graftLetConstructorTypes}: only the body shows whether PHP
     * can overwrite the object.
     *
     * @param list<BindingNode>               $bindings
     * @param ?PersistentListInterface<mixed> $form     the `let`, to find the names whose value PHP can replace
     */
    public function graftLetBindings(array $bindings, string $boundTo = '', ?PersistentListInterface $form = null): void
    {
        $typer = new BindingInitTyper(...$this->splitBoundTo($boundTo));
        $byReference = null;
        foreach ($bindings as $binding) {
            $type = $typer->typeOf($binding->getInitExpr());
            if ($type !== null) {
                // Only now: the walk through the form is not free, and `let`s nest.
                $byReference ??= NamesTakenByReference::in($form);
                $type = isset($byReference[$binding->getSymbol()->getName()]) ? null : $type;
            }

            $this->graftBinding($binding, $type);
        }
    }

    /**
     * Tag a `let` binding that {@see self::graftLetBindings} left untagged
     * with the class it gets from `new`, when no later init and nothing in
     * the analyzed body can overwrite it (`php/ref`, a bare argument to a
     * PHP function or an unknown callee, evaluated collection metadata).
     * References built during body analysis read the published type.
     *
     * @param list<BindingNode> $bindings
     */
    public function graftLetConstructorTypes(array $bindings, AbstractNode $body): void
    {
        $typer = new BindingInitTyper();
        foreach ($bindings as $i => $binding) {
            if (TagResolver::fromMeta($binding->getSymbol()->getMeta()) !== null) {
                continue;
            }

            $type = $typer->constructorType($binding->getInitExpr());
            if ($type !== null && !$this->mayBeOverwritten($binding, $bindings, $i, $body)) {
                $this->graftBinding($binding, $type, fromConstructor: true);
            }
        }
    }

    /**
     * Graft inferred tags onto a `loop`'s bindings. A loop binding is
     * rebindable via `recur`, so a tag is kept only when the init type AND
     * every `recur` argument for that slot agree on one primitive; on any
     * disagreement or unknown arm the binding is left untyped, so the body
     * never sees an over-narrow tag.
     *
     * MUST run after the loop body is analyzed because the `recur` nodes live
     * there. The copied symbol replaces the binding's symbol for emission; an
     * environment fact publishes the type to already-built local references.
     *
     * @param list<BindingNode>   $bindings
     * @param array<string, true> $byReference names whose value PHP can replace
     */
    public function graftLoopBindings(array $bindings, AbstractNode $body, string $boundTo = '', array $byReference = []): void
    {
        $typer = new BindingInitTyper(...$this->splitBoundTo($boundTo));

        // Seed each binding's type (a user-written tag, else the inferred init
        // type) first, so a recur arg that reads a sibling counter (or the
        // binding itself, e.g. `(recur (+ i 1))`) types against the loop's own
        // bindings — the fixpoint order the return-type inferrer also relies on.
        $seeded = [];
        $fromConstructor = [];
        foreach ($bindings as $i => $binding) {
            $declared = $this->declaredTag($binding->getSymbol());
            [$type, $constructor] = $declared === null
                ? isset($byReference[$binding->getSymbol()->getName()]) ? [null, false] : $this->loopInitType($typer, $binding, $bindings, $i, $body)
                : [$declared, false];
            if ($type !== null) {
                $name = $binding->getShadow()->getName();
                $seeded[$name] = $type;
                if ($constructor) {
                    $fromConstructor[$name] = true;
                }
            }
        }

        if ($seeded === []) {
            return;
        }

        $stable = $this->inferStableRecurTypes(
            $typer,
            $body,
            array_map(static fn(BindingNode $binding): Symbol => $binding->getShadow(), $bindings),
            $seeded,
            $fromConstructor,
        );

        foreach ($bindings as $binding) {
            $name = $binding->getShadow()->getName();
            if (!isset($stable[$name])) {
                $symbol = $binding->getSymbol();
                $binding->replaceSymbol($symbol->withMeta($symbol->getMeta()?->remove(Keyword::create('tag'))));
                continue;
            }

            $this->graftBinding($binding, $stable[$name], isset($fromConstructor[$name]));
        }
    }

    /**
     * @param list<Symbol>          $params
     * @param array<string, string> $types
     * @param array<string, true>   $constructorSlots
     *
     * @return array<string, string>
     */
    public function stableRecurTypes(AbstractNode $body, array $params, array $types, array $constructorSlots = []): array
    {
        return $this->inferStableRecurTypes(new BindingInitTyper(), $body, $params, $types, $constructorSlots);
    }

    /**
     * @param list<Symbol>          $params
     * @param array<string, string> $types
     * @param array<string, true>   $constructorSlots
     *
     * @return array<string, string>
     */
    private function inferStableRecurTypes(
        BindingInitTyper $typer,
        AbstractNode $body,
        array $params,
        array $types,
        array $constructorSlots,
    ): array {
        if ($types === []) {
            return [];
        }

        $locals = $types;
        $constructorsByPosition = [];
        foreach ($params as $i => $param) {
            $name = $param->getName();
            if (isset($constructorSlots[$name])) {
                $constructorsByPosition[$i] = true;
                $locals[$name] = null;
            }
        }

        do {
            $changed = false;
            $recurArgTypes = [];
            $this->collectRecurArgTypes($typer, $body, $locals, $recurArgTypes, $constructorsByPosition);
            foreach ($params as $i => $param) {
                $name = $param->getName();
                if (!isset($types[$name]) || $this->recurArgsAgree($recurArgTypes[$i] ?? null, $types[$name])) {
                    continue;
                }

                unset($types[$name]);
                $locals[$name] = null;
                $changed = true;
            }
        } while ($changed);

        return $types;
    }

    /**
     * `null` means no `recur` rebinds this slot (it keeps its init value every
     * iteration, so the init type is exact). Otherwise every recorded arm must
     * be the init type; an unknown arm (`null` element) counts as disagreement.
     *
     * Multiple arms that all agree are fine — unlike `ReturnTypeInferrer`'s
     * stricter return-type rule, which drops a slot rebound from more than one
     * `recur` site outright. Two arms agreeing on the same primitive cannot make
     * the binding any other type, so keeping the tag is sound here.
     *
     * @param list<?string>|null $alts
     */
    private function recurArgsAgree(?array $alts, string $initType): bool
    {
        if ($alts === null) {
            return true;
        }

        return array_all($alts, static fn(?string $alt): bool => $alt === $initType);
    }

    /**
     * Walks tail-position descendants for `recur` invocations targeting the
     * enclosing loop and records each argument's inferred type per binding
     * slot. Nested loops own their own `recur`s and are skipped.
     *
     * @param array<string, ?string>    $locals
     * @param array<int, list<?string>> $types
     * @param array<int, true>          $constructorsByPosition
     */
    private function collectRecurArgTypes(BindingInitTyper $typer, AbstractNode $node, array $locals, array &$types, array $constructorsByPosition): void
    {
        if ($node instanceof RecurNode) {
            foreach ($node->getExpressions() as $i => $expr) {
                $types[$i][] = isset($constructorsByPosition[$i])
                    ? $typer->constructorType($expr)
                    : $typer->typeOf($expr, $locals);
            }

            return;
        }

        if ($node instanceof IfNode) {
            $this->collectRecurArgTypes($typer, $node->getThenExpr(), $locals, $types, $constructorsByPosition);
            $this->collectRecurArgTypes($typer, $node->getElseExpr(), $locals, $types, $constructorsByPosition);
            return;
        }

        if ($node instanceof DoNode) {
            $this->collectRecurArgTypes($typer, $node->getRet(), $locals, $types, $constructorsByPosition);
            return;
        }

        if ($node instanceof LetNode && !$node->isLoop()) {
            $this->collectRecurArgTypes($typer, $node->getBodyExpr(), $locals, $types, $constructorsByPosition);
        }
    }

    /**
     * @param list<BindingNode> $bindings
     *
     * @return array{?string, bool}
     */
    private function loopInitType(BindingInitTyper $typer, BindingNode $binding, array $bindings, int $index, AbstractNode $body): array
    {
        $init = $binding->getInitExpr();
        $plain = $typer->typeOf($init);
        if ($plain !== null) {
            return [$plain, false];
        }

        $type = $typer->constructorType($init);
        if ($type === null || $this->mayBeOverwritten($binding, $bindings, $index, $body)) {
            return [null, false];
        }

        return [$type, true];
    }

    /**
     * @param list<BindingNode> $bindings
     */
    private function mayBeOverwritten(BindingNode $binding, array $bindings, int $index, AbstractNode $body): bool
    {
        $shadow = $binding->getShadow();
        for ($i = $index + 1, $n = count($bindings); $i < $n; ++$i) {
            if (LocalVarReferences::mayBeMutated($bindings[$i]->getInitExpr(), $shadow)) {
                return true;
            }
        }

        return LocalVarReferences::mayBeMutated($body, $shadow);
    }

    /**
     * Apply a binding's effective tag. `$inferredType` is the type derived from
     * the init (or `recur`-agreed type for a loop); a user-written `:tag` on the
     * binding symbol takes precedence over it.
     */
    private function graftBinding(BindingNode $binding, ?string $inferredType, bool $fromConstructor = false): void
    {
        $declared = $this->declaredTag($binding->getSymbol());
        $tag = $declared ?? $inferredType;
        if ($tag === null) {
            return;
        }

        // Stamp an inferred tag on the binding symbol for the emitter's
        // `/** @var T */` doctag; a user-written tag is already there.
        if ($declared === null) {
            $symbol = $binding->getSymbol();
            $binding->getEnv()->publishInferredType($symbol, $tag, $fromConstructor);
            $binding->replaceSymbol($this->withTag($symbol, $tag));
        }

        // Mirror onto the shadow — the unique instance a reference resolves to
        // (LetEmitter names the variable after it). Binding the tag there lets
        // `LocalVarNode::getInferredType` read it exactly, so a name reused in a
        // nested scope no longer inherits the outer binding's tag.
        $shadow = $binding->getShadow();
        $binding->getEnv()->publishInferredType($shadow, $tag, $fromConstructor);
        // Keep constructor provenance in the environment when another binding reads this shadow.
        if (!$fromConstructor) {
            $binding->replaceShadow($this->withTag($shadow, $tag));
        }
    }

    private function declaredTag(Symbol $symbol): ?string
    {
        return TagResolver::fromMeta($symbol->getMeta());
    }

    /**
     * Splits a `"namespace\\name"` bound-to string (the enclosing def, set by
     * {@see DefSymbol}) into the analyzer's dot-separated namespace and bare
     * name, matching {@see GlobalVarNode::getNamespace()}. Returns `[null, null]`
     * for an anonymous fn so the self-call guard never fires spuriously.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function splitBoundTo(string $boundTo): array
    {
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

    private function withTag(Symbol $symbol, string $type): Symbol
    {
        $merged = ($symbol->getMeta() ?? Phel::map())->put(Keyword::create('tag'), Symbol::create($type));

        return $symbol->withMeta($merged);
    }
}
