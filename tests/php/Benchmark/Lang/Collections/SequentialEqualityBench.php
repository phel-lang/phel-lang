<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang\Collections;

use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\MapEntry;
use Phel\Lang\Collections\Queue\PersistentQueue;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\TypeFactory;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\ParamProviders;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

use function assert;

/**
 * `equals` across sequential shapes. Each pair holds equal but distinct
 * values, so `equals` walks the whole length instead of answering on
 * identity.
 */
final class SequentialEqualityBench
{
    private const int MIXED_SIZE = 16;

    private PersistentListInterface $list;

    private PersistentListInterface $equalList;

    private PersistentVectorInterface $vector;

    private PersistentListInterface $mixedList;

    private LazySeq $realizedLazySeq;

    private MapEntry $entry;

    private MapEntry $equalEntry;

    private PersistentVectorInterface $pair;

    private PersistentQueue $queue;

    private PersistentQueue $equalQueue;

    /**
     * @param array{size: int} $params
     */
    public function setUpLists(array $params): void
    {
        $values = range(1, $params['size']);
        $factory = TypeFactory::getInstance();
        $this->list = $factory->persistentListFromArray($values);
        $this->equalList = $factory->persistentListFromArray($values);
    }

    public function setUpMixed(): void
    {
        $values = range(1, self::MIXED_SIZE);
        $factory = TypeFactory::getInstance();
        $this->vector = $factory->persistentVectorFromArray($values);
        $this->mixedList = $factory->persistentListFromArray($values);

        $lazySeq = LazySeq::fromArray($factory->getHasher(), $factory->getEqualizer(), $values);
        assert($lazySeq instanceof LazySeq);
        $lazySeq->toArray();
        $this->realizedLazySeq = $lazySeq;

        $this->entry = MapEntry::create('key', 'value');
        $this->equalEntry = MapEntry::create('key', 'value');
        $this->pair = $factory->persistentVectorFromArray(['key', 'value']);

        $this->queue = $factory->persistentQueueFromArray($values);
        $this->equalQueue = $factory->persistentQueueFromArray($values);
    }

    /**
     * @BeforeMethods("setUpLists")
     *
     * @ParamProviders("provideListSizes")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_list_equals_list(): void
    {
        $this->list->equals($this->equalList);
    }

    /**
     * @BeforeMethods("setUpMixed")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_vector_equals_list(): void
    {
        $this->vector->equals($this->mixedList);
    }

    /**
     * @BeforeMethods("setUpMixed")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_vector_equals_realized_lazy_seq(): void
    {
        $this->vector->equals($this->realizedLazySeq);
    }

    /**
     * @BeforeMethods("setUpMixed")
     *
     * @Revs(4000)
     *
     * @Iterations(10)
     */
    public function bench_entry_equals_vector(): void
    {
        $this->entry->equals($this->pair);
    }

    /**
     * @BeforeMethods("setUpMixed")
     *
     * @Revs(10000)
     *
     * @Iterations(10)
     */
    public function bench_entry_equals_entry(): void
    {
        $this->entry->equals($this->equalEntry);
    }

    /**
     * @BeforeMethods("setUpMixed")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_queue_equals_queue(): void
    {
        $this->queue->equals($this->equalQueue);
    }

    /**
     * @return iterable<string, array{size: int}>
     */
    public function provideListSizes(): iterable
    {
        yield 'size-16' => ['size' => 16];
        yield 'size-1024' => ['size' => 1024];
    }
}
