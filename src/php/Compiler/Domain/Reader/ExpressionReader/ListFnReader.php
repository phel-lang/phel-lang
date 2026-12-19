<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader\ExpressionReader;

use Phel;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Parser\Node\ListNode;
use Phel\Shared\Parser\Node\NodeInterface;

use function sprintf;

/**
 * @internal
 */
final readonly class ListFnReader
{
    /**
     * `%n` makes a fn of n params, so an unbounded index such as `%99999999999`
     * would build that many symbols from a few bytes of input.
     */
    public const int MAX_ARG_INDEX = 255;

    public function __construct(private ReaderInterface $reader) {}

    /**
     * @param array<int, Symbol>|null $fnArgs
     *
     * @param-out null $fnArgs
     *
     * @return PersistentListInterface<mixed>
     */
    public function read(ListNode $node, ?array &$fnArgs, NodeInterface $root): PersistentListInterface
    {
        $body = new ListReader($this->reader)->read($node, $root);
        if ($fnArgs !== null && $fnArgs !== [] && max(array_keys($fnArgs)) > self::MAX_ARG_INDEX) {
            throw ReaderException::forNode(
                $node,
                $root,
                sprintf('Anonymous fn argument index is above the limit of %d', self::MAX_ARG_INDEX),
            );
        }

        $params = $this->extractParams($fnArgs);
        $fnArgs = null;

        return Phel::list([
            Symbol::create(Symbol::NAME_FN),
            Phel::vector($params),
            $body,
        ])->setStartLocation($node->getStartLocation())
            ->setEndLocation($node->getEndLocation());
    }

    /**
     * @param array<int, Symbol>|null $fnArgs
     *
     * @return list<Symbol>
     */
    private function extractParams(?array $fnArgs): array
    {
        if ($fnArgs === null || $fnArgs === []) {
            return [];
        }

        $params = [];

        for ($i = 1, $maxParams = max(array_keys($fnArgs)); $i <= $maxParams; ++$i) {
            if (isset($fnArgs[$i])) {
                $params[] = Symbol::createGenerated($fnArgs[$i]->getName());
            } else {
                $params[] = Symbol::gen('__phel_short_fn_undefined_');
            }
        }

        if (isset($fnArgs[0])) {
            $params[] = Symbol::create('&');
            $params[] = Symbol::createGenerated($fnArgs[0]->getName());
        }

        return $params;
    }
}
