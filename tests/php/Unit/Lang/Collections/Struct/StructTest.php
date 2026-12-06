<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\Struct;

use Error;
use ErrorException;
use InvalidArgumentException;
use Phel;
use Phel\Lang\Collections\Map\PersistentArrayMap;
use Phel\Lang\Collections\Map\PersistentHashMap;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\SortedMap\PersistentSortedMap;
use Phel\Lang\Collections\Struct\AbstractPersistentStruct;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use Phel\Shared\MungeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionObject;
use stdClass;

use function count;
use function json_encode;

final class StructTest extends TestCase
{
    /**
     * `serialize()` of `FakeStruct::fromKVs(:a 1 :b "x")` before the per-class
     * field table, when every struct held a private `$keyEncoder`.
     */
    private const string KEY_ENCODER_FIELD_PAYLOAD_FROM_MAIN = 'Tzo1OToiUGhlbFRlc3RcVW5pdFxMYW5nXENvbGxlY3Rpb25zXFN0cnVjdFxLZXlFbmNvZGVyRmllbGRTdHJ1Y3QiOjk6e3M6Mzc6IgBQaGVsXExhbmdcQWJzdHJhY3RUeXBlAHN0YXJ0TG9jYXRpb24iO047czozNToiAFBoZWxcTGFuZ1xBYnN0cmFjdFR5cGUAZW5kTG9jYXRpb24iO047czo1ODoiAFBoZWxcTGFuZ1xDb2xsZWN0aW9uc1xNYXBcQWJzdHJhY3RQZXJzaXN0ZW50TWFwAGhhc2hDYWNoZSI7TjtzOjk6IgAqAGhhc2hlciI7TzoxNjoiUGhlbFxMYW5nXEhhc2hlciI6MDp7fXM6MTI6IgAqAGVxdWFsaXplciI7TzoxOToiUGhlbFxMYW5nXEVxdWFsaXplciI6MDp7fXM6NzoiACoAbWV0YSI7TjtzOjY1OiIAUGhlbFxMYW5nXENvbGxlY3Rpb25zXFN0cnVjdFxBYnN0cmFjdFBlcnNpc3RlbnRTdHJ1Y3QAa2V5RW5jb2RlciI7TzoxNzoiUGhlbFxTaGFyZWRcTXVuZ2UiOjI6e3M6MjY6IgBQaGVsXFNoYXJlZFxNdW5nZQBtYXBwaW5nIjthOjI2OntzOjE6Ii0iO3M6MToiXyI7czoxOiIuIjtzOjU6Il9ET1RfIjtzOjE6IjoiO3M6NzoiX0NPTE9OXyI7czoxOiIrIjtzOjY6Il9QTFVTXyI7czoxOiI+IjtzOjQ6Il9HVF8iO3M6MToiPCI7czo0OiJfTFRfIjtzOjE6Ij0iO3M6NDoiX0VRXyI7czoxOiJ+IjtzOjc6Il9USUxERV8iO3M6MToiISI7czo2OiJfQkFOR18iO3M6MToiQCI7czo3OiJfQ0lSQ0FfIjtzOjE6IiMiO3M6NzoiX1NIQVJQXyI7czoxOiInIjtzOjEzOiJfU0lOR0xFUVVPVEVfIjtzOjE6IiIiO3M6MTM6Il9ET1VCTEVRVU9URV8iO3M6MToiJSI7czo5OiJfUEVSQ0VOVF8iO3M6MToiXiI7czo3OiJfQ0FSRVRfIjtzOjE6IiYiO3M6MTE6Il9BTVBFUlNBTkRfIjtzOjE6IioiO3M6NjoiX1NUQVJfIjtzOjE6InwiO3M6NToiX0JBUl8iO3M6MToieyI7czo4OiJfTEJSQUNFXyI7czoxOiJ9IjtzOjg6Il9SQlJBQ0VfIjtzOjE6IlsiO3M6ODoiX0xCUkFDS18iO3M6MToiXSI7czo4OiJfUkJSQUNLXyI7czoxOiIvIjtzOjc6Il9TTEFTSF8iO3M6MToiXCI7czo4OiJfQlNMQVNIXyI7czoxOiI/IjtzOjc6Il9RTUFSS18iO3M6MToiJCI7czo4OiJfRE9MTEFSXyI7fXM6Mjg6IgBQaGVsXFNoYXJlZFxNdW5nZQBuc01hcHBpbmciO2E6MTp7czoxOiItIjtzOjE6Il8iO319czoxMzoiACoAa2V5RW5jb2RlciI7czo3OiJleGFtcGxlIjtzOjQ6IgAqAGIiO2k6MTt9';

