<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Parser;

/**
 * How deep the parser is in nested forms and reader prefixes. Every phase
 * after parsing recurses once per level, so input nested deep enough
 * exhausts the stack and kills the process instead of throwing. Source never
 * gets near the limit; untrusted data read through `phel.edn` can.
 *
 * @internal
 */
final class NestingDepth
{
    public const int MAX = 1024;

    private int $depth = 0;

    /**
     * Opens one level. Returns false, without opening it, at the limit.
     */
    public function enter(): bool
    {
        if ($this->depth >= self::MAX) {
            return false;
        }

        ++$this->depth;

        return true;
    }

    public function leave(): void
    {
        --$this->depth;
    }
}
