<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LinkedList;

use Phel;
use Phel\Lang\Collections\LinkedList\PersistentList;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\LinkedList\ReleaseAnchorList;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use Phel\Lang\TypeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function range;

final class ReleaseAnchorListTest extends TestCase
{
    public static function provideLengths(): iterable
    {
        foreach ([1, 1023, 1024, 1025, 2047, 2048, 2049, 3072] as $length) {
            yield "{$length} cells" => [$length];
        }
    }

    #[DataProvider('provideLengths')]
    public function test_from_array_anchors_every_1024th_cell(int $length): void
    {
        $this->assertAnchoredAtMultiplesOf1024(
            PersistentList::fromArray(new Hasher(), new Equalizer(), range(1, $length)),
            $length,
        );
    }

    #[DataProvider('provideLengths')]
    public function test_cons_anchors_every_1024th_cell(int $length): void
    {
        $list = PersistentList::empty(new Hasher(), new Equalizer());
        for ($i = 0; $i < $length; ++$i) {
            $list = $list->cons($i);
        }

        $this->assertAnchoredAtMultiplesOf1024($list, $length);
    }

    #[DataProvider('provideLengths')]
    public function test_type_factory_lists_anchor_every_1024th_cell(int $length): void
    {
        $values = range(1, $length);

        $this->assertAnchoredAtMultiplesOf1024(TypeFactory::getInstance()->persistentListFromArray($values), $length);
        $this->assertAnchoredAtMultiplesOf1024(Phel::list($values), $length);
        $this->assertAnchoredAtMultiplesOf1024(Phel::seqList($values), $length);
    }

    #[DataProvider('provideLengths')]
    public function test_with_meta_keeps_the_cell_kind(int $length): void
    {
        $list = PersistentList::fromArray(new Hasher(), new Equalizer(), range(1, $length));
        $meta = Phel::map('tag', 'x');

        $withMeta = $list->withMeta($meta);

        $this->assertSame($meta, $withMeta->getMeta());
        $this->assertAnchoredAtMultiplesOf1024($withMeta, $length);
    }

    #[DataProvider('provideLengths')]
    public function test_pop_rest_and_concat_keep_anchors_at_multiples_of_1024(int $length): void
    {
        $list = PersistentList::fromArray(new Hasher(), new Equalizer(), range(1, $length + 1));

        $this->assertAnchoredAtMultiplesOf1024($list->pop(), $length);
        $this->assertAnchoredAtMultiplesOf1024($list->rest(), $length);

        $short = PersistentList::fromArray(new Hasher(), new Equalizer(), [1]);
        $this->assertAnchoredAtMultiplesOf1024($short->concat(array_slice(range(1, $length), 1)), $length);
    }

    public function test_an_anchor_behaves_like_any_other_cell(): void
    {
        $list = PersistentList::fromArray(new Hasher(), new Equalizer(), range(1, 1024));

        $this->assertInstanceOf(ReleaseAnchorList::class, $list);
        $this->assertTrue($list->equals(PersistentList::fromArray(new Hasher(), new Equalizer(), range(1, 1024))));
        $this->assertSame(1, $list->first());
        $this->assertSame(1024, $list->get(1023));
        $this->assertCount(1023, $list->rest());
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private function assertAnchoredAtMultiplesOf1024(PersistentListInterface $list, int $length): void
    {
        $this->assertCount($length, $list);

        $misplaced = [];
        for ($cell = $list; $cell instanceof PersistentList; $cell = $cell->rest()) {
            $isAnchor = $cell instanceof ReleaseAnchorList;
            if ($isAnchor !== ($cell->count() % 1024 === 0)) {
                $misplaced[] = $cell->count();
            }
        }

        $this->assertSame([], $misplaced, 'cells whose kind does not match their count');
    }
}
