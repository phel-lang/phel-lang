<?php

declare(strict_types=1);

namespace Phel\Shared\Parser\Node;

use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;

/**
 * The value of `::name` and `::alias/name` depends on the `ns` form of the file.
 * It is right only when that form was evaluated before this one was parsed.
 *
 * @extends AbstractAtomNode<Keyword>
 */
final class KeywordNode extends AbstractAtomNode
{
    /**
     * @param ?string $alias of `::alias/name`, empty for `::name`, and null for a keyword with one colon
     */
    public function __construct(
        string $code,
        SourceLocation $startLocation,
        SourceLocation $endLocation,
        Keyword $value,
        private readonly ?string $alias = null,
    ) {
        parent::__construct($code, $startLocation, $endLocation, $value);
    }

    public function getAlias(): ?string
    {
        return $this->alias;
    }
}
