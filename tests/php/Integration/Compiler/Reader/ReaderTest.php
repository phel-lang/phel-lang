<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use Phel;
use Phel\Compiler\Domain\Parser\Exceptions\UnexpectedParserException;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;

final class ReaderTest extends TestCase
{
    use ReadsSourceTrait;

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

    public function test_regex_literal(): void
    {
        self::assertSame(
            '/\d+/u',
            $this->read('#"\d+"'),
        );
    }

    public function test_multibyte_character_literals_read_as_single_values(): void
    {
        self::assertSame('é', $this->read('\\é'));
        $characters = $this->read('[\\é \\€ \\😀]');

        self::assertInstanceOf(PersistentVectorInterface::class, $characters);
        self::assertSame(['é', '€', '😀'], $characters->toArray());
    }
}
