<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use DateTimeImmutable;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\TagHandlerException;
use Phel\Lang\TagHandlers\BuiltinTagHandlers;
use Phel\Lang\TagRegistry;
use Phel\Lang\UUID;
use Phel\Shared\Printer\Printer;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use function strtoupper;

final class ReaderTaggedLiteralTest extends TestCase
{
    use ReadsSourceTrait;

    public function test_uuid_tagged_literal_reads_as_uuid_value(): void
    {
        $value = $this->read('#uuid "00000000-0000-0000-0000-000000000000"');

        self::assertInstanceOf(UUID::class, $value);
        self::assertSame('00000000-0000-0000-0000-000000000000', (string) $value);
    }

    public function test_uuid_tagged_literal_lowercases_input(): void
    {
        $value = $this->read('#uuid "550E8400-E29B-41D4-A716-446655440000"');

        self::assertInstanceOf(UUID::class, $value);
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', (string) $value);
    }

    public function test_uuid_tagged_literal_rejects_invalid_format(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('is not a canonical UUID string');
        $this->read('#uuid "not-a-uuid"');
    }

    public function test_tag_handler_failure_stays_reachable_as_previous(): void
    {
        try {
            $this->read('#uuid "not-a-uuid"');
            self::fail('Expected a ReaderException');
        } catch (ReaderException $readerException) {
            // The located reader error carries the snippet the user sees; the
            // handler's own exception stays reachable for the error log.
            self::assertInstanceOf(TagHandlerException::class, $readerException->getPrevious());
        }
    }

    public function test_uuid_tagged_literal_requires_string_form(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('#uuid expects a string literal');
        $this->read('#uuid 42');
    }

