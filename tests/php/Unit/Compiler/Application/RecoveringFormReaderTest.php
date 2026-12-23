<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Application;

use Gacela\Framework\Attribute\CacheableConfig;
use Gacela\Framework\Gacela;
use Phel\Compiler\CompilerFacade;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function iterator_to_array;

final class RecoveringFormReaderTest extends TestCase
{
    protected function setUp(): void
    {
        CacheableConfig::reset();
        Gacela::bootstrap(__DIR__);
    }

    protected function tearDown(): void
    {
        CacheableConfig::reset();
    }

    /**
     * @param array<string, int> $names      the definitions and their lines
     * @param ?int               $brokenLine of the first form that cannot be read
     */
    #[DataProvider('provideSources')]
    public function test_it_reads_every_form_that_can_be_read(string $source, array $names, ?int $brokenLine): void
    {
        $generator = new CompilerFacade()->readFormsWithGaps($source, 'typing.phel');

        $found = [];
        foreach (iterator_to_array($generator, false) as $form) {
            self::assertInstanceOf(PersistentListInterface::class, $form);
            $name = $form->get(1);
            self::assertInstanceOf(Symbol::class, $name);
            $found[$name->getName()] = $name->getStartLocation()?->getLine();
        }

        self::assertSame($names, $found);
        self::assertSame($brokenLine, $generator->getReturn());
    }

    /**
     * @return iterable<string, array{string, array<string, int>, ?int}>
     */
    public static function provideSources(): iterable
    {
        yield 'nothing' => ['', [], null];
        yield 'nothing broken' => ["(def a 1)\n\n(def b 2)\n", ['a' => 1, 'b' => 3], null];
        yield 'a bracket is missing' => [
            "(def a 1)\n\n(defn b [x]\n  (inc x)\n\n(def c 3)\n(def d 4)\n",
            ['a' => 1, 'c' => 6, 'd' => 7],
            3,
        ];
        yield 'a bracket too many' => ["(def a 1))\n(def b 2)\n", ['a' => 1, 'b' => 2], 1];
        yield 'the wrong bracket' => ["(def a [1)\n(def b 2)\n", ['b' => 2], 1];
        yield 'a quote is missing' => ["(def a \"x)\n(def b 2)\n", ['b' => 2], 1];
        yield 'two broken forms' => ["(def a\n(def b 2)\n(def c\n(def d 4)", ['b' => 2, 'd' => 4], 1];
        yield 'what the lexer refuses' => ["(def a #)\n(def b 2)", ['b' => 2], 1];
        yield 'what the reader refuses' => ["(def a {:x})\n(def b 2)", ['b' => 2], 1];
        yield 'the last form' => ["(def a 1)\n(def b", ['a' => 1], 2];
        yield 'windows line ends' => ["(def a\r\n\r\n(def b 2)\r\n", ['b' => 3], 1];
        yield 'a lone carriage return' => ["(def a 1)\r(def b 2)\n(def c\n(def d 4)\n(def e 5)", ['a' => 1, 'b' => 2, 'd' => 4, 'e' => 5], 3];
        yield 'ignored forms in front' => ["#_ #_ (x) (y)\n(def a 1)\n(def b\n(def c 3)", ['a' => 2, 'c' => 4], 3];
        yield 'what only a run knows' => ["(def a ::s/key)\n(def b #my/tag {:x 1})\n", ['a' => 1, 'b' => 2], null];
    }
}
