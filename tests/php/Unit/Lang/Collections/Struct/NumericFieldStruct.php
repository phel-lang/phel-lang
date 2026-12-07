<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use Phel\Lang\Collections\Struct\AbstractPersistentStruct;

/**
 * Field names a PHP array turns into int keys (`-1`, `-10`) beside ones it
 * keeps as strings (`-0`, `-007`). Names such as `0` or `10` munge to no
 * valid PHP property, so they cannot be struct fields.
 */
final class NumericFieldStruct extends AbstractPersistentStruct
{
    protected const array ALLOWED_KEYS = ['-1', '-10', '-0', '-007'];

    public function __construct(
        protected mixed $_1,
        protected mixed $_10,
        protected mixed $_0,
        protected mixed $_007,
    ) {
        parent::__construct();
    }
}