    public function test_unknown_tagged_literal_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage("Unknown tagged literal '#something'");
        $this->read('#something "x"');
    }

    public function test_php_tagged_literal_on_vector_expands_to_indexed_array_call(): void
    {
        $form = $this->read('#php [1 2 3]');

        self::assertInstanceOf(PersistentListInterface::class, $form);
        self::assertSame('php-indexed-array', $form->get(0)->getName());
        self::assertSame(1, $form->get(1));
        self::assertSame(2, $form->get(2));
        self::assertSame(3, $form->get(3));
    }

    public function test_php_tagged_literal_on_map_expands_to_associative_array_call(): void
    {
        $form = $this->read('#php {:a :first :app/b :second}');

        self::assertInstanceOf(PersistentListInterface::class, $form);
        self::assertSame('php-associative-array', $form->get(0)->getName());
        self::assertSame('a', $form->get(1));
        self::assertSame(Keyword::create('first'), $form->get(2));
        self::assertSame('app/b', $form->get(3));
        self::assertSame(Keyword::create('second'), $form->get(4));
    }

    public function test_php_tagged_literal_rejects_non_collection_form(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('#php expects a vector literal');
        $this->read('#php 42');
    }

    public function test_inst_tagged_literal_returns_datetime(): void
    {
        BuiltinTagHandlers::registerAll(TagRegistry::getInstance());

        $result = $this->readAny('#inst "2026-04-20T12:00:00Z"');

        self::assertInstanceOf(DateTimeImmutable::class, $result);
        self::assertSame('2026-04-20T12:00:00+00:00', $result->format(DATE_ATOM));
    }

    public function test_inst_tagged_literal_defaults_missing_offset_to_utc(): void
    {
        BuiltinTagHandlers::registerAll(TagRegistry::getInstance());

        $result = $this->readAny('#inst "2026-04-20T12:00:00"');

        self::assertInstanceOf(DateTimeImmutable::class, $result);
        self::assertSame('2026-04-20T12:00:00+00:00', $result->format(DATE_ATOM));
    }

    public function test_inst_tagged_literal_rejects_invalid_string(): void
    {
        BuiltinTagHandlers::registerAll(TagRegistry::getInstance());

        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('is not a valid ISO 8601');
        $this->read('#inst "bad-date"');
    }

    public function test_regex_tagged_literal_returns_delimited_pattern(): void
    {
        BuiltinTagHandlers::registerAll(TagRegistry::getInstance());

        self::assertSame('/[a-z]+/u', $this->read('#regex "[a-z]+"'));
    }

    public function test_regex_tagged_literal_rejects_non_string(): void
    {
        BuiltinTagHandlers::registerAll(TagRegistry::getInstance());

        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('#regex expects a string literal');
        $this->read('#regex 42');
    }

    public function test_unknown_tag_lists_registered_tags(): void
    {
        $registry = TagRegistry::getInstance();
        $registry->clear();
        BuiltinTagHandlers::registerAll($registry);

        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Registered tags: #inst, #php, #regex, #uuid');
        $this->read('#xyz "x"');
    }

    public function test_runtime_registered_tag_applies_handler(): void
    {
        $registry = TagRegistry::getInstance();
        BuiltinTagHandlers::registerAll($registry);
        $registry->register('shout', static fn(mixed $s): string => strtoupper((string) $s));

        try {
            self::assertSame('HELLO', $this->read('#shout "hello"'));
        } finally {
            $registry->unregister('shout');
        }
    }

    public function test_handler_throwing_arbitrary_error_is_wrapped_with_tag_name(): void
    {
        $registry = TagRegistry::getInstance();
        BuiltinTagHandlers::registerAll($registry);
        $registry->register('boom', static function (mixed $_): never {
            throw new RuntimeException('kaboom');
        });

        try {
            $this->expectException(ReaderException::class);
            $this->expectExceptionMessage("Tagged-literal handler for '#boom' threw an error: kaboom");
            $this->read('#boom "ignored"');
        } finally {
            $registry->unregister('boom');
        }
    }

    public function test_unknown_tag_error_points_to_register_tag_api(): void
    {
        $registry = TagRegistry::getInstance();
        $registry->clear();
        BuiltinTagHandlers::registerAll($registry);

        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Use `(register-tag "xyz" f)` to register a handler');
        $this->read('#xyz "x"');
    }

    public function test_preserved_reader_conditionals_still_select_runtime_values(): void
    {
        self::assertSame(1, $this->read('#?(:default 0 :phel 1 :clj 2)'));
        self::assertSame(2, $this->read('#?(:clj 1 :default 2)'));
        self::assertSame(3, $this->read('#?(:phel #?(:phel 3 :default 4))'));
        self::assertSame([1, 2, 3], $this->read('[#?@(:phel [1 2] :default [9]) 3]')->toArray());
        self::assertSame([3], $this->read('[#?(:clj 1) #?@(:clj [2]) 3]')->toArray());
        self::assertSame([1, 2], $this->read('[#?@(:phel [#?(:phel 1) #?@(:phel [2])])]')->toArray());
        self::assertSame(1, $this->read('#?(:phel 1 :clj #unknown 2)'));
        self::assertSame([1, 2], $this->read('[#?@(:phel #?(:phel [1 2]))]')->toArray());
    }

    public function test_reader_conditionals_resolve_nested_feature_keywords(): void
    {
        self::assertSame(1, $this->read('#?(#?(:phel :phel) 1 :default 2)'));
        self::assertSame(1, $this->read('#?(:default 2 #?(:phel #?(:phel :phel)) 1)'));
        self::assertSame(2, $this->read('#?(#?(:phel :default) 2 :clj 3)'));
        self::assertSame([1, 2], $this->read('[#?@(#?(:phel :phel) [1 2] :default [3])]')->toArray());
        self::assertSame([1, 2], $this->read('[#?@(:default [3] #?(:phel #?(:phel :phel)) [1 2])]')->toArray());
    }

    public function test_reader_conditionals_in_php_tag_prefix_contexts(): void
    {
        self::assertSame('(php-indexed-array 1 2)', Printer::readable()->print($this->read('#php #?(:phel [1 2])')));
        self::assertSame('(php-indexed-array 1 2)', Printer::readable()->print($this->read('#php [#?@(:phel [1 2])]')));
        self::assertSame('(php-associative-array "a" 1)', Printer::readable()->print($this->read('#php {#?@(:phel [:a 1])}')));
    }

    public function test_reader_conditionals_in_other_prefix_contexts(): void
    {
        self::assertSame('(quote [1 2])', Printer::readable()->print($this->read("'#?(:phel [1 2])")));
        self::assertSame('(quote [1 2])', Printer::readable()->print($this->read("'[ #?@(:phel [1 2])]")));
        self::assertTrue($this->read('^#?(:phel :flag) #?(:phel [])')->getMeta()->find(Keyword::create('flag')));
    }
}
