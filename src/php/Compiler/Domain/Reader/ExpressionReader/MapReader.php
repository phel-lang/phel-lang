<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader\ExpressionReader;

use Phel;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Parser\Node\ListNode;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;

use function count;

/**
 * @internal
 */
final readonly class MapReader
{
    public function __construct(private ReaderInterface $reader) {}

    /**
     * @return PersistentMapInterface<mixed, mixed>
     */
    public function read(ListNode $node, NodeInterface $root): PersistentMapInterface
    {
        $values = [];
        $keys = [];
        $keyNodes = [];
        foreach ($node->getChildren() as $child) {
            if ($child instanceof TriviaNodeInterface) {
                continue;
            }

            $value = $this->reader->readExpression($child, $root);
            if (count($values) % 2 === 0) {
                $value = $this->qualifyKey($value, $node->getMapNamespace());
                $keys[] = $value;
                $keyNodes[] = $child;
            }

            $values[] = $value;
        }

        if (count($values) % 2 !== 0) {
            throw ReaderException::forNode($node, $root, 'Maps must have an even number of parameters');
        }

        $map = Phel::map(...$values);
        DuplicateKeyGuard::assertUnique($keys, $keyNodes, $map->count(), $root);

        return $map
            ->setStartLocation($node->getStartLocation())
            ->setEndLocation($node->getEndLocation());
    }

    /**
     * In `#:ns{...}` a keyword or symbol key without a namespace takes `ns`,
     * and the `_` namespace removes it, as in Clojure.
     */
    private function qualifyKey(mixed $key, ?string $mapNamespace): mixed
    {
        if ($mapNamespace === null || (!$key instanceof Keyword && !$key instanceof Symbol)) {
            return $key;
        }

        $namespace = match ($key->getNamespace()) {
            null => $mapNamespace,
            '_' => null,
            default => $key->getNamespace(),
        };

        if ($namespace === $key->getNamespace()) {
            return $key;
        }

        return $key instanceof Keyword
            ? Keyword::create($key->getName(), $namespace)
            : Symbol::createForNamespace($namespace, $key->getName());
    }
}
