<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use Error;
use InvalidArgumentException;
use Phel;
use Phel\Lang\Collections\Map\PersistentArrayMap;
use Phel\Lang\Collections\Map\PersistentHashMap;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SortedMap\PersistentSortedMap;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class StructTest extends TestCase
{
    public function test_put(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $s = $s->put(Keyword::create('a'), 3);
        self::assertEquals([Keyword::create('a'), 3, Keyword::create('b'), 2], $this->toKeyValueList($s));
    }

    public function test_put_invalid_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        (void) $s->put(Keyword::create('c'), 2);
    }

    public function test_offset_exists(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $isset = isset($s[Keyword::create('a')]);
        self::assertTrue($isset);
    }

    public function test_offset_exists_invalid_key(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $isset = isset($s[Keyword::create('c')]);
        self::assertFalse($isset);
    }

    public function test_offset_get_with_symbol_matches_by_name(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertSame(1, $s[Symbol::create('a')]);
        self::assertArrayHasKey(Symbol::create('a'), $s);
    }

    public function test_offset_get_with_string_matches_by_name(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertSame(2, $s['b']);
    }

    public function test_offset_get_with_unsupported_key_misses_without_error(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertNull($s[42]);
        self::assertArrayNotHasKey(42, $s);
    }

    #[DataProvider('read_keys')]
    public function test_lookup_normalizes_supported_keys_and_misses_unsupported_keys(mixed $key, bool $present): void
    {
        $struct = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), null);

        self::assertSame($present, $struct->contains($key));
        self::assertSame($present, $struct->offsetExists($key));
        self::assertSame($present ? 1 : null, $struct->find($key));
        self::assertSame($present ? 1 : null, $struct[$key]);
    }

    public static function read_keys(): iterable
    {
        yield 'keyword' => [Keyword::create('a'), true];
        yield 'namespaced keyword' => [Keyword::create('other/a'), true];
        yield 'string' => ['a', true];
        yield 'namespaced string' => ['other/a', true];
        yield 'symbol' => [Symbol::create('a'), true];
        yield 'namespaced symbol' => [Symbol::create('other/a'), true];
        yield 'integer' => [1, false];
        yield 'nil' => [null, false];
        yield 'boolean' => [false, false];
        yield 'array' => [[], false];
        yield 'object' => [new stdClass(), false];
    }

    public function test_remove(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $s = $s->remove(Keyword::create('a'));
        self::assertEquals([Keyword::create('b'), 2], $this->toKeyValueList($s));
        self::assertNotInstanceOf(FakeStruct::class, $s);
    }

    public function test_remove_invalid_key(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertSame($s, $s->remove(Keyword::create('c')));
    }

    public function test_offset_get(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertSame(1, $s[Keyword::create('a')]);
    }

    public function test_offset_get_invalid_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $s[Keyword::create('c')];
    }

    public function test_offset_get_with_string_key(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertSame(1, $s['a'], 'a plain PHP string offset reads the field');
    }

    public function test_offset_exists_with_string_key(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertArrayHasKey('a', $s, 'string offset exists for an allowed field');
        self::assertArrayNotHasKey('c', $s, 'string offset is absent for an unknown field');
    }

    public function test_count(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        self::assertCount(2, $s);
    }

    public function test_equals_other_type(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $map = PersistentHashMap::fromArray(
            TypeFactory::getInstance()->getHasher(),
            TypeFactory::getInstance()->getEqualizer(),
            [Keyword::create('a'), 1, Keyword::create('b'), 2],
        );

        self::assertFalse($s->equals($map));
    }

    #[DataProvider('plain_map_types')]
    public function test_plain_maps_and_structs_are_unequal_in_both_orders(string $mapType): void
    {
        $factory = TypeFactory::getInstance();
        $values = [Keyword::create('a'), 1, Keyword::create('b'), 2];
        $struct = FakeStruct::fromKVs(...$values);
        $map = $mapType::fromArray($factory->getHasher(), $factory->getEqualizer(), $values);

        self::assertFalse($map->equals($struct));
        self::assertFalse($struct->equals($map));
        self::assertTrue($map->equals($mapType::fromArray($factory->getHasher(), $factory->getEqualizer(), $values)));
        $withMap = PersistentHashMap::empty($factory->getHasher(), $factory->getEqualizer())->put($map, 'map');
        $withStruct = PersistentHashMap::empty($factory->getHasher(), $factory->getEqualizer())->put($struct, 'struct');
        self::assertNull($withMap->find($struct));
        self::assertNull($withStruct->find($map));
        foreach ([$withMap->put($struct, 'struct'), $withStruct->put($map, 'map')] as $combined) {
            self::assertCount(2, $combined);
            self::assertSame('map', $combined->find($map));
            self::assertSame('struct', $combined->find($struct));
        }
    }

    public static function plain_map_types(): iterable
    {
        yield 'array map' => [PersistentArrayMap::class];
        yield 'hash map' => [PersistentHashMap::class];
        yield 'sorted map' => [PersistentSortedMap::class];
    }

    public function test_equals_different_values(): void
    {
        $s1 = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $s2 = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 3);

        self::assertFalse($s1->equals($s2));
        self::assertFalse($s2->equals($s1));
    }

    public function test_equals_same_values(): void
    {
        $s1 = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $s2 = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);

        self::assertTrue($s1->equals($s2));
        self::assertTrue($s2->equals($s1));
    }

    public function test_allowed_keys(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);

        self::assertEquals([Keyword::create('a'), Keyword::create('b')], $s->getAllowedKeys());
    }

    public function test_with_meta(): void
    {
        $meta = Phel::map();
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);
        $sWithMeta = $s->withMeta($meta);

        $this->assertNotInstanceOf(PersistentMapInterface::class, $s->getMeta());
        $this->assertEquals($meta, $sWithMeta->getMeta());
    }

    public function test_field_reads_as_a_property(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), null);

        self::assertSame(1, $s->a);
        self::assertTrue(isset($s->a));
        self::assertFalse(isset($s->b));
        self::assertFalse(isset($s->meta));
    }

    public function test_non_field_property_read_throws(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Undefined property: ' . FakeStruct::class . '::$meta');

        $s->meta;
    }

    public function test_munged_field_names_map_to_their_properties(): void
    {
        $s = new MungedFieldStruct(1, 2, 3);

        self::assertSame(1, $s->my_field);
        self::assertSame(2, $s->ok_QMARK_);
        self::assertSame(3, $s->__phel_this);
        self::assertSame(3, $s->find(Keyword::create('this')));
        self::assertEquals(
            [Keyword::create('my-field'), 1, Keyword::create('ok?'), 2, Keyword::create('this'), 3],
            $this->toKeyValueList($s),
        );

        $updated = $s->put(Keyword::create('my-field'), 10);
        self::assertSame(10, $updated->find(Keyword::create('my-field')));
        self::assertSame(1, $s->my_field);
    }

    public function test_unmunged_name_is_not_a_property(): void
    {
        $s = new MungedFieldStruct(1, 2, 3);

        self::assertFalse(isset($s->{'my-field'}));
        $this->expectException(Error::class);

        $s->{'ok?'};
    }

    public function test_set_mutable_field_writes_the_munged_property(): void
    {
        $s = new MungedFieldStruct(1, 2, 3);

        self::assertSame(5, $s->setMutableField('ok?', 5));
        self::assertSame(5, $s->ok_QMARK_);
    }

    public function test_two_struct_classes_keep_their_own_fields(): void
    {
        $munged = new MungedFieldStruct(1, 2, 3);
        $fake = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 2);

        self::assertSame(1, $munged->my_field);
        self::assertSame(1, $fake->a);
        self::assertFalse(isset($fake->my_field));
        self::assertFalse(isset($munged->a));
    }

    private function toKeyValueList(PersistentMapInterface $struct): array
    {
        $result = [];
        foreach ($struct as $k => $v) {
            $result[] = $k;
            $result[] = $v;
        }

        return $result;
    }
}
