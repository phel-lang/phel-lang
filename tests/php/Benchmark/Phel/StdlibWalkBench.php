<?php

declare(strict_types=1);

namespace PhelTest\Benchmark\Phel;

use Override;
use Phel;
use PhpBench\Benchmark\Metadata\Annotations\Assert;
use PhpBench\Benchmark\Metadata\Annotations\BeforeMethods;
use PhpBench\Benchmark\Metadata\Annotations\Revs;

/**
 * `phel.walk`, which had no benchmark at all.
 *
 * `keywordize-keys` and `stringify-keys` are the interop-boundary pair: both
 * run over decoded JSON or an HTTP payload, so they see a whole tree rather
 * than one collection. `postwalk` with `identity` is the floor underneath
 * them, the traversal with no transformation of its own.
 *
 * The fixture is deliberately a tree and not a flat map: the map rebuild these
 * measure runs once per map in the structure, so a flat input would hide most
 * of the cost.
 *
 * {@see CoreBenchCase} for the conventions every subject here follows.
 *
 * @BeforeMethods("setUp")
 */
final class StdlibWalkBench extends CoreBenchCase
{
    private const int WIDTH = 16;

    /** @var callable */
    private $keywordizeKeys;

    /** @var callable */
    private $stringifyKeys;

    /** @var callable */
    private $postwalk;

    /** @var callable */
    private $identity;

    private mixed $stringKeyed = null;

    private mixed $keywordKeyed = null;

    private mixed $nestedList = null;

    private mixed $nestedSeq = null;

    /**
     * `walk` hands `inner` each map entry as a `[k v]` vector, as
     * `clojure.walk` does (#4040). Every pair allocates and walks that vector,
     * so the budget is wider than the default 25%.
     *
     * @Revs(1000)
     *
     * @Assert("mode(variant.time.avg) <= mode(baseline.time.avg) +/- 100%")
     */
    public function bench_keywordize_keys(): void
    {
        ($this->keywordizeKeys)($this->stringKeyed);
    }

    /**
     * `walk` hands `inner` each map entry as a `[k v]` vector, as
     * `clojure.walk` does (#4040). Every pair allocates and walks that vector,
     * so the budget is wider than the default 25%.
     *
     * @Revs(1000)
     *
     * @Assert("mode(variant.time.avg) <= mode(baseline.time.avg) +/- 100%")
     */
    public function bench_stringify_keys(): void
    {
        ($this->stringifyKeys)($this->keywordKeyed);
    }

    /**
     * The traversal on its own, with nothing to rewrite.
     *
     * Each map entry is walked as a `[k v]` vector, as `clojure.walk` does
     * (#4040), so the budget is wider than the default 25%.
     *
     * @Revs(1000)
     *
     * @Assert("mode(variant.time.avg) <= mode(baseline.time.avg) +/- 150%")
     */
    public function bench_postwalk_identity(): void
    {
        ($this->postwalk)($this->identity, $this->stringKeyed);
    }

    /**
     * The list branch, which the map-and-vector fixture above never reaches.
     * A walked list was rebuilt through a transient vector, a persistent one
     * and an `apply` spread; the other branches build once.
     *
     * @Revs(1000)
     */
    public function bench_postwalk_list(): void
    {
        ($this->postwalk)($this->identity, $this->nestedList);
    }

    /**
     * The seq branch: seq views of PHP arrays, which are seqs but not lists.
     *
     * An absolute budget instead of the baseline comparison: before #4034 the
     * seq was returned unwalked (0.3 µs), so the baseline measured no work.
     * The ceiling is about twice `bench_postwalk_list` on CI (35 µs).
     *
     * @Revs(1000)
     *
     * @Assert("mode(variant.time.avg) < 70 microseconds")
     */
    public function bench_postwalk_seq(): void
    {
        ($this->postwalk)($this->identity, $this->nestedSeq);
    }

    #[Override]
    protected function extraNamespaces(): array
    {
        return ['phel.walk'];
    }

    protected function setUpFixtures(): void
    {
        $this->keywordizeKeys = $this->phelFn('phel.walk', 'keywordize-keys');
        $this->stringifyKeys = $this->phelFn('phel.walk', 'stringify-keys');
        $this->postwalk = $this->phelFn('phel.walk', 'postwalk');
        $this->identity = $this->coreFn('identity');

        $inner = [];
        for ($i = 0; $i < self::WIDTH; ++$i) {
            $inner[] = 'k' . $i;
            $inner[] = $i;
        }

        $rows = [];
        for ($i = 0; $i < self::WIDTH; ++$i) {
            $rows[] = Phel::map('x', $i, 'y', (string) $i);
        }

        $this->stringKeyed = Phel::map(
            'a',
            Phel::map(...$inner),
            'b',
            Phel::vector($rows),
            'c',
            'leaf',
        );

        $this->keywordKeyed = ($this->keywordizeKeys)($this->stringKeyed);

        $leaves = [];
        for ($i = 0; $i < self::WIDTH; ++$i) {
            $leaves[] = Phel::list([$i, 'n' . $i]);
        }

        $this->nestedList = Phel::list($leaves);

        $seqLeaves = [];
        for ($i = 0; $i < self::WIDTH; ++$i) {
            $seqLeaves[] = Phel::seqList([$i, 'n' . $i]);
        }

        $this->nestedSeq = Phel::seqList($seqLeaves);
    }
}