    private const string FAKE_STRUCT_PAYLOAD_WITH_KEY_ENCODER = 'Tzo0ODoiUGhlbFRlc3RcVW5pdFxMYW5nXENvbGxlY3Rpb25zXFN0cnVjdFxGYWtlU3RydWN0Ijo5OntzOjM3OiIAUGhlbFxMYW5nXEFic3RyYWN0VHlwZQBzdGFydExvY2F0aW9uIjtOO3M6MzU6IgBQaGVsXExhbmdcQWJzdHJhY3RUeXBlAGVuZExvY2F0aW9uIjtOO3M6NTg6IgBQaGVsXExhbmdcQ29sbGVjdGlvbnNcTWFwXEFic3RyYWN0UGVyc2lzdGVudE1hcABoYXNoQ2FjaGUiO047czo5OiIAKgBoYXNoZXIiO086MTY6IlBoZWxcTGFuZ1xIYXNoZXIiOjA6e31zOjEyOiIAKgBlcXVhbGl6ZXIiO086MTk6IlBoZWxcTGFuZ1xFcXVhbGl6ZXIiOjA6e31zOjc6IgAqAG1ldGEiO047czo2NToiAFBoZWxcTGFuZ1xDb2xsZWN0aW9uc1xTdHJ1Y3RcQWJzdHJhY3RQZXJzaXN0ZW50U3RydWN0AGtleUVuY29kZXIiO086MTc6IlBoZWxcU2hhcmVkXE11bmdlIjoyOntzOjI2OiIAUGhlbFxTaGFyZWRcTXVuZ2UAbWFwcGluZyI7YToyNjp7czoxOiItIjtzOjE6Il8iO3M6MToiLiI7czo1OiJfRE9UXyI7czoxOiI6IjtzOjc6Il9DT0xPTl8iO3M6MToiKyI7czo2OiJfUExVU18iO3M6MToiPiI7czo0OiJfR1RfIjtzOjE6IjwiO3M6NDoiX0xUXyI7czoxOiI9IjtzOjQ6Il9FUV8iO3M6MToifiI7czo3OiJfVElMREVfIjtzOjE6IiEiO3M6NjoiX0JBTkdfIjtzOjE6IkAiO3M6NzoiX0NJUkNBXyI7czoxOiIjIjtzOjc6Il9TSEFSUF8iO3M6MToiJyI7czoxMzoiX1NJTkdMRVFVT1RFXyI7czoxOiIiIjtzOjEzOiJfRE9VQkxFUVVPVEVfIjtzOjE6IiUiO3M6OToiX1BFUkNFTlRfIjtzOjE6Il4iO3M6NzoiX0NBUkVUXyI7czoxOiImIjtzOjExOiJfQU1QRVJTQU5EXyI7czoxOiIqIjtzOjY6Il9TVEFSXyI7czoxOiJ8IjtzOjU6Il9CQVJfIjtzOjE6InsiO3M6ODoiX0xCUkFDRV8iO3M6MToifSI7czo4OiJfUkJSQUNFXyI7czoxOiJbIjtzOjg6Il9MQlJBQ0tfIjtzOjE6Il0iO3M6ODoiX1JCUkFDS18iO3M6MToiLyI7czo3OiJfU0xBU0hfIjtzOjE6IlwiO3M6ODoiX0JTTEFTSF8iO3M6MToiPyI7czo3OiJfUU1BUktfIjtzOjE6IiQiO3M6ODoiX0RPTExBUl8iO31zOjI4OiIAUGhlbFxTaGFyZWRcTXVuZ2UAbnNNYXBwaW5nIjthOjE6e3M6MToiLSI7czoxOiJfIjt9fXM6NDoiACoAYSI7aToxO3M6NDoiACoAYiI7czoxOiJ4Ijt9';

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

