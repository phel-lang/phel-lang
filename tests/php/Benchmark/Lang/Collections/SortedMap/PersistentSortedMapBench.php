<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Lang\Collections\SortedMap;

use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SortedMap\PersistentSortedMap;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use Phel\Lang\Keyword;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Iterations;
use PhpBench\Benchmark\Metadata\Annotations\ParamProviders;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

/**
 * The default comparator runs about ten times per lookup in a 1,000-key sorted
 * map, so these subjects show its per-call cost for the common key types.
 */
final class PersistentSortedMapBench
{
    private const int SIZE = 1000;

    private PersistentMapInterface $map;

    /** @var list<mixed> */
    private array $presentKeys = [];

    /** @var list<mixed> */
    private array $absentKeys = [];

    /**
     * @BeforeMethods("setUpMap")
     *
     * @ParamProviders("provideKeyTypes")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_find_present(): void
    {
        foreach ($this->presentKeys as $key) {
            $this->map->find($key);
        }
    }

    /**
     * @BeforeMethods("setUpMap")
     *
     * @ParamProviders("provideKeyTypes")
     *
     * @Revs(1000)
     *
     * @Iterations(10)
     */
    public function bench_find_absent(): void
    {
        foreach ($this->absentKeys as $key) {
            $this->map->find($key);
        }
    }

    /**
     * @return array<string, array{type: string}>
     */
    public function provideKeyTypes(): array
    {
        return [
            'int' => ['type' => 'int'],
            'string' => ['type' => 'string'],
            'keyword' => ['type' => 'keyword'],
        ];
    }

    /**
     * @param array{type: string} $params
     */
    public function setUpMap(array $params): void
    {
        $key = match ($params['type']) {
            'int' => static fn(int $i): int => $i * 2,
            'string' => static fn(int $i): string => 'key-' . str_pad((string) ($i * 2), 5, '0', STR_PAD_LEFT),
            default => static fn(int $i): Keyword => Keyword::create('key-' . str_pad((string) ($i * 2), 5, '0', STR_PAD_LEFT)),
        };

        $kvs = [];
        for ($i = 0; $i < self::SIZE; ++$i) {
            $kvs[] = $key($i);
            $kvs[] = $i;
        }

        $this->map = PersistentSortedMap::fromArray(new Hasher(), new Equalizer(), $kvs);

        $this->presentKeys = [];
        $this->absentKeys = [];
        for ($i = 0; $i < self::SIZE; $i += 50) {
            $this->presentKeys[] = $key($i);
            $this->absentKeys[] = match ($params['type']) {
                'int' => $i * 2 + 1,
                'string' => 'key-' . str_pad((string) ($i * 2), 5, '0', STR_PAD_LEFT) . 'x',
                default => Keyword::create('key-' . str_pad((string) ($i * 2), 5, '0', STR_PAD_LEFT) . 'x'),
            };
        }
    }
}
