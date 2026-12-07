<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;

use function count;

/**
 * Literal `get-in` paths become a direct subscript or a call to
 * {@see \Phel\Lang\GetIn::path()} with the keys as a PHP array.
 *
 * @internal
 */
final readonly class GetInSpecialization
{
    private function __construct() {}

    public static function isLiteralPathGetIn(CallNode $node): bool
    {
        return self::literalPathKeys($node) !== null;
    }

    /**
     * Returns the literal path key nodes for any `(get-in coll [k1 k2 …])` or
     * `(get-in coll [k1 k2 …] not-found)` call, tagged target or not, or
     * `null` when the path is not a literal vector.
     *
     * An empty path qualifies: `GetIn::path` answers the target for it, as
     * the runtime does. A path carrying metadata does not, since its meta
     * form is evaluated with the vector and the lowering never builds one.
     *
     * @return list<AbstractNode>|null
     */
    public static function literalPathKeys(CallNode $node): ?array
    {
        if (!PhelCoreCall::is($node, 'get-in')) {
            return null;
        }

        $args = $node->getArguments();
        $argc = count($args);
        if ($argc !== 2 && $argc !== 3) {
            return null;
        }

        $path = $args[1];
        if (!$path instanceof VectorNode || $path->getMeta() instanceof MapNode) {
            return null;
        }

        return $path->getArgs();
    }

    /**
     * Only the first target's type is known. A nested value may require
     * `phel.core/get` dispatch, for example to index a string by character.
     */
    public static function directSubscriptKey(CallNode $node): ?AbstractNode
    {
        $keys = self::literalPathKeys($node);
        if ($keys === null || count($keys) !== 1 || count($node->getArguments()) !== 2) {
            return null;
        }

        $tag = TagNormalizer::ofNode($node->getArguments()[0]);
        if ($tag !== PersistentMapInterface::class && $tag !== PersistentVectorInterface::class) {
            return null;
        }

        return $keys[0];
    }
}
