<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use function array_chunk;
use function count;
use function intdiv;
use function max;

/**
 * One immutable block of a PHP array that `LazySeq::fromArray` and
 * `ChunkedSeq::fromArray` walk, linked to the block after it. A step holds
 * its block and an index, so a held tail keeps only its block and the ones
 * after it, and nothing is copied or changed while the seq is walked.
 *
 * @internal
 *
 * @template-covariant T
 */
final readonly class ArrayBlock
{
    private const int MIN_ELEMENTS = 256;

    // Freeing an unread chain recurses once per block, so the chain stays this short.
    private const int MAX_BLOCKS = 1024;

    /**
     * @param list<T>            $items
     * @param ArrayBlock<T>|null $next
     */
    private function __construct(
        public array $items,
        public ?self $next,
    ) {}

    /**
     * How many of `$count` elements go in one block.
     */
    public static function elementsPerBlock(int $count): int
    {
        return max(self::MIN_ELEMENTS, intdiv($count + self::MAX_BLOCKS - 1, self::MAX_BLOCKS));
    }

    /**
     * Splits a non-empty array into blocks of `$itemsPerBlock` items, first block
     * first. `array_chunk` keeps PHP references in place, as `array_slice` does.
     *
     * @template TItem
     *
     * @param non-empty-array<array-key, TItem> $items
     *
     * @return ArrayBlock<TItem>
     */
    public static function chain(array $items, int $itemsPerBlock): self
    {
        $blocks = array_chunk($items, max(1, $itemsPerBlock));
        $next = null;
        for ($i = count($blocks) - 1; $i > 0; --$i) {
            $next = new self($blocks[$i], $next);
        }

        return new self($blocks[0], $next);
    }

    /**
     * The block and index `$step` items after `$index`, or a null block at the end.
     *
     * @return array{?ArrayBlock<T>, int}
     */
    public function after(int $index, int $step = 1): array
    {
        return $index + $step < count($this->items) ? [$this, $index + $step] : [$this->next, 0];
    }
}
