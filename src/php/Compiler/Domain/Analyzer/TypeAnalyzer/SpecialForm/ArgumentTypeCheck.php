<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\InlinedCalls;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Shared\Exceptions\ErrorCode;

use function count;
use function is_string;
use function sprintf;

/**
 * Reports a literal argument that cannot have the type of its parameter.
 *
 * @internal
 */
final class ArgumentTypeCheck
{
    /**
     * @param list<AbstractNode>             $args
     * @param PersistentListInterface<mixed> $list
     * @param int                            $inlinedBefore {@see InlinedCalls::count()} before the arguments were analysed
     */
    public static function verify(
        GlobalVarNode $f,
        array $args,
        PersistentListInterface $list,
        int $inlinedBefore,
    ): void {
        $meta = $f->getMeta();
        $paramTags = $meta->find(Keyword::create('param-tags'));
        if (!$paramTags instanceof PersistentVectorInterface) {
            return;
        }

        $tagsCount = count($paramTags);
        foreach ($args as $i => $arg) {
            if ($i >= $tagsCount) {
                return;
            }

            $tag = self::tagAt($paramTags, $i);
            if ($tag !== null && !TagCompatibility::holdsAnInlinedCall($list->get($i + 1), $inlinedBefore)) {
                self::ensureLiteralMatchesTag($f, $list, $i, $arg, $tag);
            }
        }
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private static function ensureLiteralMatchesTag(
        GlobalVarNode $f,
        PersistentListInterface $list,
        int $i,
        AbstractNode $arg,
        string $tag,
    ): void {
        $literalType = TagCompatibility::literalTypeOf($arg);
        if ($literalType === null || TagCompatibility::accepts($tag, $literalType)) {
            return;
        }

        throw AnalyzerException::withLocation(
            'Arg #' . ($i + 1) . " to '" . $f->getName()->getName()
            . sprintf("' has type '%s' but param is tagged '%s'", $literalType, $tag),
            $list,
            errorCode: ErrorCode::TYPE_ERROR,
        );
    }

    /**
     * @param PersistentVectorInterface<mixed> $vec
     */
    private static function tagAt(PersistentVectorInterface $vec, int $i): ?string
    {
        if ($i >= count($vec)) {
            return null;
        }

        $tag = $vec->get($i);
        return is_string($tag) && $tag !== '' ? $tag : null;
    }
}
