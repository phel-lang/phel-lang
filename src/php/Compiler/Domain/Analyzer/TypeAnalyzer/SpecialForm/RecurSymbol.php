<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurFrame;
use Phel\Compiler\Domain\Analyzer\Ast\RecurNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\InlinedCalls;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\WithAnalyzerTrait;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;

use function count;
use function sprintf;

/**
 * (recur args...).
 *
 * Jumps back to the nearest loop or fn with new argument values.
 *
 * @internal
 */
final class RecurSymbol implements SpecialFormAnalyzerInterface
{
    use WithAnalyzerTrait;

    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): RecurNode
    {
        if (!$this->isValidRecurTuple($list)) {
            throw AnalyzerException::withLocation("This is not a 'recur.", $list, errorCode: ErrorCode::RECUR_ERROR);
        }

        $currentFrame = $env->getCurrentRecurFrame();

        if (!$currentFrame instanceof RecurFrame) {
            $msg = "Can't call 'recur here. See more: https://phel-lang.org/blog/loop-and-recur";
            /** @var Symbol $recurSymbol */
            $recurSymbol = $list->get(0);
            throw AnalyzerException::withLocation($msg, $recurSymbol, errorCode: ErrorCode::RECUR_ERROR);
        }

        if (count($list) - 1 !== count($currentFrame->getParams())) {
            throw AnalyzerException::withLocation(
                "Wrong number of arguments for 'recur. Expected: "
                . count($currentFrame->getParams()) . ' args, got: ' . (count($list) - 1),
                $list,
                errorCode: ErrorCode::RECUR_ERROR,
            );
        }

        $currentFrame->setIsActive(true);

        $inlinedBefore = InlinedCalls::count();
        $expressions = $this->expressions($list, $env);
        $this->verifyParamTagsAgainstExpressions($currentFrame, $expressions, $list, $inlinedBefore);

        return new RecurNode(
            $env,
            $currentFrame,
            $expressions,
            $list->getStartLocation(),
        );
    }

    /**
     * @param PersistentListInterface<mixed> $list
     *
     * @return list<AbstractNode>
     */
    public function expressions(PersistentListInterface $list, NodeEnvironmentInterface $env): array
    {
        $expressions = [];
        $forms = $list->cdr();
        for (; $forms !== null; $forms = $forms->cdr()) {
            $expressions[] = $this->analyzer->analyze(
                $forms->first(),
                $env->withExpressionContext()->withDisallowRecurFrame(),
            );
        }

        return $expressions;
    }

    /**
     * @param list<AbstractNode>             $expressions
     * @param PersistentListInterface<mixed> $list
     */
    private function verifyParamTagsAgainstExpressions(
        RecurFrame $frame,
        array $expressions,
        PersistentListInterface $list,
        int $inlinedBefore,
    ): void {
        foreach ($frame->getParams() as $i => $param) {
            $tag = TagCompatibility::extractParamTag($param);
            if ($tag === null) {
                continue;
            }

            $arg = $expressions[$i] ?? null;
            if ($arg === null || TagCompatibility::holdsAnInlinedCall($list->get($i + 1), $inlinedBefore)) {
                continue;
            }

            $literalType = TagCompatibility::literalTypeOf($arg);
            if ($literalType === null) {
                continue;
            }

            if (!TagCompatibility::accepts($tag, $literalType)) {
                throw AnalyzerException::withLocation(
                    "'recur arg #" . ($i + 1) . sprintf(" has type '%s' but param '", $literalType)
                    . $param->getName() . sprintf("' is tagged '%s'", $tag),
                    $list,
                    errorCode: ErrorCode::RECUR_ERROR,
                );
            }
        }
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private function isValidRecurTuple(PersistentListInterface $list): bool
    {
        $head = $list->get(0);

        return $head instanceof Symbol
            && $head->getName() === Symbol::NAME_RECUR;
    }
}
