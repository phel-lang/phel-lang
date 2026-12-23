<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use InvalidArgumentException;
use Phel;
use Phel\Lang\Keyword;
use PHPUnit\Framework\TestCase;

final class KeywordTest extends TestCase
{
    public function test_get_name(): void
    {
        $keyword = Keyword::create('test');
        $this->assertSame('test', $keyword->getName());
    }

    public function test_get_hash(): void
    {
        $keyword = Keyword::create('test');
        $this->assertSame(crc32(':test'), $keyword->hash());

        $keyword = Keyword::create('test', 'foo');
        $this->assertSame(crc32(':foo/test'), $keyword->hash());
    }

    public function test_get_namespace(): void
    {
        $keyword = Keyword::create('bar', 'foo');
        $this->assertSame('foo', $keyword->getNamespace());

        $keyword = Keyword::create('bar');
        $this->assertNull($keyword->getNamespace());
    }

    public function test_an_unserialized_keyword_is_the_interned_one_when_nobody_used_it_before(): void
    {
        $serialized = str_replace('placeholder', 'never-used1', serialize(Keyword::create('placeholder')));

        $keyword = unserialize($serialized);

        self::assertSame(Keyword::create('never-used1'), $keyword);
        self::assertSame(crc32(':never-used1'), $keyword->hash());
    }

    public function test_an_unserialized_copy_is_announced(): void
    {
        $keyword = Keyword::create('role', 'app');

        $copy = unserialize(serialize($keyword));

        self::assertNotSame($keyword, $copy);
        self::assertTrue($keyword->equals($copy));
        self::assertSame(['app', 'role', $keyword->hash()], [$copy->getNamespace(), $copy->getName(), $copy->hash()]);
        self::assertTrue(Keyword::$hasCopies);
    }

    public function test_a_clone_is_announced(): void
    {
        Keyword::$hasCopies = false;

        $copy = clone Keyword::create('role');

        self::assertTrue($copy->equals(Keyword::create('role')));
        self::assertTrue(Keyword::$hasCopies);
    }

    public function test_empty_string_namespace_is_preserved(): void
    {
        $keyword = Keyword::create('hi', '');
        $this->assertSame('', $keyword->getNamespace());
        $this->assertSame('hi', $keyword->getName());
        $this->assertSame('/hi', $keyword->getFullName());
        $this->assertSame(':/hi', $keyword->__toString());
    }

    public function test_empty_string_namespace_distinct_from_null(): void
    {
        $withEmptyNs = Keyword::create('hi', '');
        $withNullNs = Keyword::create('hi');

        $this->assertSame('', $withEmptyNs->getNamespace());
        $this->assertNull($withNullNs->getNamespace());
        $this->assertNotSame($withEmptyNs, $withNullNs);
        $this->assertFalse($withEmptyNs->equals($withNullNs));
    }

    public function test_nul_namespace_distinct_from_null_when_null_comes_first(): void
    {
        $withoutNs = Keyword::create('nul-first-a');
        $withNulNs = Keyword::create('nul-first-a', "\0");

        $this->assertNull($withoutNs->getNamespace());
        $this->assertSame("\0", $withNulNs->getNamespace());
        $this->assertFalse($withoutNs->equals($withNulNs));
        $this->assertSame($withoutNs, Keyword::create('nul-first-a'));
        $this->assertSame($withNulNs, Keyword::create('nul-first-a', "\0"));
    }

    public function test_nul_namespace_distinct_from_null_when_nul_comes_first(): void
    {
        $withNulNs = Keyword::create('nul-first-b', "\0");
        $withoutNs = Keyword::create('nul-first-b');

        $this->assertNull($withoutNs->getNamespace());
        $this->assertSame("\0", $withNulNs->getNamespace());
        $this->assertFalse($withNulNs->equals($withoutNs));
    }

    public function test_empty_string_namespace_interns_same_instance(): void
    {
        $keyword1 = Keyword::create('hi', '');
        $keyword2 = Keyword::create('hi', '');
        $this->assertSame($keyword1, $keyword2);
    }

    public function test_create_splits_namespace_on_first_slash(): void
    {
        $keyword = Keyword::create('foo/bar');
        $this->assertSame('foo', $keyword->getNamespace());
        $this->assertSame('bar', $keyword->getName());

        $keyword = Keyword::create('a/b/c');
        $this->assertSame('a', $keyword->getNamespace());
        $this->assertSame('b/c', $keyword->getName());
    }

