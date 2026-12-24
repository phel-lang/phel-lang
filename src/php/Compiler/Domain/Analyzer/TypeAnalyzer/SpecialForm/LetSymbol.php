<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\LetSimplifier;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\DeconstructorInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;

use function count;

/**
 * (let [bindings] body).
 *
 * Introduces local bindings. Bindings are pairs of name and value.
 *
 * @internal
 */
final readonly class LetSymbol implements SpecialFormAnalyzerInterface
{
    use AnalyzeBindingsTrait;

    public function __construct(
        private AnalyzerInterface $analyzer,
        private DeconstructorInterface $deconstructor,
        private LetSimplifier $letSimplifier = new LetSimplifier(),
        private BindingTypeInferrer $bindingTypeInferrer = new BindingTypeInferrer(),
    ) {}

    /**
     * @param PersistentListInterface<mixed> $list
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): AbstractNode
    {
        $head = $list->get(0);
        if (!$head instanceof Symbol || $head->getName() !== Symbol::NAME_LET) {
            throw AnalyzerException::withLocation("This is not a 'let.", $list);
        }

        if (count($list) < 2) {
            throw AnalyzerException::wrongArity($list, '(let [bindings] body ...)');
        }

        if (!($list->get(1) instanceof PersistentVectorInterface)) {
            throw AnalyzerException::withLocation('Binding parameter must be a vector', $list, errorCode: ErrorCode::BINDING_ERROR);
        }

        if (!(count($list->get(1)) % 2 === 0)) {
            throw AnalyzerException::withLocation('Bindings must be a even number of parameters', $list, errorCode: ErrorCode::BINDING_ERROR);
        }

        $bindings = $this->deconstructor->deconstruct($list->get(1));
        $bindingData = [];
        foreach ($bindings as $binding) {
            $bindingData[] = $binding[0];
            $bindingData[] = $binding[1];
        }

        $newListData = $list->toArray();
        $newListData[1] = Phel::vector($bindingData);
        $newList = Phel::list($newListData)
            ->copyLocationFrom($list)
            ->withMeta($list->getMeta());

        return $this->analyzeLetOrLoop($newList, $env);
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private function analyzeLetOrLoop(PersistentListInterface $list, NodeEnvironmentInterface $env): AbstractNode
    {
        /** @var PersistentVectorInterface<mixed> $bindingVector */
        $bindingVector = $list->get(1);
        $bindings = $this->analyzeBindings($bindingVector, $env->withDisallowRecurFrame());

        // Infer a `:tag` from each binding's init so ops over the binding lower
        // to native PHP (a `let` cannot `recur`, so the init type holds for the
        // whole scope). Must precede the body analysis below, for the reason
        // {@see BindingTypeInferrer::graftLetBindings} states.
        //
        // Running ahead of `LetSimplifier` costs nothing: it only drops or
        // inlines whole bindings, never rewrites a surviving binding's init,
        // so a tag it would have produced afterwards is the same tag, and a
        // tag grafted onto a binding the simplifier then removes goes with it.
        $this->bindingTypeInferrer->graftLetBindings($bindings, $env->getBoundTo(), NamesTakenByReference::in($list));

        $locals = [];
        foreach ($bindings as $binding) {
            $locals[] = $binding->getSymbol();
        }

        $bodyEnv = $env->withMergedLocals($locals);
        $bodyEnv = ($env->isContext(NodeEnvironment::CONTEXT_EXPRESSION))
            ? $bodyEnv->withReturnContext()
            : $bodyEnv->withEnvContext($env);

        foreach ($bindings as $binding) {
            $bodyEnv = $bodyEnv->withLocalAndShadow($binding->getSymbol(), $binding->getShadow());
        }

        /** @var PersistentListInterface<mixed> $rest1 */
        $rest1 = $list->rest();
        /** @var PersistentListInterface<mixed> $rest2 */
        $rest2 = $rest1->rest();
        $exprs = $rest2->toArray();
        $bodyExpr = $this->analyzer->analyze(
            Phel::list([
                Symbol::create(Symbol::NAME_DO),
                ...$exprs,
            ]),
            $bodyEnv,
        );
        $this->bindingTypeInferrer->graftLetConstructorTypes($bindings, $bodyExpr);

        $node = new LetNode(
            $env,
            $bindings,
            $bodyExpr,
            $isLoop = false,
            $list->getStartLocation(),
        );

        return $this->letSimplifier->simplify($node);
    }
}
