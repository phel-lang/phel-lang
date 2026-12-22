<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Reader;

use Phel;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Reader\QuasiquoteTransformer;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QuasiquoteTest extends TestCase
{
    protected function tearDown(): void
    {
        DeprecationWarnings::reset();
    }

    public function test_transform_unquote(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertSame(
            1,
            $q->transform(Phel::list([Symbol::create(Symbol::NAME_UNQUOTE), 1])),
        );
    }

    public function test_transform_unquote_splicing(): void
    {
        $this->expectException(RuntimeException::class);
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        $q->transform(Phel::list([Symbol::create(Symbol::NAME_UNQUOTE_SPLICING), 1]));
    }

    public function test_a_string_with_the_name_of_an_unquote_is_data(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());

        foreach ([Symbol::NAME_UNQUOTE, Symbol::NAME_UNQUOTE_SPLICING] as $name) {
            $result = $q->transform(Phel::list([$name, 1]));

            self::assertInstanceOf(PersistentListInterface::class, $result);
            self::assertEquals(Symbol::create(Symbol::NAME_APPLY), $result->first());
        }
    }

    public function test_transform_create_list(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_APPLY),
                Symbol::createForNamespace('phel.core', Symbol::NAME_LIST),
                Phel::list([
                    Symbol::createForNamespace('phel.core', Symbol::NAME_CONCAT),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 1]),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 2]),
                ]),
            ]),
            $q->transform(Phel::list([1, 2])),
        );
    }

    public function test_transform_create_list_with_unquote_splicing(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_APPLY),
                Symbol::createForNamespace('phel.core', Symbol::NAME_LIST),
                Phel::list([
                    Symbol::createForNamespace('phel.core', Symbol::NAME_CONCAT),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 1]),
                    2,
                ]),
            ]),
            $q->transform(Phel::list([
                1,
                Phel::list([
                    Symbol::create(Symbol::NAME_UNQUOTE_SPLICING),
                    2,
                ]),
            ])),
        );
    }

    public function test_transform_create_list_with_unquote(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_APPLY),
                Symbol::createForNamespace('phel.core', Symbol::NAME_LIST),
                Phel::list([
                    Symbol::createForNamespace('phel.core', Symbol::NAME_CONCAT),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 1]),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 2]),
                ]),
            ]),
            $q->transform(Phel::list([
                1,
                Phel::list([
                    Symbol::create(Symbol::NAME_UNQUOTE),
                    2,
                ]),
            ])),
        );
    }

    public function test_transform_create_vector(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_APPLY),
                Symbol::createForNamespace('phel.core', Symbol::NAME_VECTOR),
                Phel::list([
                    Symbol::createForNamespace('phel.core', Symbol::NAME_CONCAT),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 1]),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 2]),
                ]),
            ]),
            $q->transform(Phel::vector([1, 2])),
        );
    }

    public function test_transform_create_map(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_APPLY),
                Symbol::createForNamespace('phel.core', Symbol::NAME_MAP),
                Phel::list([
                    Symbol::createForNamespace('phel.core', Symbol::NAME_CONCAT),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 'a']),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 1]),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 'b']),
                    Phel::list([Symbol::createForNamespace('phel.core', Symbol::NAME_LIST), 2]),
                ]),
            ]),
            $q->transform(Phel::map('a', 1, 'b', 2)),
        );
    }

    public function test_transform_empty_vector_is_quoted(): void
    {
        // An empty vector has count 0, so it skips the create-vector branch and,
        // not being a literal, falls through to createOtherwise: (quote []).
        $emptyVector = Phel::vector([]);

        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Phel::vector([]),
            ]),
            $q->transform($emptyVector),
        );
    }

    public function test_transform_empty_list_is_quoted(): void
    {
        // An empty list must not be mistaken for an (unquote ...)/(unquote-splicing ...)
        // form: get(0) would throw on it. It skips the create-list branch and falls
        // through to createOtherwise: (quote ()).
        $emptyList = Phel::list([]);

        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Phel::list([]),
            ]),
            $q->transform($emptyList),
        );
    }

    public function test_transform_empty_map_is_quoted(): void
    {
        // An empty map has count 0, so it skips the create-map branch and,
        // not being a literal, falls through to createOtherwise: (quote {}).
        $emptyMap = Phel::map();

        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Phel::map(),
            ]),
            $q->transform($emptyMap),
        );
    }

    public function test_transform_int(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertSame(
            1,
            $q->transform(1),
        );
    }

    public function test_transform_string(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertSame(
            'a',
            $q->transform('a'),
        );
    }

    public function test_transform_float(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertSame(
            1.1,
            $q->transform(1.1),
        );
    }

    public function test_transform_boolean(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertTrue(
            $q->transform(true),
        );
    }

    public function test_transform_null(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertNull(
            $q->transform(null),
        );
    }

    public function test_transform_keyword(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Keyword::create('test'),
            $q->transform(Keyword::create('test')),
        );
    }

    public function test_transform_unknown_symbol(): void
    {
        $q = new QuasiquoteTransformer(new GlobalEnvironment());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Symbol::create('test'),
            ]),
            $q->transform(Symbol::create('test')),
        );
    }

    public function test_transform_global_symbol(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('test', Symbol::create('abc'));

        $q = new QuasiquoteTransformer($env);
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Symbol::createForNamespace('test', 'abc'),
            ]),
            $q->transform(Symbol::createForNamespace('test', 'abc')),
        );
    }

    public function test_trailing_dollar_is_no_longer_an_auto_gensym(): void
    {
        // `foo$` was the Phel-specific auto-gensym spelling. A trailing `$` is
        // now an ordinary character, so the symbol is namespace-qualified like
        // any other rather than being replaced by a generated one.
        $q = new QuasiquoteTransformer(new GlobalEnvironment());

        $result = $q->transform($this->locatedSymbol('foo$'));

        self::assertInstanceOf(PersistentListInterface::class, $result);
        $quoted = $result->get(1);
        self::assertInstanceOf(Symbol::class, $quoted);
        self::assertSame('foo$', $quoted->getName(), 'the name survives verbatim, no gensym suffix');
    }

    public function test_hash_auto_gensym_does_not_emit_deprecation(): void
    {
        // Syntax deprecations are opt-in (`--warn-deprecations`).
        DeprecationWarnings::enable();

        $warning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$warning): bool {
            $warning = $errstr;
            return true;
        }, E_USER_DEPRECATED);

        try {
            $q = new QuasiquoteTransformer(new GlobalEnvironment());
            $q->transform(Symbol::create('foo#'));
        } finally {
            restore_error_handler();
        }

        self::assertNull($warning);
    }

    public function test_dollar_auto_gensym_without_a_location_stays_silent(): void
    {
        // A symbol with no source location cannot be attributed to a line the
        // user can edit, so it is not worth reporting.
        DeprecationWarnings::enable();

        $warning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$warning): bool {
            $warning = $errstr;
            return true;
        }, E_USER_DEPRECATED);

        try {
            $q = new QuasiquoteTransformer(new GlobalEnvironment());
            $q->transform(Symbol::create('foo$'));
        } finally {
            restore_error_handler();
        }

        self::assertNull($warning);
    }

    private function locatedSymbol(string $name): Symbol
    {
        $symbol = Symbol::create($name);
        $symbol->setStartLocation(new SourceLocation('/app/user.phel', 3, 7));

        return $symbol;
    }
}