    public function test_create_with_bare_slash_keeps_slash_as_name(): void
    {
        $keyword = Keyword::create('/');
        $this->assertNull($keyword->getNamespace());
        $this->assertSame('/', $keyword->getName());
    }

    public function test_create_with_trailing_slash_yields_empty_name(): void
    {
        $keyword = Keyword::create('a/');
        $this->assertSame('a', $keyword->getNamespace());
        $this->assertSame('', $keyword->getName());
    }

    public function test_create_with_explicit_namespace_keeps_name_verbatim(): void
    {
        $keyword = Keyword::create('b/c', 'a');
        $this->assertSame('a', $keyword->getNamespace());
        $this->assertSame('b/c', $keyword->getName());
    }

    public function test_create_for_namespace_does_not_split(): void
    {
        $keyword = Keyword::createForNamespace(null, 'a/b');
        $this->assertNull($keyword->getNamespace());
        $this->assertSame('a/b', $keyword->getName());

        $keyword = Keyword::createForNamespace('a', 'b/c');
        $this->assertSame('a', $keyword->getNamespace());
        $this->assertSame('b/c', $keyword->getName());
    }

    public function test_intern_pool_distinguishes_nil_namespace_from_split_forms(): void
    {
        // (ns nil, name "a/b") and (ns "a", name "b") used to collide under
        // the flat "$namespace/$name" intern key.
        $unqualified = Keyword::createForNamespace(null, 'a/b');
        $qualified = Keyword::create('b', 'a');

        $this->assertNotSame($unqualified, $qualified);
        $this->assertFalse($unqualified->equals($qualified));
    }

    public function test_create_from_string_interns_same_instance_as_literal_form(): void
    {
        // (keyword "foo/bar") must be the same interned keyword as :foo/bar.
        $this->assertSame(Keyword::create('bar', 'foo'), Keyword::create('foo/bar'));
    }

    public function test_equals(): void
    {
        $keyword1 = Keyword::create('test');
        $keyword2 = Keyword::create('test');
        $this->assertTrue($keyword1->equals($keyword1));
        $this->assertTrue($keyword1->equals($keyword2));
        $this->assertTrue($keyword2->equals($keyword1));
    }

    public function test_equals_with_namespace(): void
    {
        $keyword1 = Keyword::create('test', 'foo');
        $keyword2 = Keyword::create('test', 'foo');
        $this->assertTrue($keyword1->equals($keyword1));
        $this->assertTrue($keyword1->equals($keyword2));
        $this->assertTrue($keyword2->equals($keyword1));
    }

    public function test_not_equals(): void
    {
        $keyword1 = Keyword::create('test');
        $keyword2 = Keyword::create('test1');
        $this->assertFalse($keyword1->equals($keyword2));
        $this->assertFalse($keyword2->equals($keyword1));
        $this->assertFalse($keyword1->equals('test'));
        $this->assertFalse($keyword1->equals(':test'));
    }

    public function test_not_equals_with_namespace(): void
    {
        $keyword1 = Keyword::create('test', 'foo');
        $keyword2 = Keyword::create('test1', 'foo');
        $keyword3 = Keyword::create('test', 'bar');
        $this->assertFalse($keyword1->equals($keyword2));
        $this->assertFalse($keyword2->equals($keyword1));
        $this->assertFalse($keyword1->equals('test'));
        $this->assertFalse($keyword1->equals(':test'));
        $this->assertFalse($keyword1->equals($keyword3));
        $this->assertFalse($keyword3->equals($keyword1));
    }

    public function test_identical(): void
    {
        $keyword1 = Keyword::create('test');
        $keyword2 = Keyword::create('test');
        $this->assertTrue($keyword1->identical($keyword1));
        $this->assertTrue($keyword1->identical($keyword2));
        $this->assertTrue($keyword2->identical($keyword1));
    }

    public function test_identical_with_namespace(): void
    {
        $keyword1 = Keyword::create('test', 'foo');
        $keyword2 = Keyword::create('test', 'foo');
        $this->assertTrue($keyword1->identical($keyword1));
        $this->assertTrue($keyword1->identical($keyword2));
        $this->assertTrue($keyword2->identical($keyword1));
    }

    public function test_interned_same_instance(): void
    {
        $keyword1 = Keyword::create('interned');
        $keyword2 = Keyword::create('interned');
        $this->assertSame($keyword1, $keyword2);
    }

