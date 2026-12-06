<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use function array_chunk;
use function array_slice;
use function array_values;
use function count;
use function intdiv;
use function max;
use function min;

/**
 * Where `LazySeq::fromArray` and `ChunkedSeq::fromArray` are in a PHP array:
 * the unread items of the current block, the unread blocks of its segment and
 * the next segment. A step slices only its own block, so it copies at most one
 * block, and it holds no item it has passed, as a copy of the rest would.
 *
 * @internal
 *
 * @template-covariant T
 */
final readonly class ArrayBlock
{
    // Freeing an unread chain recurses once per segment, so there are at most this many.
    private const int MAX_SEGMENTS = 1024;

    /**
     * @param list<T>            $items
     * @param list<list<T>>      $blocks
     * @param ArrayBlock<T>|null $next
     */
    private function __construct(
        public array $items,
        private array $blocks,
        private ?self $next,
    ) {}

    /**
     * Splits a non-empty array into blocks of `$blockSize` items, read by position.
     * `array_values` and `array_slice` keep PHP references in place.
     *
     * @template TItem
     *
     * @param non-empty-array<array-key, TItem> $items
     *
     * @return ArrayBlock<TItem>
     */
    public static function of(array $items, int $blockSize): self
    {
        $list = array_values($items);
        $count = count($list);
        $blockSize = max(1, min($blockSize, $count));
        $blocks = [];
        for ($offset = 0; $offset < $count; $offset += $blockSize) {
            $blocks[] = array_slice($list, $offset, $blockSize);
        }

        unset($list);
        $segments = array_chunk($blocks, max(1, intdiv(count($blocks) + self::MAX_SEGMENTS - 1, self::MAX_SEGMENTS)));
        unset($blocks);
        $next = null;
        for ($i = count($segments) - 1; $i >= 0; --$i) {
            $next = new self($segments[$i][0], array_slice($segments[$i], 1), $next);
        }

        /** @var ArrayBlock<TItem> $next */
        return $next;
    }

    /**
     * The position after the first `$count` items of the current block, at most
     * all of them, or null at the end of the array.
     *
     * @return ArrayBlock<T>|null
     */
    public function drop(int $count): ?self
    {
        if ($count < count($this->items)) {
            return new self(array_slice($this->items, $count), $this->blocks, $this->next);
        }

        if ($this->blocks === []) {
            return $this->next;
        }

        return new self($this->blocks[0], array_slice($this->blocks, 1), $this->next);
    }
}
