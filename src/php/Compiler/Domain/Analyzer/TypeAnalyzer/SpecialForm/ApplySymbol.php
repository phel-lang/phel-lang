<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\ApplyNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\WithAnalyzerTrait;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\TypeInterface;

use function count;

/**
 * (apply f args).
 *
 * Calls f with args spread as individual arguments.
 *
 * @internal
 */
final class ApplySymbol implements SpecialFormAnalyzerInterface
{
    use WithAnalyzerTrait;

    /**
     * @param PersistentListInterface<mixed> $list
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): ApplyNode
    {
        if (count($list) < 3) {
            throw AnalyzerException::wrongArity($list, '(apply f x ... args)');
        }

        /** @var PersistentListInterface<mixed> $data */
        $data = $list->rest();
        /** @var bool|float|int|string|TypeInterface|null $fnExpr */
        $fnExpr = $data->first();
        /** @var PersistentListInterface<mixed> $args */
        $args = $data->rest();

        $fn = $this->fnExpr($fnExpr, $env);
        $argNodes = $this->arguments($args, $env);
        MacroArgumentWarner::warn('apply', [$fn, ...$argNodes], $env);

        return new ApplyNode($env, $fn, $argNodes, $list->getStartLocation());
    }

    /**
     * Analyze the function expression of the apply special form.
     */
    private function fnExpr(float|bool|int|string|TypeInterface|null $x, NodeEnvironmentInterface $env): AbstractNode
    {
        return $this->analyzer->analyze(
            $x,
            $env->withExpressionContext()->withDisallowRecurFrame(),
        );
    }

    /**
     * @param PersistentListInterface<mixed> $argsList
     *
     * @return list<AbstractNode>
     */
    private function arguments(PersistentListInterface $argsList, NodeEnvironmentInterface $env): array
    {
        $args = [];

        foreach ($argsList as $element) {
            /** @var bool|float|int|string|TypeInterface|null $element */
            $args[] = $this->fnExpr($element, $env);
        }

        return $args;
    }
}
