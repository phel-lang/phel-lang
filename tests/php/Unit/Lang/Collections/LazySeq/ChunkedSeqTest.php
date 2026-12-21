<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LazySeq;

use Generator;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\LazySeqConfig;
use Phel\Lang\Collections\LazySeq\LazySeqInterface;
use Phel\Lang\TypeFactory;
use PhelTest\Unit\Lang\Collections\ModuloHasher;
use PhelTest\Unit\Lang\Collections\SimpleEqualizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use WeakReference;

use function array_slice;
use function count;
use function gc_collect_cycles;

final class ChunkedSeqTest extends TestCase
{
    private ModuloHasher $hasher;

    private SimpleEqualizer $equalizer;

    protected function setUp(): void
    {
        $this->hasher = new ModuloHasher();
        $this->equalizer = new SimpleEqualizer();
    }

    public function test_creates_chunked_seq_from_array(): void
    {
        $array = range(0, 99);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, LazySeqConfig::CHUNK_SIZE);

        $this->assertSame(0, $chunkedSeq->first());
        $this->assertSame($array, $chunkedSeq->toArray());
    }

    public function test_creates_chunked_seq_with_custom_chunk_size(): void
    {
        $array = range(0, 99);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, 10);

        $this->assertSame(0, $chunkedSeq->first());
        $this->assertCount(100, $chunkedSeq->toArray());
    }

    public function test_creates_from_generator(): void
    {
        $generator = (static function (): Generator {
            for ($i = 0; $i < 100; ++$i) {
                yield $i;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator, 32);

        $this->assertSame(0, $chunkedSeq->first());
        $this->assertCount(100, $chunkedSeq->toArray());
    }

    public function test_first_returns_first_element_of_chunk(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4, 5], 2);

        $this->assertSame(1, $chunkedSeq->first());
    }

    public function test_rest_returns_remaining_in_chunk(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4, 5], 2);

        $rest = $chunkedSeq->rest();
        $this->assertSame(2, $rest->first());
    }

    public function test_cdr_returns_next_element_in_chunk(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], 2);

        $cdr = $chunkedSeq->cdr();
        $this->assertInstanceOf(LazySeqInterface::class, $cdr);
        $this->assertSame(2, $cdr->first());
    }

    public function test_cdr_moves_to_next_chunk_when_current_exhausted(): void
    {
        $array = range(1, 65); // Will create at least 3 chunks with size 32
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, 32);

        $current = $chunkedSeq;
        for ($i = 0; $i < 31; ++$i) {
            $current = $current->rest();
        }

        $this->assertSame(32, $current->first(), 'Should be at element 32');

        $next = $current->rest();
        $this->assertSame(33, $next->first(), 'Should move to next chunk');
    }

    public function test_cons_prepends_to_chunk(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [2, 3, 4], 32);

        $consed = $chunkedSeq->cons(1);

        $this->assertSame(1, $consed->first());
        $this->assertSame([1, 2, 3, 4], $consed->toArray());
    }

    public function test_cons_result_has_no_metadata(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [2, 3, 4], 32)->withMeta($meta);

        $consed = $chunkedSeq->cons(1);

        $this->assertNull($consed->getMeta());
        $this->assertSame($meta, $chunkedSeq->getMeta());
        $this->assertSame($chunkedSeq, $consed->cdr(), 'the tail is the receiver, metadata included');
        $this->assertSame([1, 2, 3, 4], $consed->toArray());
    }

    public function test_cdr_has_no_metadata_within_and_across_a_chunk(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3, 4], 2)->withMeta($meta);

        $withinChunk = $chunkedSeq->cdr();
        $this->assertInstanceOf(LazySeqInterface::class, $withinChunk);
        $this->assertSame(2, $withinChunk->first());
        $this->assertNull($withinChunk->getMeta());

        $acrossChunk = $withinChunk->withMeta($meta)->cdr();
        $this->assertInstanceOf(LazySeqInterface::class, $acrossChunk);
        $this->assertSame(3, $acrossChunk->first());
        $this->assertNull($acrossChunk->getMeta());
    }

    public function test_to_array_realizes_all_chunks(): void
    {
        $array = range(0, 99);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, 10);

        $result = $chunkedSeq->toArray();

        $this->assertSame($array, $result);
    }

    public function test_count_realizes_all_chunks(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(0, 99), 10);

        $this->assertSame(100, $chunkedSeq->count());
    }

    public function test_iterator_traverses_all_chunks(): void
    {
        $array = range(0, 99);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, 10);

        $result = [];
        foreach ($chunkedSeq as $value) {
            $result[] = $value;
        }

        $this->assertSame($array, $result);
    }

    public function test_from_array_reads_an_array_with_string_keys_by_position(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, ['x' => 1, 7 => 2, 'y' => 3], 2);

        $this->assertSame([1, 2, 3], $chunkedSeq->toArray());
        $this->assertSame(1, $chunkedSeq->first());
    }

    /**
     * @param positive-int $chunkSize
     */
    #[DataProvider('provideChunkSizes')]
    public function test_from_array_releases_the_elements_a_held_tail_has_passed(int $chunkSize): void
    {
        [$seq, $released] = $this->walkObjects(
            fn(array $objects): ?ChunkedSeq => ChunkedSeq::fromArray($this->hasher, $this->equalizer, $objects, $chunkSize),
        );

        $this->assertSame(960, $released);
        $this->assertInstanceOf(LazySeqInterface::class, $seq);
    }

    /**
     * @param positive-int $chunkSize
     */
    #[DataProvider('provideChunkSizes')]
    public function test_from_array_clone_walks_on_its_own(int $chunkSize): void
    {
        $first = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], $chunkSize);
        self::assertInstanceOf(ChunkedSeq::class, $first);
        $firstClone = clone $first;
        $second = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], $chunkSize);
        self::assertInstanceOf(ChunkedSeq::class, $second);
        $secondClone = clone $second;

        $this->assertSame([[1, 2, 3], [1, 2, 3]], [$first->toArray(), $firstClone->toArray()]);
        $this->assertSame([[1, 2, 3], [1, 2, 3]], [$secondClone->toArray(), $second->toArray()]);
    }

    /**
     * @param positive-int $chunkSize
     */
    #[DataProvider('provideChunkSizes')]
    public function test_from_array_keeps_a_reference_in_the_chunk(int $chunkSize): void
    {
        $array = range(1, 100);
        $head = &$array[0];
        $later = &$array[70];
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, $chunkSize);
        $head = 10;
        $later = 710;

        $values = $chunkedSeq?->toArray() ?? [];
        $this->assertSame([10, 710], [$values[0], $values[70]]);
    }

    #[DataProvider('provideStepsPastTheFirstChunk')]
    public function test_from_array_held_tail_releases_the_first_chunk(int $chunkSize, int $steps): void
    {
        $array = range(1, 100);
        $array[0] = new stdClass();
        $first = WeakReference::create($array[0]);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, $chunkSize);
        unset($array);
        for ($step = 0; $step < $steps; ++$step) {
            $chunkedSeq = $chunkedSeq?->cdr();
        }

        $this->assertNotInstanceOf(stdClass::class, $first->get());
        $this->assertSame($steps + 1, $chunkedSeq?->first());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideStepsPastTheFirstChunk(): iterable
    {
        yield 'chunk size 1, inside the first block' => [1, 5];
        yield 'chunk size 1, past the first block' => [1, 40];
        yield 'chunk size 32, past the first block' => [32, 32];
        yield 'chunk size 32, inside the second block' => [32, 40];
    }

    public function test_from_array_builds_a_one_item_remainder_without_a_full_block(): void
    {
        $array = range(1, 100_000);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, 99_999);
        $peakRise = memory_get_peak_usage() - $before;

        $this->assertSame(100_000, $chunkedSeq?->count());
        // Windows rounds a block above 2 MiB up to a multiple of 2 MiB (zend_mm_alloc_huge), so one full block counts as 4 MiB there.
        $limit = PHP_OS_FAMILY === 'Windows' ? 6_291_456 : 3_145_728;
        $this->assertLessThan($limit, $peakRise);
    }

    public function test_from_array_held_last_chunk_keeps_no_more_than_its_block(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(1, 100_000), 32);
        for ($step = 0; $step < 99_900; ++$step) {
            $chunkedSeq = $chunkedSeq?->cdr();
        }

        gc_collect_cycles();
        $before = memory_get_usage();
        unset($chunkedSeq);
        gc_collect_cycles();

        $this->assertLessThan(65_536, $before - memory_get_usage());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideChunkSizes(): iterable
    {
        yield 'chunk size 1' => [1];
        yield 'chunk size 32' => [32];
    }

    public function test_from_array_reads_an_array_with_gaps_by_position(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [5 => 'a', 2 => 'b', 9 => 'c', 100 => 'd', 3 => 'e'], 2);

        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $chunkedSeq->toArray());
        $this->assertSame('c', $chunkedSeq->cdr()?->cdr()?->first());
    }

    public function test_from_array_keeps_the_chunk_sizes_and_meta_on_the_head(): void
    {
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('a', 1);
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(1, 7), 3, $meta);

        $chunkedSeq->toArray();

        $chunks = [];
        $nextChunk = null;
        for ($seq = $chunkedSeq; $seq instanceof ChunkedSeq; $seq = $step[1]) {
            $step = $seq->realizedStep();
            self::assertIsArray($step);
            $chunks[] = $step[0];
            $nextChunk ??= $step[1];
        }

        $this->assertSame([[1, 2, 3], [4, 5, 6], [7]], $chunks);
        $this->assertSame($meta, $chunkedSeq->getMeta());
        $this->assertInstanceOf(ChunkedSeq::class, $nextChunk);
        $this->assertNull($nextChunk->getMeta());
    }

    public function test_from_array_builds_no_chunk_before_it_is_read(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(1, 6), 3);

        $this->assertSame([[1, 2, 3], false], $chunkedSeq->realizedStep());

        $lastOfChunk = $chunkedSeq->cdr()?->cdr();
        $this->assertInstanceOf(ChunkedSeq::class, $lastOfChunk);
        $this->assertSame(3, $lastOfChunk->first());
        $this->assertSame([[3], false], $lastOfChunk->realizedStep());

        $this->assertSame(4, $lastOfChunk->cdr()?->first());
        $this->assertInstanceOf(ChunkedSeq::class, $chunkedSeq->realizedStep()[1] ?? null);
    }

    /**
     * A chunk that copies the rest of a 100,000-element array allocates about 2 MB. A shared buffer that grows can add 64 KB to one step.
     *
     * @param array<int, int> $array
     */
    #[DataProvider('provideLongArrays')]
    public function test_from_array_chunk_copies_no_rest_of_the_array(array $array, int $chunkSize): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $array, $chunkSize);

        $this->assertLessThan(262_144, $this->largestPeakRisePerStep($chunkedSeq));
    }

    /**
     * @return iterable<string, array{array<int, int>, int}>
     */
    public static function provideLongArrays(): iterable
    {
        yield 'chunk size 1' => [range(1, 100_000), 1];
        yield 'chunk size 32' => [range(1, 100_000), 32];

        $withHole = range(1, 100_000);
        unset($withHole[0]);
        yield 'hole, chunk size 1' => [$withHole, 1];

        $deletedLeadingKey = [-1 => 0] + range(1, 100_000);
        unset($deletedLeadingKey[-1]);
        yield 'deleted leading key, chunk size 1' => [$deletedLeadingKey, 1];
    }

    public function test_empty_array_returns_null(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [], 32);

        $this->assertNotInstanceOf(ChunkedSeq::class, $chunkedSeq);
    }

    public function test_is_always_realized_at_least_first_chunk(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(0, 99), 32);

        $this->assertTrue($chunkedSeq->isRealized(), 'ChunkedSeq is always at least partially realized');
    }

    public function test_chunked_seq_with_infinite_generator(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator, 32);

        // Should realize first chunk without infinite loop
        $this->assertSame(0, $chunkedSeq->first());

        // Should be able to access elements within first chunk
        $rest = $chunkedSeq->rest();
        for ($i = 0; $i < 30; ++$i) {
            $rest = $rest->rest();
        }

        $this->assertSame(31, $rest->first());
    }

    public function test_equals_infinite_chunked_seq_to_self(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator, 32);

        // Must short-circuit on identity and not attempt to realize the infinite sequence.
        $this->assertTrue($chunkedSeq->equals($chunkedSeq));
    }

    public function test_equals_finite_chunked_seq_to_self(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], 32);

        $this->assertTrue($chunkedSeq->equals($chunkedSeq));
    }

    public function test_equals_finite_chunked_seq_to_structurally_equal_copy(): void
    {
        $a = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], 32);
        $b = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], 32);

        $this->assertTrue($a->equals($b));
    }

    /**
     * Regression test for https://github.com/phel-lang/phel-lang/issues/1286.
     * Comparing an infinite chunked-seq to a finite array must return
     * false without exhausting memory realizing the infinite side.
     */
    public function test_equals_infinite_chunked_seq_to_empty_vector_short_circuits(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator(
            $this->hasher,
            $this->equalizer,
            $generator,
            32,
        );

        $this->assertFalse($chunkedSeq->equals(TypeFactory::getInstance()->persistentVectorFromArray([])));
    }

    public function test_equals_infinite_chunked_seq_to_finite_vector_short_circuits(): void
    {
        $generator = (static function (): Generator {
            $i = 0;
            while (true) {
                yield $i++;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator(
            $this->hasher,
            $this->equalizer,
            $generator,
            32,
        );

        $this->assertFalse($chunkedSeq->equals(TypeFactory::getInstance()->persistentVectorFromArray([0, 1, 2])));
    }

    public function test_equals_finite_chunked_seq_to_matching_vector_but_not_array(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, [1, 2, 3], 32);

        $this->assertTrue($chunkedSeq->equals(TypeFactory::getInstance()->persistentVectorFromArray([1, 2, 3])));
        $this->assertFalse($chunkedSeq->equals([1, 2, 3]));
    }

    public function test_performance_chunks_realize_in_batches(): void
    {
        $realizationCount = 0;
        $chunkSize = 10;

        $generator = (static function () use (&$realizationCount): Generator {
            for ($i = 0; $i < 100; ++$i) {
                ++$realizationCount;
                yield $i;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator, $chunkSize);

        $chunkedSeq->first();
        // Note: fromGenerator needs to call valid() which may advance the generator by 1
        $this->assertGreaterThanOrEqual($chunkSize, $realizationCount, 'First chunk should be realized');
        $this->assertLessThanOrEqual($chunkSize + 1, $realizationCount, 'Should not realize much more than first chunk');

        $current = $chunkedSeq;
        for ($i = 0; $i < $chunkSize; ++$i) {
            $current = $current->rest();
        }

        $current->first();

        // Only the first chunk honours the size passed in; every later one is a
        // full LazySeqConfig::CHUNK_SIZE, so after walking the first chunk the
        // count is $chunkSize + CHUNK_SIZE rather than $chunkSize * 2.
        $expected = $chunkSize + LazySeqConfig::CHUNK_SIZE;
        $this->assertGreaterThanOrEqual($expected, $realizationCount, 'Second chunk should be realized');
        $this->assertLessThanOrEqual($expected + 2, $realizationCount, 'Should not realize much more than two chunks');
    }

    public function test_cdr_memoization_prevents_generator_advancement(): void
    {
        // This test verifies the bug fix where calling cdr() multiple times
        // on the same ChunkedSeq instance (when chunk is exhausted) would
        // advance the generator each time, causing chunks to be skipped.

        $generator = (static function (): Generator {
            for ($i = 1; $i <= 100; ++$i) {
                yield $i;
            }
        })();

        // Create a ChunkedSeq with chunk size 1 to force immediate exhaustion
        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator, 1);

        $this->assertSame(1, $chunkedSeq->first());

        // Call cdr() multiple times on the same instance
        // Without memoization, each call would advance the generator
        $cdr1 = $chunkedSeq->cdr();
        $cdr2 = $chunkedSeq->cdr();
        $cdr3 = $chunkedSeq->cdr();

        // All calls should return equivalent results
        $this->assertSame(2, $cdr1?->first(), 'First cdr() should return 2');
        $this->assertSame(2, $cdr2?->first(), 'Second cdr() should return 2 (not 3!)');
        $this->assertSame(2, $cdr3?->first(), 'Third cdr() should return 2 (not 4!)');

        // Verify the rest of the sequence is consistent
        $this->assertSame([2, 3, 4, 5], array_slice($cdr1?->toArray() ?? [], 0, 4));
        $this->assertSame([2, 3, 4, 5], array_slice($cdr2?->toArray() ?? [], 0, 4));
        $this->assertSame([2, 3, 4, 5], array_slice($cdr3?->toArray() ?? [], 0, 4));
    }

    public function test_iterator_memoization_prevents_duplicate_realization(): void
    {
        // This test verifies that creating multiple iterators on the same
        // ChunkedSeq instance doesn't cause the generator to be invoked
        // multiple times (which would skip chunks).

        $realizationCount = 0;
        $generator = (static function () use (&$realizationCount): Generator {
            for ($i = 1; $i <= 10; ++$i) {
                ++$realizationCount;
                yield $i;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator, 3);

        $result1 = [];
        foreach ($chunkedSeq as $value) {
            $result1[] = $value;
        }

        $countAfterFirst = $realizationCount;

        $result2 = [];
        foreach ($chunkedSeq as $value) {
            $result2[] = $value;
        }

        $countAfterSecond = $realizationCount;

        // Both iterations should produce the same results
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], $result1);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], $result2);

        // Memoization keeps the second pass from re-invoking the generator.
        $this->assertSame($countAfterFirst, $countAfterSecond, 'Generator should not be invoked again');
    }

    /**
     * Regression for the int->float overflow in the `31 * $hash + ...`
     * accumulator: ChunkedSeq::hash() bypassed the 32-bit-masked orderedHash
     * migration (#2585), so a long chunked seq would overflow to a float and
     * throw a TypeError on the `: int` return. It must return a stable int.
     */
    public function test_hash_large_chunked_seq_returns_stable_int(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(0, 999), 32);

        $hash = $chunkedSeq->hash();

        $this->assertIsInt($hash);
        $this->assertSame($hash, $chunkedSeq->hash());
    }

    public function test_from_generator_pulls_nothing_until_read(): void
    {
        $pulled = 0;
        $generator = (static function () use (&$pulled): Generator {
            for ($i = 0; $i < 10; ++$i) {
                ++$pulled;
                yield $i;
            }
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        $this->assertSame(0, $pulled);
        $this->assertFalse($chunkedSeq->isRealized());
        $this->assertSame(0, $chunkedSeq->first());
        $this->assertTrue($chunkedSeq->isRealized());
        $this->assertGreaterThan(0, $pulled);
        $this->assertLessThan(10, $pulled);
    }

    public function test_from_empty_generator_is_an_empty_seq(): void
    {
        $generator = (static function (): Generator {
            yield from [];
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        $this->assertNull($chunkedSeq->first());
        $this->assertNull($chunkedSeq->cdr());
        $this->assertSame([], $chunkedSeq->toArray());
    }

    public function test_with_meta_copy_of_a_pending_seq_reads_the_generator_once(): void
    {
        $generator = (static function (): Generator {
            yield from [1, 2, 3, 4, 5, 6];
        })();

        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator);
        $copy = $chunkedSeq->withMeta(null);

        $this->assertFalse($copy->isRealized());
        $this->assertSame([1, 2, 3, 4, 5, 6], $copy->toArray());
        $this->assertSame([1, 2, 3, 4, 5, 6], $chunkedSeq->toArray());
        $this->assertSame(1, $chunkedSeq->first());
    }

    public function test_cdr_of_a_pending_seq_starts_it(): void
    {
        $generator = (static function (): Generator {
            yield from [1, 2];
        })();

        $rest = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator)->cdr();

        $this->assertInstanceOf(LazySeqInterface::class, $rest);
        $this->assertSame(2, $rest->first());
    }

    public function test_cons_realizes_nothing(): void
    {
        $pulled = 0;
        $generator = (static function () use (&$pulled): Generator {
            for ($i = 0; $i < 10; ++$i) {
                ++$pulled;
                yield $i;
            }
        })();
        $chunkedSeq = ChunkedSeq::fromGenerator($this->hasher, $this->equalizer, $generator);

        $consed = $chunkedSeq->cons(-1);

        $this->assertSame(-1, $consed->first());
        $this->assertSame(0, $pulled);
        $this->assertSame(0, $consed->cdr()->first());
    }

    public function test_many_conses_onto_one_seq_are_released(): void
    {
        $chunkedSeq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, range(0, 99), 32);
        // The first round also grows the allocator's own pools, which stay after the free.
        $this->consMany($chunkedSeq);
        // Garbage of earlier tests freed in the measured round would hide a leak.
        gc_collect_cycles();
        $before = memory_get_usage();

        $this->consMany($chunkedSeq);

        $this->assertLessThan(1_048_576, memory_get_usage() - $before);
    }

    /**
     * @param ChunkedSeq<int> $chunkedSeq
     */
    private function consMany(ChunkedSeq $chunkedSeq): void
    {
        $conses = [];
        for ($i = 0; $i < 100_000; ++$i) {
            $conses[] = $chunkedSeq->cons($i);
        }

        $this->assertSame(99_999, $conses[99_999]->first());
    }

    /**
     * Builds a seq over 1,024 objects, drops the array, walks 960 steps and counts the objects freed.
     *
     * @param callable(list<object>): ?LazySeqInterface $build
     *
     * @return array{?LazySeqInterface, int}
     */
    private function walkObjects(callable $build): array
    {
        $objects = [];
        $refs = [];
        for ($i = 0; $i < 1024; ++$i) {
            $object = new stdClass();
            $objects[] = $object;
            $refs[] = WeakReference::create($object);
        }

        unset($object);
        $seq = $build($objects);
        unset($objects);
        for ($step = 0; $step < 960; ++$step) {
            $seq = $seq?->cdr();
        }

        gc_collect_cycles();

        return [$seq, count(array_filter($refs, static fn(WeakReference $ref): bool => !$ref->get() instanceof stdClass))];
    }

    private function largestPeakRisePerStep(?LazySeqInterface $seq): int
    {
        // The first step loads classes, which allocates on its own.
        $seq = $seq?->cdr();
        // Collecting what earlier tests left allocates too, in whichever step triggers it.
        gc_collect_cycles();
        $largest = 0;
        for ($step = 0; $step < 200 && $seq instanceof LazySeqInterface; ++$step) {
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $seq = $seq->cdr();
            $largest = max($largest, memory_get_peak_usage() - $before);
        }

        return $largest;
    }
}
