<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Printer;

use Phel\Lang\TypeFactory;
use Phel\Shared\Printer\Printer;
use PHPUnit\Framework\TestCase;

use function strlen;

final class MaxValuesPrinterTest extends TestCase
{
    public function test_it_prints_dots_after_the_limit_and_counts_each_print_anew(): void
    {
        $printer = new Printer(readable: true, maxValues: 3);
        $vector = TypeFactory::getInstance()->persistentVectorFromArray([1, 2, 3, 4]);

        self::assertSame('[1 2 ... ...]', $printer->print($vector));
        self::assertSame('[1 2 ... ...]', $printer->print($vector));
    }

    public function test_arrays_that_all_refer_to_each_other_end(): void
    {
        $printed = new Printer(readable: true, maxValues: 2000)->print($this->arraysThatReferToEachOther());

        self::assertStringContainsString('...', $printed);
        self::assertLessThan(200_000, strlen($printed));
    }

    /**
     * @return array<int, mixed>
     */
    private function arraysThatReferToEachOther(): array
    {
        $nodes = [];
        for ($i = 0; $i < 10; ++$i) {
            $nodes[$i] = [];
        }

        for ($i = 0; $i < 10; ++$i) {
            for ($j = 0; $j < 10; ++$j) {
                $nodes[$i][$j] = &$nodes[$j];
            }
        }

        return $nodes;
    }
}
