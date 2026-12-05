<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application\Tool;

use Phel\Mcp\Application\Tool\TrailingJson;
use PHPUnit\Framework\TestCase;

use function hrtime;
use function str_repeat;

final class TrailingJsonTest extends TestCase
{
    public function test_it_reads_the_list_past_brackets_and_quotes_in_strings(): void
    {
        $stdout = 'printed [a "b] {' . '[{"message":"a \"[quoted]\" text \\\\","n":[1,{"k":"}"}]}]' . "\n";

        self::assertSame([['message' => 'a "[quoted]" text \\', 'n' => [1, ['k' => '}']]]], TrailingJson::list($stdout));
    }

    public function test_it_reads_an_object_after_output_on_the_same_line(): void
    {
        self::assertSame(['code' => 'PHEL001'], TrailingJson::object('config says hi {"code":"PHEL001"}'));
    }

    public function test_output_that_does_not_end_in_json_gives_null(): void
    {
        self::assertNull(TrailingJson::list("[1, 2]\ndone\n"));
        self::assertNull(TrailingJson::list('broken [1, 2'));
        self::assertNull(TrailingJson::object('[1, 2]'));
    }

    public function test_a_large_prefix_of_vectors_reads_in_linear_time(): void
    {
        $stdout = str_repeat("[a b]\n", 500_000) . '[]';
        $start = hrtime(true);

        self::assertSame([], TrailingJson::list($stdout));
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }
}