    public function test_set_mutable_field_writes_a_mutable_property_that_is_not_a_field(): void
    {
        $s = new MutableOnlyFieldStruct(1);

        self::assertSame(2, $s->setMutableField('revision', 2));
        self::assertSame(2, $s->revision());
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

    public function test_a_struct_serialized_by_an_earlier_version_unserializes_without_a_deprecation(): void
    {
        $payload = base64_decode(self::FAKE_STRUCT_PAYLOAD_WITH_KEY_ENCODER, true);
        self::assertIsString($payload);

        set_error_handler(static function (int $errno, string $message): never {
            throw new ErrorException($message, 0, $errno);
        });

        try {
            $s = unserialize($payload);
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(FakeStruct::class, $s);
        self::assertSame(1, $s->find(Keyword::create('a')));
        self::assertSame('x', $s->find(Keyword::create('b')));
        self::assertCount(count(new ReflectionClass($s)->getProperties()), new ReflectionObject($s)->getProperties());

    }

    /**
     * Earlier versions declare the property as a non-null encoder, so a
     * payload without one would throw a TypeError when they load it.
     */
    public function test_serialized_structs_and_their_copies_carry_an_encoder_for_earlier_versions(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 'x');

        foreach ([$s, $s->put(Keyword::create('a'), 2), $s->withMeta(Phel::map())] as $struct) {
            $fields = (array) unserialize(serialize($struct));
            self::assertInstanceOf(MungeInterface::class, $fields["\0" . AbstractPersistentStruct::class . "\0keyEncoder"]);
        }
    }

    public function test_numeric_looking_field_names_iterate_as_keywords(): void
    {
        $s = new NumericFieldStruct(1, 2, 3, 4);

        self::assertEquals(
            [Keyword::create('-1'), 1, Keyword::create('-10'), 2, Keyword::create('-0'), 3, Keyword::create('-007'), 4],
            $this->toKeyValueList($s),
        );
        self::assertSame(2, $s->find(Keyword::create('-10')));
        self::assertSame(20, $s->put(Keyword::create('-10'), 20)->find(Keyword::create('-10')));
        self::assertSame(1, $s->_1);
        self::assertTrue($s->equals(new NumericFieldStruct(1, 2, 3, 4)));
        self::assertSame($s->hash(), new NumericFieldStruct(1, 2, 3, 4)->hash());
    }

    public function test_a_field_named_like_a_private_base_property_reads_and_writes_the_field(): void
    {
        $k = Keyword::create('keyEncoder');
        $s = new KeyEncoderFieldStruct('example', 1);

        self::assertSame('example', $s->find($k));
        self::assertSame('example', $s->keyEncoder);
        self::assertTrue(isset($s->keyEncoder));
        self::assertSame('x', $s->put($k, 'x')->find($k));
        self::assertSame('example', $s->find($k));
        self::assertEquals([$k, 'example', Keyword::create('b'), 1], $this->toKeyValueList($s));
        self::assertSame('example', $s->remove(Keyword::create('b'))->find($k));
        self::assertTrue($s->equals(new KeyEncoderFieldStruct('example', 1)));
        self::assertFalse($s->equals(new KeyEncoderFieldStruct('other', 1)));
        self::assertSame($s->hash(), new KeyEncoderFieldStruct('example', 1)->hash());
        self::assertSame('{"keyEncoder":"x","b":1}', json_encode($s->put($k, 'x')));

        $fields = (array) unserialize(serialize($s->put($k, 'x')));
        self::assertInstanceOf(MungeInterface::class, $fields["\0" . AbstractPersistentStruct::class . "\0keyEncoder"]);
        self::assertSame('x', $fields["\0*\0keyEncoder"]);
    }

    public function test_the_base_class_writes_a_field_named_like_a_private_base_property(): void
    {
        $k = Keyword::create('keyEncoder');
        $s = new class('a', 1) extends AbstractPersistentStruct {
            protected const array ALLOWED_KEYS = ['keyEncoder', 'b'];

            protected const array MUTABLE_KEYS = ['keyEncoder'];

            public function __construct(
                protected mixed $keyEncoder,
                protected mixed $b,
            ) {
                parent::__construct();
            }
        };

        $copy = $s->put($k, 'x');
        self::assertSame('x', $copy->find($k));
        self::assertSame('a', $s->find($k));
        self::assertSame($s, $s->put($k, 'a'));

        self::assertSame('m', $s->setMutableField('keyEncoder', 'm'));
        self::assertSame('m', $s->find($k));
    }

    public function test_a_copy_made_by_put_after_hashing_hashes_like_a_fresh_struct(): void
    {
        $s = FakeStruct::fromKVs(Keyword::create('a'), 1, Keyword::create('b'), 'x');
        $s->hash();

        $copy = $s->put(Keyword::create('a'), 2);
        $fresh = FakeStruct::fromKVs(Keyword::create('a'), 2, Keyword::create('b'), 'x');

        self::assertSame($fresh->hash(), $copy->hash());

        $k = Keyword::create('keyEncoder');
        $shadowed = new PlainKeyEncoderFieldStruct('a', 1);
        $shadowed->hash();

        $shadowedCopy = $shadowed->put($k, 'x');
        $freshShadowed = new PlainKeyEncoderFieldStruct('x', 1);

        self::assertSame($freshShadowed->hash(), $shadowedCopy->hash());
        self::assertSame('found', PersistentHashMap::fromArray(
            TypeFactory::getInstance()->getHasher(),
            TypeFactory::getInstance()->getEqualizer(),
            [$shadowedCopy, 'found'],
        )->find($freshShadowed));
    }

    public function test_isset_reads_the_field_without_calling_a_custom_getter(): void
    {
        $s = new class(1) extends AbstractPersistentStruct {
            protected const array ALLOWED_KEYS = ['x'];

            public int $getterCalls = 0;

            public function __construct(protected mixed $x)
            {
                parent::__construct();
            }

            public function __get(string $name): mixed
            {
                ++$this->getterCalls;

                return parent::__get($name);
            }
        };

        self::assertTrue(isset($s->x));
        self::assertSame(0, $s->getterCalls);
        self::assertSame(1, $s->x ?? 0);
        self::assertSame(1, $s->getterCalls);
    }

    public function test_private_properties_list_matches_the_base_class(): void
    {
        $private = [];
        foreach (new ReflectionClass(AbstractPersistentStruct::class)->getProperties() as $property) {
            if ($property->isPrivate() && $property->getDeclaringClass()->getName() === AbstractPersistentStruct::class) {
                $private[$property->getName()] = true;
            }
        }

        self::assertSame($private, new ReflectionClass(AbstractPersistentStruct::class)->getConstant('PRIVATE_PROPERTIES'));
    }

    public function test_a_struct_with_a_key_encoder_field_serialized_by_an_earlier_version_still_loads(): void
    {
        $payload = base64_decode(self::KEY_ENCODER_FIELD_PAYLOAD_FROM_MAIN, true);
        self::assertIsString($payload);

        $s = unserialize($payload);

        self::assertInstanceOf(KeyEncoderFieldStruct::class, $s);
        self::assertSame('example', $s->find(Keyword::create('keyEncoder')));
        self::assertSame('{"keyEncoder":"example","b":1}', json_encode($s));
        self::assertTrue($s->equals(new KeyEncoderFieldStruct('example', 1)));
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
