<?php

declare(strict_types=1);

namespace Phel\Api\Domain;

/**
 * What stands under the caret.
 *
 * @internal
 */
final readonly class NameAtPoint
{
    /**
     * @param string  $name  the whole name, or an empty string. A caret right behind it still counts
     * @param ?string $typed the part before the caret: an empty string where a name can start, null where none can
     */
    public function __construct(
        public string $name,
        public ?string $typed,
    ) {}
}
