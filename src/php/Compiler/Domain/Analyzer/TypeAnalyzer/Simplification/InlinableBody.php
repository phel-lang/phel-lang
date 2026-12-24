<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\ReturnTypeInferrer;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Shared\CompilerConstants;
use Phel\Shared\TagResolver;
use ReflectionFunction;
use ReflectionParameter;

use function array_any;
use function array_push;
use function count;
use function function_exists;
use function in_array;
use function ltrim;
use function strtolower;

/**
 * What {@see CallInliner} can splice of a function: the single pure expression
 * its body reduces to.
 *
 * Every answer rests on the analysed function and the metadata of its
 * definition, and neither changes afterwards. So a definition without such an
 * expression needs no tree kept for the calls that follow.
 *
 * @internal
 */
final readonly class InlinableBody
{
    /**
     * Small functions that call each other twice double with each level, and a
     * call costs little next to a body of this size.
     */
    private const int MAX_NODES = 100;

    /** They read the frame of the function that calls them. */
    private const array FRAME_FUNCTIONS = [
        'compact', 'extract', 'func_get_arg', 'func_get_args', 'func_num_args', 'get_defined_vars',
    ];

    public function __construct(
        private SymbolicPurityDetector $purity = new SymbolicPurityDetector(),
        private SpliceableBody $spliceableBody = new SpliceableBody(),
    ) {}

    /**
     * The body must be a `DoNode` with no leading statements, whose return
     * expression is structurally pure. A `^:pure` function asserts that its
     * own body is free of side effects, so the annotation is trusted instead.
     * An arity containing `recur` is a loop rather than an expression, and a
     * variadic one never matches a call by its number of arguments.
     *
     * @param PersistentMapInterface<mixed, mixed> $meta of the definition
     */
    public function of(FnNode $function, PersistentMapInterface $meta): ?AbstractNode
    {
        $body = $function->getBody();
        if ($function->getRecurs() || $function->isVariadic() || !$body instanceof DoNode || $body->getStmts() !== []) {
            return null;
        }

        $ret = $body->getRet();
        $isPure = $this->purity->isPure($ret);
        if (!$isPure && !$this->purity->isPureAnnotated($meta)) {
            return null;
        }

        return $this->canMove($ret, $isPure) && !$this->convertsItsResult($function) ? $ret : null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta of the definition
     */
    public function existsIn(FnNodeInterface $definition, PersistentMapInterface $meta): bool
    {
        $arities = $definition instanceof MultiFnNode ? $definition->getFnNodes() : [$definition];

        return array_any(
            $arities,
            fn(FnNodeInterface $arity): bool => $arity instanceof FnNode && $this->of($arity, $meta) instanceof AbstractNode,
        );
    }

    private function canMove(AbstractNode $body, bool $isPure): bool
    {
        $nodes = [$body];
        for ($i = 0; $i < count($nodes); ++$i) {
            $node = $nodes[$i];
            $children = ChildNodes::of($node);
            if ($children === null || $i === self::MAX_NODES || $this->hasMeta($node)) {
                return false;
            }

            if (!$isPure && $node instanceof CallNode && $this->dependsOnItsFrame($node->getFn())) {
                return false;
            }

            array_push($nodes, ...$children);
        }

        return true;
    }

    /**
     * The inliner rebuilds a literal without its reader metadata.
     */
    private function hasMeta(AbstractNode $node): bool
    {
        return match (true) {
            $node instanceof VectorNode, $node instanceof SetNode => $node->getMeta() instanceof MapNode,
            $node instanceof MapNode => $node->getLiteralMeta() instanceof MapNode,
            default => false,
        };
    }

    /**
     * An argument is a copy inside the function, so `^:pure` is right even when
     * the body writes to it. At the place of the call it is the caller's local.
     */
    private function dependsOnItsFrame(AbstractNode $fn): bool
    {
        return match (true) {
            $fn instanceof LiteralNode => false,
            $fn instanceof GlobalVarNode => $this->spliceableBody->takesAReference($fn),
            $fn instanceof PhpVarNode => $fn->isInfix()
                ? in_array($fn->getName(), ['=', '=&'], true)
                : !function_exists($fn->getName())
                    || in_array(strtolower(ltrim($fn->getName(), '\\')), self::FRAME_FUNCTIONS, true)
                    || $this->hasReferenceParameter(new ReflectionFunction($fn->getName())),
            default => true,
        };
    }

    private function hasReferenceParameter(ReflectionFunction $function): bool
    {
        return array_any($function->getParameters(), static fn(ReflectionParameter $p): bool => $p->isPassedByReference());
    }

    /**
     * PHP converts a result to the declared type or refuses it, which only a
     * call does. Nothing is lost when the body gives that type anyway.
     */
    private function convertsItsResult(FnNode $function): bool
    {
        $declared = TagResolver::fromMeta($function->getSourceParams()?->getMeta());

        return $declared !== null
            && ($this->callsAnUnknownFunction($function->getBody())
                || new ReturnTypeInferrer()->infer($function->getBody(), $function->getParams()) !== $declared);
    }

    /**
     * The tag of a definition such as `(def ^int g (partial f))` is a promise
     * that PHP does not check.
     */
    private function callsAnUnknownFunction(AbstractNode $node): bool
    {
        $fn = $node instanceof CallNode ? $node->getFn() : null;

        return ($fn instanceof GlobalVarNode && $fn->getNamespace() !== CompilerConstants::PHEL_CORE_NAMESPACE)
            || array_any(ChildNodes::of($node) ?? [], $this->callsAnUnknownFunction(...));
    }
}
