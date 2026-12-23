<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader\ExpressionReader;

use Phel;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\MetaInterface;
use Phel\Lang\SourceLocationInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Parser\Node\MetaNode;
use Phel\Shared\Parser\Node\NodeInterface;

use function count;
use function is_string;

/**
 * @internal
 */
final readonly class MetaReader
{
    public function __construct(private ReaderInterface $reader) {}

    /**
     * @throws ReaderException
     */
    public function read(MetaNode $node, NodeInterface $root): MetaInterface
    {
        $metaExpression = $node->getMetaNode();
        $objectExpression = $node->getObjectNode();

        $meta = $this->reader->readExpression($metaExpression, $root);
        if (is_string($meta) || $meta instanceof Symbol) {
            $meta = Phel::map(Keyword::create('tag'), $meta);
        } elseif ($meta instanceof Keyword) {
            $meta = Phel::map($meta, true);
        } elseif (!$meta instanceof PersistentMapInterface) {
            throw ReaderException::forNode($node, $root, 'Metadata must be a Symbol, String, Keyword or Map');
        }

        $object = $this->reader->readExpression($objectExpression, $root);

        if (!$object instanceof MetaInterface) {
            throw ReaderException::forNode($node, $root, 'Metadata can only applied to classes that implement MetaInterface');
        }

        if ($object instanceof Keyword) {
            throw ReaderException::forNode($node, $root, 'Metadata cannot be applied to a keyword');
        }

        $objMeta = $object->getMeta() ?? Phel::map();
        foreach ($meta as $k => $v) {
            if ($k) {
                $objMeta = $objMeta->put($k, $v);
            }
        }

        $withMeta = $object->withMeta(count($objMeta) > 0 ? $objMeta : null);

        // A collection with other metadata is a new one, without a place in the source.
        return $withMeta instanceof SourceLocationInterface ? $withMeta->copyLocationFrom($object) : $withMeta;
    }
}
