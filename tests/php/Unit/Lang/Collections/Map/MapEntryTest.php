<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Map;

use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\Map\MapEntry;
use Phel\Lang\TypeFactory;
use PHPUnit\Framework\TestCase;

final class MapEntryTest extends TestCase
{
    public function test_create_exposes_key_and_value(): void
    {
        $entry = MapEntry::create('k', 1);

        self::assertSame('k', $entry->key());
        self::assertSame(1, $entry->value());
    }

    public function test_count_is_always_two(): void
    {
        self::assertCount(2, MapEntry::create('k', 'v'));
    }

    public function test_iterates_key_then_value(): void
    {
        $entry = MapEntry::create('k', 1);
        $items = [];
        foreach ($entry as $item) {
            $items[] = $item;
        }

        self::assertSame(['k', 1], $items);
    }

    public function test_to_string_renders_two_element_vector(): void
    {
        self::assertSame('["k" 1]', (string) MapEntry::create('k', 1));
        self::assertSame('[1 nil]', (string) MapEntry::create(1, null));
    }

    public function test_equals_other_map_entry_with_same_pair(): void
    {
        $a = MapEntry::create('k', 1);
        $b = MapEntry::create('k', 1);

        self::assertTrue($a->equals($b));
        self::assertSame($a->hash(), $b->hash());
    }

    public function test_equals_two_element_vector_with_same_values(): void
    {
        $entry = MapEntry::create('k', 1);
        $vector = TypeFactory::getInstance()->persistentVectorFromArray(['k', 1]);

        self::assertTrue($entry->equals($vector));
        self::assertSame($entry->hash(), $vector->hash());
    }

    public function test_equals_false_for_different_pair(): void
    {
        $a = MapEntry::create('k', 1);
        $b = MapEntry::create('k', 2);

        self::assertFalse($a->equals($b));
    }

    public function test_equals_false_for_three_element_vector(): void
    {
        $entry = MapEntry::create('k', 1);
        $vector = TypeFactory::getInstance()->persistentVectorFromArray(['k', 1, 'extra']);

        self::assertFalse($entry->equals($vector));
    }

    public function test_equals_false_for_unrelated_value(): void
    {
        self::assertFalse(MapEntry::create('k', 1)->equals('k'));
    }

    public function test_equals_list_with_same_elements_both_ways(): void
    {
        $entry = MapEntry::create('k', 1);
        $list = TypeFactory::getInstance()->persistentListFromArray(['k', 1]);

        self::assertTrue($entry->equals($list));
        self::assertTrue($list->equals($entry));
        self::assertSame($entry->hash(), $list->hash());
        self::assertFalse($entry->equals(TypeFactory::getInstance()->persistentListFromArray(['k', 2])));
    }

    public function test_never_equals_a_map_or_php_array(): void
    {
        $entry = MapEntry::create('k', 1);

        self::assertFalse($entry->equals(TypeFactory::getInstance()->persistentMapFromKVs('k', 1)));
        self::assertFalse($entry->equals(['k', 1]));
    }

    public function test_indexes_zero_and_one_like_a_two_element_vector(): void
    {
        $entry = MapEntry::create('k', 1);

        self::assertTrue($entry->contains(0));
        self::assertTrue($entry->contains(1));
        self::assertFalse($entry->contains(2));
        self::assertFalse($entry->contains('0'));
        self::assertSame('k', $entry[0]);
        self::assertSame(1, $entry[1]);
        self::assertNull($entry[2]);
        self::assertTrue(isset($entry[1]));
        self::assertFalse(isset($entry[2]));
    }

    public function test_offset_set_is_not_supported(): void
    {
        $this->expectException(MethodNotSupportedException::class);

        $entry = MapEntry::create('k', 1);
        $entry[0] = 'other';
    }
}
