<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use Phel\Lang\Collections\Struct\AbstractPersistentStruct;

/**
 * Shaped like `(defstruct s [keyEncoder b])`: not readonly, so `put` is the
 * base class's.
 */
final class PlainKeyEncoderFieldStruct extends AbstractPersistentStruct
{
    protected const array ALLOWED_KEYS = ['keyEncoder', 'b'];

    public function __construct(
        protected mixed $keyEncoder,
        protected mixed $b,
    ) {
        parent::__construct();
    }
}
