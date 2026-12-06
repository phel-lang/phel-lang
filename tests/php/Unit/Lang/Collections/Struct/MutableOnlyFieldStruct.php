<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use Phel\Lang\Collections\Struct\AbstractPersistentStruct;

/**
 * A hand-written subclass may mark a property mutable without listing it as
 * a field; generated structs never do.
 */
final class MutableOnlyFieldStruct extends AbstractPersistentStruct
{
    protected const array ALLOWED_KEYS = ['id'];

    protected const array MUTABLE_KEYS = ['revision'];

    public function __construct(
        protected mixed $id,
        protected mixed $revision = 0,
    ) {
        parent::__construct();
    }

    public function revision(): mixed
    {
        return $this->revision;
    }
}
