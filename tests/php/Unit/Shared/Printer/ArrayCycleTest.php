<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Printer;

use Phel\Lang\TypeFactory;
use Phel\Shared\Printer\Printer;
use PHPUnit\Framework\TestCase;

final class ArrayCycleTest extends TestCase
{
    public function test_an_array_that_holds_itself_ends_in_a_cycle_mark(): void
    {
        $loop = [1];
        $loop['self'] = &$loop;

        $printed = Printer::readable()->print(TypeFactory::getInstance()->persistentVectorFromArray([$loop]));

        self::assertStringEndsWith('"self":#<cycle>]>]>]', $printed);
    }

    public function test_the_same_reference_twice_is_no_cycle(): void
    {
        $shared = [1];
        $array = [&$shared, &$shared];

        self::assertSame('<PHP-Array [<PHP-Array [1]>, <PHP-Array [1]>]>', Printer::readable()->print($array));
    }
}
