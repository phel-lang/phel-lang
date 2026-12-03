<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\QuoteNode;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;

use function count;

/**
 * Call-site eligibility for the `phel.core` atom accessors (`deref`,
 * `reset!`) that {@see NodeEmitter\CallEmitter}
 * lowers to a direct `php/->` method call instead of a registry dispatch.
 *
 * @internal
 */
final readonly class AtomMethodSpecialization
{
    private function __construct() {}

    /**
     * `(deref x)` 1-arg / `(reset! v val)` 2-arg — runtime bodies are
     * single `php/->` method calls. Direct emission saves the registry
     * lookup + adapter frame. The 3-arg deref overload (timeout) keeps
     * the runtime dispatch because its body is a cond chain. Returns
     * the (method, arg-indices-after-target) tuple, or `null`.
     *
     * @return array{0: string, 1: list<int>}|null
     */
    public static function atomMethodCall(CallNode $node): ?array
    {
        $name = PhelCoreCall::nameOf($node);
        if ($name === null) {
            return null;
        }

        $args = $node->getArguments();
        $argc = count($args);
        if ($argc > 0 && self::isLiteralValue($args[0])) {
            return null;
        }

        if ($name === 'deref' && $argc === 1) {
            return ['deref', []];
        }

        if ($name === 'reset!' && $argc === 2) {
            return ['set', [1]];
        }

        return null;
    }

    public static function isAtomMethodCall(CallNode $node): bool
    {
        return self::atomMethodCall($node) !== null;
    }

    /**
     * A literal is never a reference, so the runtime fn handles it and throws
     * a clean error. `1->deref()` would not even parse.
     */
    private static function isLiteralValue(AbstractNode $receiver): bool
    {
        return $receiver instanceof LiteralNode
            || $receiver instanceof QuoteNode
            || $receiver instanceof VectorNode
            || $receiver instanceof MapNode
            || $receiver instanceof SetNode
            || $receiver instanceof FnNode;
    }
}
