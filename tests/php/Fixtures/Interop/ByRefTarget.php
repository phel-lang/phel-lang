<?php

declare(strict_types=1);

namespace PhelTest\Fixtures\Interop;

/**
 * Exposes a by-reference parameter so the Phel-level `php/ref` interop tests
 * can observe a write made through an output parameter.
 */
final class ByRefTarget
{
    /** @var list<mixed> */
    private array $held = [];

    public function writeInto(mixed &$out, mixed $value): void
    {
        $out = $value;
    }

    /**
     * Keeps the reference, as `PDOStatement::bindParam` does, so a later read
     * shows the variable's value at that time.
     */
    public function hold(mixed &$ref): void
    {
        $this->held[] = &$ref;
    }

    /**
     * @return list<mixed>
     */
    public function heldValues(): array
    {
        return array_values($this->held);
    }
}