    public function test_interned_same_instance_with_namespace(): void
    {
        $keyword1 = Keyword::create('interned', 'ns');
        $keyword2 = Keyword::create('interned', 'ns');
        $this->assertSame($keyword1, $keyword2);
    }

    public function test_interned_different_instances_for_different_names(): void
    {
        $keyword1 = Keyword::create('a');
        $keyword2 = Keyword::create('b');
        $this->assertNotSame($keyword1, $keyword2);
    }

    public function test_to_string(): void
    {
        $keyword = Keyword::create('test');
        $this->assertSame(':test', $keyword->__toString());
    }

    public function test_invoke(): void
    {
        $keyword1 = Keyword::create('test1');
        $keyword2 = Keyword::create('test2');
        $table = Phel::map(Keyword::create('test1'), 'abc');
        $this->assertSame('abc', $keyword1($table));
        $this->assertNull($keyword2($table));
        $this->assertSame('xyz', $keyword2($table, 'xyz'));
    }

    public function test_invoke_returns_null_for_present_null_value_with_default(): void
    {
        $keyword = Keyword::create('a');
        $table = Phel::map($keyword, null);

        $this->assertNull($keyword($table, 'fallback'));
    }

    public function test_invoke_on_set_returns_keyword_when_present(): void
    {
        $keyword1 = Keyword::create('test1');
        $keyword2 = Keyword::create('test2');
        $set = Phel::set([$keyword1]);

        $this->assertSame($keyword1, $keyword1($set));
        $this->assertNull($keyword2($set));
        $this->assertSame('fallback', $keyword2($set, 'fallback'));
    }

    public function test_invoke_on_nil_returns_default(): void
    {
        $keyword = Keyword::create('missing');
        $this->assertNull($keyword(null));
        $this->assertSame('fallback', $keyword(null, 'fallback'));
    }

    public function test_equals_survives_deserialization_outside_intern_pool(): void
    {
        // `unserialize` rebuilds a Keyword bypassing the intern pool (the
        // read-result cache serializes live keyword-keyed maps). The twin is a
        // distinct instance, so equality must be value-based or cached lookups
        // silently miss; `identical?` stays reference identity.
        $interned = Keyword::create('macro', 'foo');
        $twin = unserialize(serialize($interned));
        $this->assertInstanceOf(Keyword::class, $twin);

        $this->assertNotSame($interned, $twin);
        $this->assertTrue($interned->equals($twin));
        $this->assertTrue($twin->equals($interned));
        $this->assertSame($interned->hash(), $twin->hash());
        $this->assertFalse($interned->identical($twin));
    }

    public function test_deserialized_keyword_keyed_map_still_resolves_lookup(): void
    {
        // Regression for the intermediate-cache hard-fail: a map keyed by a
        // live keyword, serialized then restored, must still answer a lookup
        // by a freshly-interned keyword of the same name.
        $restored = unserialize(serialize(Phel::map(Keyword::create('macro'), true)));

        $this->assertTrue(Keyword::create('macro')($restored));
    }

    public function test_a_keyword_carries_no_metadata(): void
    {
        $this->assertNull(Keyword::create('a')->getMeta());
    }

    public function test_with_meta_on_a_keyword_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Keyword :ns/a cannot carry metadata');

        Keyword::create('a', 'ns')->withMeta(Phel::map(Keyword::create('k'), true));
    }

    public function test_compare_to_puts_a_keyword_without_a_namespace_first(): void
    {
        $plain = Keyword::create('b');
        $namespaced = Keyword::create('a', 'ns');

        self::assertSame(-1, $plain->compareTo($namespaced));
        self::assertSame(1, $namespaced->compareTo($plain));
    }

    public function test_compare_to_orders_by_namespace_then_name(): void
    {
        self::assertSame(-1, Keyword::create('z', 'a')->compareTo(Keyword::create('a', 'b')));
        self::assertSame(-1, Keyword::create('a', 'ns')->compareTo(Keyword::create('b', 'ns')));
        self::assertSame(0, Keyword::create('a', 'ns')->compareTo(unserialize(serialize(Keyword::create('a', 'ns')))));
    }

    public function test_compare_to_reads_names_and_namespaces_as_bytes(): void
    {
        self::assertSame(-1, Keyword::create('10')->compareTo(Keyword::create('1e1')));
        self::assertSame(-1, Keyword::create('10')->compareTo(Keyword::create('9')));
        self::assertSame(-1, Keyword::create('a', '10')->compareTo(Keyword::create('a', '1e1')));
    }
}
