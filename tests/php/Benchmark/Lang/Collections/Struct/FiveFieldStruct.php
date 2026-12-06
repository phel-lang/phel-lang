<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang\Collections\Struct;

use Phel\Lang\Collections\Struct\AbstractPersistentStruct;

final class FiveFieldStruct extends AbstractPersistentStruct
{
    protected const array ALLOWED_KEYS = ['a', 'b', 'c', 'd', 'e'];

    public function __construct(
        protected mixed $a,
        protected mixed $b,
        protected mixed $c,
        protected mixed $d,
        protected mixed $e,
    ) {
        parent::__construct();
    }
}
