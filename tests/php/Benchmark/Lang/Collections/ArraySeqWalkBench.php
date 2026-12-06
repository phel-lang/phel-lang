<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang\Collections;

use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

/**
 * Builds a seq from a PHP array and walks it to the end with `cdr()`.
 */
final class ArraySeqWalkBench
{
    private const int SIZE = 10_000;

    /** @var list<int> */
    private array $values;

    /** @var array<int, int> */
    private array $valuesWithDeletedKey;

    private Hasher $hasher;

    private Equalizer $equalizer;

    public function setUp(): void
    {
        $this->values = range(1, self::SIZE);
        $this->valuesWithDeletedKey = [-1 => 0] + $this->values;
        unset($this->valuesWithDeletedKey[-1]);
        $this->hasher = new Hasher();
        $this->equalizer = new Equalizer();
    }

    /**
     * @BeforeMethods("setUp")
     *
     * @Revs(5)
     *
     * @Iterations(5)
     */
    public function bench_lazy_seq_from_array_walk(): void
    {
        $seq = LazySeq::fromArray($this->hasher, $this->equalizer, $this->values);
        while ($seq !== null) {
            $seq = $seq->cdr();
        }
    }

    /**
     * @BeforeMethods("setUp")
     *
     * @Revs(5)
     *
     * @Iterations(5)
     */
    public function bench_chunked_seq_from_array_walk(): void
    {
        $seq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $this->values);
        while ($seq !== null) {
            $seq = $seq->cdr();
        }
    }

    /**
     * @BeforeMethods("setUp")
     *
     * @Revs(5)
     *
     * @Iterations(5)
     */
    public function bench_chunked_seq_from_array_with_deleted_key_walk(): void
    {
        $seq = ChunkedSeq::fromArray($this->hasher, $this->equalizer, $this->valuesWithDeletedKey, 1);
        while ($seq !== null) {
            $seq = $seq->cdr();
        }
    }
}
