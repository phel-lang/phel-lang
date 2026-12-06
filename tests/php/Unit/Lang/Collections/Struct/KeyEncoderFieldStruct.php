<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use JsonSerializable;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Struct\AbstractPersistentStruct;

/**
 * Shaped like `(defstruct ^{:php/json true :php/readonly true} s [keyEncoder b])`:
 * the field shares its name with a private property of the base class. The
 * generated `put` is kept, as a readonly property cannot be written on a copy.
 */
final class KeyEncoderFieldStruct extends AbstractPersistentStruct implements JsonSerializable
{
    protected const array ALLOWED_KEYS = ['keyEncoder', 'b'];

    public function __construct(
        protected readonly mixed $keyEncoder,
        protected readonly mixed $b,
    ) {
        parent::__construct();
    }

    public function put($key, $value): PersistentMapInterface
    {
        $stringKey = $this->validateKey($key);

        return new self(
            $stringKey === 'keyEncoder' ? $value : $this->keyEncoder,
            $stringKey === 'b' ? $value : $this->b,
        );
    }

    public function jsonSerialize(): array
    {
        return ['keyEncoder' => $this->keyEncoder, 'b' => $this->b];
    }
}
