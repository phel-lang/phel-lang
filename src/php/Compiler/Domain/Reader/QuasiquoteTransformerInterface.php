<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader;

/**
 * @internal
 */
interface QuasiquoteTransformerInterface
{
    public function transform(mixed $form): mixed;
}
