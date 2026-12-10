<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use DateTimeImmutable;
use Phel;
use Phel\Compiler\Application\Lexer;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\CompilerFactory;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Parser\Exceptions\UnexpectedParserException;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\TagHandlerException;
use Phel\Lang\TagHandlers\BuiltinTagHandlers;
use Phel\Lang\TagRegistry;
use Phel\Lang\TypeInterface;
use Phel\Lang\UUID;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Phel\Shared\Printer\Printer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use function get_debug_type;
use function is_scalar;
use function sprintf;
use function strtoupper;

final class ReaderTest extends TestCase
{
    private CompilerFacadeInterface $compilerFacade;

    public static function setUpBeforeClass(): void
    {
        // We initialize the environment here because we don't want to let
        // others define the environment for us.
        GlobalEnvironmentSingleton::reset();
        GlobalEnvironmentSingleton::initialize();
        Phel::clear();
    }

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Symbol::resetGen();
        $this->compilerFacade = new CompilerFacade();
    }

    protected function tearDown(): void
    {
        DeprecationWarnings::reset();
    }

    public function test_read_number(): void
    {
        self::assertSame(1, $this->read('1'));
        self::assertSame(10, $this->read('10'));
        self::assertSame(100, $this->read('100'));
        self::assertSame(10.0, $this->read('10.0'));
        self::assertSame(1.1, $this->read('1.1'));
        self::assertSame(10.11, $this->read('10.11'));
        self::assertSame(1337, $this->read('0x539'));
        self::assertSame(1337, $this->read('0x5_3_9'));
        self::assertSame(1337, $this->read('02471'));
        self::assertSame(1337, $this->read('024_71'));
        self::assertSame(1337, $this->read('0b10100111001'));
        self::assertSame(1337, $this->read('0b0101_0011_1001'));
        self::assertSame(1337.0, $this->read('1337e0'));
        self::assertSame(-1337, $this->read('-1337'));
        self::assertSame(-1337.0, $this->read('-1337.0'));
        self::assertSame(1337, $this->read('+1337'));
        self::assertSame(1337.0, $this->read('+1337.0'));
        self::assertSame(1.2e3, $this->read('1.2e3'));
        self::assertSame(7E-10, $this->read('7E-10'));
    }

    public function test_read_ratio_literal_returns_rational(): void
    {
        $value = $this->read('1/2');

        self::assertInstanceOf(Ratio::class, $value);
        self::assertSame('1', (string) $value->numerator());
        self::assertSame('2', (string) $value->denominator());
    }

    public function test_read_ratio_literal_normalises_to_int_when_integral(): void
    {
        self::assertSame(2, $this->read('4/2'));
    }

    public function test_read_zero_denominator_ratio_throws_at_parse_time(): void
    {
        $this->expectException(UnexpectedParserException::class);
        $this->expectExceptionMessage('Invalid ratio 1/0: the denominator is zero');
        $this->read('1/0');
    }

    public function test_read_keyword(): void
    {
        self::assertEquals(
            $this->loc(Keyword::create('test'), 1, 0, 1, 5),
            $this->read(':test'),
        );
    }

    public function test_read_boolean(): void
    {
        self::assertTrue($this->read('true'));
        self::assertFalse($this->read('false'));
    }

    public function test_read_nil(): void
    {
        self::assertNull(
            $this->read('nil'),
        );
    }

    public function test_read_symbol(): void
    {
        self::assertEquals(
            $this->loc(Symbol::create('test'), 1, 0, 1, 4),
            $this->read('test'),
        );
    }

    public function test_read_list(): void
    {
        self::assertEquals(
            $this->loc(Phel::list(), 1, 0, 1, 2),
            $this->read('()'),
        );
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Phel::list(), 1, 1, 1, 3),
            ]), 1, 0, 1, 4),
            $this->read('(())'),
        );

        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 3),
            $this->read('(a)'),
        );

        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
                $this->loc(Symbol::create('b'), 1, 3, 1, 4),
            ]), 1, 0, 1, 5),
            $this->read('(a b)'),
        );
    }

    public function test_read_vector(): void
    {
        self::assertEquals(
            $this->loc(Phel::vector(), 1, 0, 1, 2),
            $this->read('[]'),
        );
        self::assertEquals(
            $this->loc(Phel::vector([
                $this->loc(Phel::vector(), 1, 1, 1, 3),
            ]), 1, 0, 1, 4),
            $this->read('[[]]'),
        );

        self::assertEquals(
            $this->loc(Phel::vector([
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 3),
            $this->read('[a]'),
        );

        self::assertEquals(
            $this->loc(Phel::vector([
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
                $this->loc(Symbol::create('b'), 1, 3, 1, 4),
            ]), 1, 0, 1, 5),
            $this->read('[a b]'),
        );
    }

    public function test_read_empty_set(): void
    {
        self::assertEquals(
            $this->loc(Phel::set(), 1, 0, 1, 3),
            $this->read('#{}'),
        );
    }

    public function test_read_set(): void
    {
        self::assertEquals(
            $this->loc(Phel::set([
                $this->loc(Symbol::create('a'), 1, 2, 1, 3),
                $this->loc(Symbol::create('b'), 1, 4, 1, 5),
            ]), 1, 0, 1, 6),
            $this->read('#{a b}'),
        );
    }

    public function test_read_inline_comment(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
                $this->loc(Symbol::create('c'), 1, 7, 1, 8),
            ]), 1, 0, 1, 9),
            $this->read('(a #_b c)'),
        );
    }

    public function test_quote(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 2),
            $this->read("'a"),
        );
    }

    public function test_deref(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                Symbol::create(Symbol::NAME_DEREF),
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 2),
            $this->read('@a'),
        );
    }

    public function test_var_quote_expands_to_var_special_form(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                Symbol::create(Symbol::NAME_VAR),
                $this->loc(Symbol::create('bar'), 1, 2, 1, 5),
            ]), 1, 0, 1, 5),
            $this->read("#'bar"),
        );
    }

    public function test_var_quote_inside_list(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create('var?'), 1, 1, 1, 5),
                $this->loc(Phel::list([
                    Symbol::create(Symbol::NAME_VAR),
                    $this->loc(Symbol::create('bar'), 1, 8, 1, 11),
                ]), 1, 6, 1, 12),
            ]), 1, 0, 1, 12),
            $this->read("(var? #'bar)"),
        );
    }

    public function test_comma_outside_quasiquote_is_ignored(): void
    {
        self::assertEquals(
            $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            $this->read(',a'),
        );
    }

    public function test_comma_before_a_deref_is_just_whitespace(): void
    {
        // `,@` used to be unquote-splicing. Both characters keep their own
        // meaning now, so this reads exactly like `@a`, as it does in Clojure.
        // Compared by value: the leading comma shifts the source columns by
        // one, which is the only difference between the two readings.
        self::assertTrue($this->read('@a')->equals($this->read(',@a')));
    }

    #[DataProvider('unquotes_outside_quasiquote')]
    public function test_unquote_outside_quasiquote_reports_its_location(string $source, int $column): void
    {
        try {
            $this->read($source);
            self::fail('An unquote outside quasiquote must be rejected.');
        } catch (ReaderException $readerException) {
            self::assertSame(ErrorCode::READER_ERROR, $readerException->getErrorCode());
            self::assertEquals(new SourceLocation('string', 1, $column), $readerException->getStartLocation());
            self::assertStringContainsString('outside quasiquote', $readerException->getMessage());
            self::assertSame($source, $readerException->getCodeSnippet()->getCode());
        }
    }

    public static function unquotes_outside_quasiquote(): iterable
    {
        yield 'unquote' => ['~a', 0];
        yield 'splice' => ['~@a', 0];
        yield 'list' => ['(println ~a)', 9];
        yield 'vector' => ['[~@a]', 1];
        yield 'ordinary quote' => ["'~a", 1];
        yield 'excess unquote' => ['`(~~a)', 3];
    }

    public function test_nested_quasiquote_allows_matching_unquote_depth(): void
    {
        self::assertTrue($this->read('a')->equals($this->read('``~~a')));
        $expected = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo)) (phel.core/list (apply phel.core/list (phel.core/concat (phel.core/list (quote bar)) (phel.core/list a))))))');
        self::assertTrue($expected->equals($this->read('`(foo ~`(bar ~a))')));
    }

    public function test_reader_restores_quasiquote_context_after_errors(): void
    {
        $reader = new CompilerFactory()->createReader();
        foreach (['`(~~a)', '`~@a', '~a'] as $source) {
            $node = $this->compilerFacade->parseNext($this->compilerFacade->lexString($source));
            self::assertInstanceOf(NodeInterface::class, $node);
            try {
                $reader->read($node);
                self::fail('Expected a reader error.');
            } catch (ReaderException $exception) {
                self::assertSame($source === '`~@a' ? ErrorCode::INVALID_SPLICE : ErrorCode::READER_ERROR, $exception->getErrorCode());
            }
        }

        $node = $this->compilerFacade->parseNext($this->compilerFacade->lexString('`(foo ~a)'));
        self::assertInstanceOf(NodeInterface::class, $node);
        self::assertTrue($reader->read($node)->getAst()->equals($this->read('`(foo ~a)')));
    }

    public function test_quasiquote1(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create(Symbol::NAME_QUOTE), 1, 1, 1, 8),
                $this->loc(Symbol::create(Symbol::NAME_UNQUOTE), 1, 1, 1, 8),
            ]), 1, 0, 1, 8),
            $this->read(sprintf('`%s', Symbol::NAME_UNQUOTE)),
        );
    }

    public function test_quasiquote2(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create(Symbol::NAME_QUOTE), 1, 1, 1, 2),
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 2),
            $this->read('`a'),
        );
    }

    public function test_quasiquote3(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo)) (phel.core/list bar)))', true);
        $l2 = $this->read('`(foo ~bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote4(): void
    {
        $l1 = $this->read("'a", true);
        $l2 = $this->read('``~a', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote5(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo)) bar))', true);
        $l2 = $this->read('`(foo ~@bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote6(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list foo) bar))', true);
        $l2 = $this->read('`(~foo ~@bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote7(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat foo bar))', true);
        $l2 = $this->read('`(~@foo ~@bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote8(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat foo bar (phel.core/list 1) (phel.core/list "string") (phel.core/list :keyword) (phel.core/list true) (phel.core/list nil)))', true);
        $l2 = $this->read('`(~@foo ~@bar 1 "string" :keyword true nil)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_with_tilde_unquote(): void
    {
        $comma = $this->read('`(foo ~bar)', true);
        $tilde = $this->read('`(foo ~bar)', true);
        self::assertTrue($comma->equals($tilde));
    }

    public function test_quasiquote_with_tilde_unquote_splicing(): void
    {
        $comma = $this->read('`(foo ~@bar)', true);
        $tilde = $this->read('`(foo ~@bar)', true);
        self::assertTrue($comma->equals($tilde));
    }

    public function test_quasiquote_map_with_tilde_quote_unquote(): void
    {
        $comma = $this->read("`{:actual ~'error}", true);
        $tilde = $this->read("`{:actual ~'error}", true);
        self::assertTrue($comma->equals($tilde));
    }

    public function test_quasiquote_map_matches_issue_1201_shape(): void
    {
        // Faithful reproduction of the `success-opts#` map from issue #1201:
        // a quasiquoted map containing multiple `'~x` entries plus a `~'sym`.
        // The original bug surfaced as "Maps must have an even number of
        // parameters" because the lexer did not recognise `~` as unquote.
        $tildeSrc = "`{:type :pass :message '~msg :expected '~form :actual ~'error}";

        // Reading it at all is the assertion: the bug raised on read.
        self::assertNotNull($this->read($tildeSrc, true));
    }

    public function test_quasiquote_auto_gensym(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote bar__2))))', true);
        $l2 = $this->read('`(foo# bar#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_cached_value(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote foo__1))))', true);
        $l2 = $this->read('`(foo# foo#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_mixed_values(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote bar__2)) (phel.core/list (quote foo__1))))', true);
        $l2 = $this->read('`(foo# bar# foo#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_hash_suffix(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote bar__2))))', true);
        $l2 = $this->read('`(foo# bar#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_hash_suffix_cached_value(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote foo__1))))', true);
        $l2 = $this->read('`(foo# foo#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_hash_auto_gensym_does_not_emit_deprecation(): void
    {
        // Syntax deprecations are opt-in (`--warn-deprecations`).
        DeprecationWarnings::enable();

        $warning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$warning): bool {
            $warning = $errstr;
            return true;
        }, E_USER_DEPRECATED);

        try {
            $this->read('`(foo#)', true);
        } finally {
            restore_error_handler();
        }

        self::assertNull($warning);
    }

    public function test_read_string(): void
    {
        self::assertSame(
            'abc',
            $this->read('"abc"'),
        );

        self::assertSame(
            'ab"c',
            $this->read('"ab\"c"'),
        );

        self::assertSame(
            "\\\r\n\t\f\v\e\$",
            $this->read('"\\\\\r\n\t\f\v\e\$"'),
        );

        self::assertSame(
            'read $abc sign',
            $this->read('"read $abc sign"'),
        );

        self::assertSame(
            "\x41",
            $this->read('"\x41"'),
        );

        self::assertSame(
            "\u{65}",
            $this->read('"\u{65}"'),
        );

        self::assertSame(
            "\u{129}",
            $this->read('"\u{129}"'),
        );

        self::assertSame(
            "\u{1000}",
            $this->read('"\u{1000}"'),
        );

        self::assertSame(
            "\u{10000}",
            $this->read('"\u{10000}"'),
        );

        self::assertSame(
            "\u{2007}",
            $this->read('"\u2007"'),
        );

        self::assertSame(
            "\77",
            $this->read('"\77"'),
        );
    }

    public function test_read_empty_map(): void
    {
        self::assertEquals(
            $this->loc(Phel::map(), 1, 0, 1, 2),
            $this->read('{}'),
        );
    }

    public function test_map_table1(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::map(
                    $this->loc(Keyword::create('a'), 1, 1, 1, 3),
                    1,
                ),
                1,
                0,
                1,
                6,
            ),
            $this->read('{:a 1}'),
        );
    }

    public function test_map_table2(): void
    {
        self::assertEquals(
            $this->loc(Phel::map(
                $this->loc(Keyword::create('a'), 1, 1, 1, 3),
                1,
                $this->loc(Keyword::create('b'), 1, 6, 1, 8),
                2,
            ), 1, 0, 1, 11),
            $this->read('{:a 1 :b 2}'),
        );
    }

    public function test_map_with_commas(): void
    {
        self::assertEquals(
            $this->loc(Phel::map(
                $this->loc(Keyword::create('a'), 1, 1, 1, 3),
                1,
                $this->loc(Keyword::create('b'), 1, 7, 1, 9),
                2,
            ), 1, 0, 1, 12),
            $this->read('{:a 1, :b 2}'),
        );
    }

    public function test_map_uneven(): void
    {
        $this->expectException(ReaderException::class);
        $this->read('{:a}');
    }

    public function test_map_with_a_repeated_constant_key_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Duplicate key: :a');
        $this->read('{:a 1 :b 2 :a 3}');
    }

    public function test_quoted_map_with_a_repeated_constant_key_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Duplicate key: 1');
        $this->read("'{1 :x 1 :y}");
    }

    public function test_set_with_a_repeated_constant_element_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Duplicate key: nil');
        $this->read('#{nil true nil}');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerRepeatedExactNumberKey(): iterable
    {
        yield 'ratio map key' => ['{1/2 :a 1/2 :b}', 'Duplicate key: 1/2'];
        yield 'equal ratios in lowest terms' => ['{1/2 :a 2/4 :b}', 'Duplicate key: 1/2'];
        yield 'ratio set element' => ['#{1/2 1/2}', 'Duplicate key: 1/2'];
        yield 'bigint map key' => ['{99999999999999999999N :a 99999999999999999999N :b}', 'Duplicate key: 99999999999999999999'];
        yield 'bigint set element' => ['#{99999999999999999999N 99999999999999999999N}', 'Duplicate key: 99999999999999999999'];
        yield 'bigdec map key' => ['{1.5M :a 1.5M :b}', 'Duplicate key: 1.5M'];
        yield 'bigdec with a different scale' => ['{1.5M :a 1.50M :b}', 'Duplicate key: 1.50M'];
        yield 'bigdec set element' => ['#{1.5M 1.5M}', 'Duplicate key: 1.5M'];
    }

    #[DataProvider('providerRepeatedExactNumberKey')]
    public function test_a_repeated_exact_number_key_throws(string $source, string $message): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage($message);
        $this->read($source);
    }

    public function test_map_with_a_repeated_symbol_key_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Duplicate key: x');
        $this->read('{x 1 x 2}');
    }

    public function test_map_with_a_repeated_vector_key_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Duplicate key: [1 2]');
        $this->read('{[1 2] :a [1 2] :b}');
    }

    public function test_set_with_a_repeated_symbol_throws(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Duplicate key: a');
        $this->read('#{a a}');
    }

    public function test_set_with_a_repeated_call_keeps_one_element(): void
    {
        self::assertSame('#{(f)}', Printer::readable()->print($this->read('#{(f) (f)}')));
    }

    public function test_int_and_float_keys_are_distinct(): void
    {
        self::assertSame('{1 :a, 1.0 :b}', Printer::readable()->print($this->read('{1 :a 1.0 :b}')));
    }

    public function test_meta_keyword(): void
    {
        self::assertEquals(
            $this->loc(
                $this->withMeta(
                    Symbol::create('test'),
                    Phel::map(
                        $this->loc(Keyword::create('test'), 1, 1, 1, 6),
                        true,
                    ),
                ),
                1,
                7,
                1,
                11,
            ),
            $this->read('^:test test'),
        );
    }

    public function test_meta_string(): void
    {
        self::assertEquals(
            $this->loc(
                $this->withMeta(
                    Symbol::create('test'),
                    Phel::map(
                        Keyword::create('tag'),
                        'test',
                    ),
                ),
                1,
                8,
                1,
                12,
            ),
            $this->read('^"test" test'),
        );
    }

    public function test_meta_symbol(): void
    {
        self::assertEquals(
            $this->loc(
                $this->withMeta(
                    Symbol::create('test'),
                    Phel::map(
                        Keyword::create('tag'),
                        $this->loc(Symbol::create('String'), 1, 1, 1, 7),
                    ),
                ),
                1,
                8,
                1,
                12,
            ),
            $this->read('^String test'),
        );
    }

    public function test_meta_table(): void
    {
        self::assertEquals(
            $this->loc(
                $this->withMeta(
                    Symbol::create('test'),
                    Phel::map(
                        $this->loc(Keyword::create('a'), 1, 2, 1, 4),
                        1,
                        $this->loc(Keyword::create('b'), 1, 7, 1, 9),
                        2,
                    ),
                ),
                1,
                13,
                1,
                17,
            ),
            $this->read('^{:a 1 :b 2} test'),
        );
    }

    public function test_concat_meta(): void
    {
        self::assertEquals(
            $this->loc(
                $this->withMeta(
                    Symbol::create('test'),
                    Phel::map(
                        $this->loc(Keyword::create('b'), 1, 5, 1, 7),
                        true,
                        $this->loc(Keyword::create('a'), 1, 1, 1, 3),
                        true,
                    ),
                ),
                1,
                8,
                1,
                12,
            ),
            $this->read('^:a ^:b test'),
        );
    }

    public function test_vector_meta(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Metadata must be a Symbol, String, Keyword or Map');
        $this->read('^[:a] test');
    }

    public function test_meta_on_string(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Metadata can only applied to classes that implement MetaInterface');
        $this->read('^a "test"');
    }

    public function test_meta_on_keyword(): void
    {
        $this->expectException(ReaderException::class);
        $this->expectExceptionMessage('Metadata cannot be applied to a keyword');
        $this->read('^:a :k');
    }

    public function test_read_short_fn_zero_args(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector(),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                        ]),
                        1,
                        0,
                        1,
                        6,
                    ),
                ]),
                1,
                0,
                1,
                6,
            ),
            $this->read('#(add)'),
        );
    }

    public function test_read_short_fn_one_arg(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 7),
                        ]),
                        1,
                        0,
                        1,
                        8,
                    ),
                ]),
                1,
                0,
                1,
                8,
            ),
            $this->read('#(add %)'),
        );
    }

    public function test_read_short_fn_one_arg_two_times(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 7),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 8, 1, 9),
                        ]),
                        1,
                        0,
                        1,
                        10,
                    ),
                ]),
                1,
                0,
                1,
                10,
            ),
            $this->read('#(add % %)'),
        );
    }

    public function test_read_short_fn_two_arguments(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                        Symbol::createGenerated('__short_fn_2_2'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_2_2'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %2)'),
        );
    }

    public function test_read_short_fn_arguments_twice(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %1)'),
        );
    }

    public function test_read_short_fn_missing_argument(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                        Symbol::createGenerated('__short_fn_undefined_3'),
                        Symbol::createGenerated('__short_fn_3_2'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_3_2'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %3)'),
        );
    }

    public function test_read_short_fn_rest_arguments(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                        Symbol::create('&'),
                        Symbol::createGenerated('__short_fn_rest_2'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_rest_2'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %&)'),
        );
    }

    public function test_short_fn_rest_argument_multiple_times(): void
    {
        $this->assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::create('&'),
                        Symbol::createGenerated('__short_fn_rest_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('concat'), 1, 2, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_rest_1'), 1, 9, 1, 11),
                            $this->loc(Symbol::createGenerated('__short_fn_rest_1'), 1, 12, 1, 14),
                        ]),
                        1,
                        0,
                        1,
                        15,
                    ),
                ]),
                1,
                0,
                1,
                15,
            ),
            $this->read('#(concat %& %&)'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nestedHashFunctions(): iterable
    {
        yield 'direct nesting' => ['#(f #(g %) %)'];
        yield 'selected conditional' => ['#(f #?(:phel #(g %) :clj 1) %)'];
        yield 'selected splicing conditional' => ['#(f #?@(:phel [#(g %)] :clj []) %)'];
    }

    #[DataProvider('nestedHashFunctions')]
    public function test_nested_hash_function_errors_point_to_the_inner_function(string $source): void
    {
        try {
            $this->read($source);
            self::fail('Expected a nested shorthand function reader error');
        } catch (ReaderException $readerException) {
            self::assertSame('Nested #()s are not allowed', $readerException->getMessage());
            self::assertSame(ErrorCode::READER_ERROR, $readerException->getErrorCode());
            self::assertSame(strpos($source, '#(', 2), $readerException->getStartLocation()->getColumn());
        }
    }

    public function test_hash_functions_ignore_unselected_conditional_branches(): void
    {
        $form = $this->read('#(f #?(:clj #(g %) :phel %) %)');
        self::assertCount(1, $form->get(1));
    }

    public function test_read_hash_fn_zero_args(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector(),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                        ]),
                        1,
                        0,
                        1,
                        6,
                    ),
                ]),
                1,
                0,
                1,
                6,
            ),
            $this->read('#(add)'),
        );
    }

    public function test_read_hash_fn_one_arg(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 7),
                        ]),
                        1,
                        0,
                        1,
                        8,
                    ),
                ]),
                1,
                0,
                1,
                8,
            ),
            $this->read('#(add %)'),
        );
    }

    public function test_read_hash_fn_two_args(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                        Symbol::createGenerated('__short_fn_2_2'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_2_2'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %2)'),
        );
    }

    public function test_read_hash_fn_rest_args(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                        Symbol::create('&'),
                        Symbol::createGenerated('__short_fn_rest_2'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_rest_2'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %&)'),
        );
    }

    public function test_hash_fn_percent_used_twice(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 7),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 8, 1, 9),
                        ]),
                        1,
                        0,
                        1,
                        10,
                    ),
                ]),
                1,
                0,
                1,
                10,
            ),
            $this->read('#(add % %)'),
        );
    }

    public function test_hash_fn_numbered_percent_used_twice(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %1)'),
        );
    }

    public function test_hash_fn_missing_argument(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::createGenerated('__short_fn_1_1'),
                        Symbol::createGenerated('__short_fn_undefined_3'),
                        Symbol::createGenerated('__short_fn_3_2'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::createGenerated('__short_fn_1_1'), 1, 6, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_3_2'), 1, 9, 1, 11),
                        ]),
                        1,
                        0,
                        1,
                        12,
                    ),
                ]),
                1,
                0,
                1,
                12,
            ),
            $this->read('#(add %1 %3)'),
        );
    }

    public function test_hash_fn_rest_argument_multiple_times(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector([
                        Symbol::create('&'),
                        Symbol::createGenerated('__short_fn_rest_1'),
                    ]),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('concat'), 1, 2, 1, 8),
                            $this->loc(Symbol::createGenerated('__short_fn_rest_1'), 1, 9, 1, 11),
                            $this->loc(Symbol::createGenerated('__short_fn_rest_1'), 1, 12, 1, 14),
                        ]),
                        1,
                        0,
                        1,
                        15,
                    ),
                ]),
                1,
                0,
                1,
                15,
            ),
            $this->read('#(concat %& %&)'),
        );
    }

    public function test_dollar_is_regular_symbol_inside_hash_fn(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    Symbol::create(Symbol::NAME_FN),
                    Phel::vector(),
                    $this->loc(
                        Phel::list([
                            $this->loc(Symbol::create('add'), 1, 2, 1, 5),
                            $this->loc(Symbol::create('$'), 1, 6, 1, 7),
                        ]),
                        1,
                        0,
                        1,
                        8,
                    ),
                ]),
                1,
                0,
                1,
                8,
            ),
            $this->read('#(add $)'),
        );
    }

    public function test_percent_is_regular_symbol_outside_short_fn(): void
    {
        self::assertEquals(
            $this->loc(
                Phel::list([
                    $this->loc(Symbol::create('add'), 1, 1, 1, 4),
                    $this->loc(Symbol::create('%'), 1, 5, 1, 6),
                ]),
                1,
                0,
                1,
                7,
            ),
            $this->read('(add %)'),
        );
    }

    public function test_regex_literal(): void
    {
        self::assertSame(
            '/\d+/u',
            $this->read('#"\d+"'),
        );
    }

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

    public function test_multibyte_character_literals_read_as_single_values(): void
    {
        self::assertSame('é', $this->read('\\é'));
        $characters = $this->read('[\\é \\€ \\😀]');

        self::assertInstanceOf(PersistentVectorInterface::class, $characters);
        self::assertSame(['é', '€', '😀'], $characters->toArray());
    }

    private function read(string $string, bool $withLocation = true): float|bool|int|string|TypeInterface|null
    {
        $ast = $this->readAny($string, $withLocation);

        if ($ast === null || is_scalar($ast) || $ast instanceof TypeInterface) {
            return $ast;
        }

        self::fail(sprintf('Unexpected read result of type %s', get_debug_type($ast)));
    }

    private function readAny(string $string, bool $withLocation = true): mixed
    {
        Symbol::resetGen();
        $tokenStream = $this->compilerFacade->lexString($string, Lexer::DEFAULT_SOURCE, $withLocation);

        do {
            $parseTree = $this->compilerFacade->parseNext($tokenStream);
            if (!$parseTree instanceof NodeInterface) {
                return null;
            }
        } while ($parseTree instanceof TriviaNodeInterface);

        return $this->compilerFacade->read($parseTree)->getAst();
    }

    private function withMeta(mixed $x, PersistentMapInterface $t): mixed
    {
        return $x->withMeta($t);
    }

    private function loc(TypeInterface $x, int $beginLine, int $beginColumn, int $endLine, int $endColumn): TypeInterface
    {
        return $x
            ->setStartLocation(new SourceLocation('string', $beginLine, $beginColumn))
            ->setEndLocation(new SourceLocation('string', $endLine, $endColumn));
    }
}
