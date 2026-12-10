<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use Phel;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Printer\Printer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReaderMapAndMetaTest extends TestCase
{
    use ReadsSourceTrait;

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
}
