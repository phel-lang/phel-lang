<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use Phel\Lang\Collections\Struct\AbstractPersistentStruct;

final class MungedFieldStruct extends AbstractPersistentStruct
{
    protected const array ALLOWED_KEYS = ['my-field', 'ok?', 'this'];

    protected const array MUTABLE_KEYS = ['ok?'];

    public function __construct(
        protected mixed $my_field,
        protected mixed $ok_QMARK_,
        protected mixed $__phel_this,
    ) {
        parent::__construct();
    }
}
