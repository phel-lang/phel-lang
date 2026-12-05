<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections;

use Phel\Lang\EqualizerInterface;

final class CountingEqualizer implements EqualizerInterface
{
    public int $calls = 0;

    public function equals(mixed $a, mixed $b): bool
    {
        ++$this->calls;

        return $a === $b;
    }

    public function equalsKey(mixed $a, mixed $b): bool
    {
        return $this->equals($a, $b);
    }
}
