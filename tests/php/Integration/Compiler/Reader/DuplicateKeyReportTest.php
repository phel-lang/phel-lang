<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use PhelTest\Integration\Compiler\AbstractCompilerRuntimeTestCase;
use PhelTest\Support\RendersRejectionReportTrait;

/**
 * Pins what a repeated constant key in a map or set literal prints. The
 * reader used to keep one of the entries and drop the other without a word.
 */
final class DuplicateKeyReportTest extends AbstractCompilerRuntimeTestCase
{
    use RendersRejectionReportTrait;

    private const string SOURCE = 'duplicate.phel';

    public function test_a_repeated_map_key_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL203] Duplicate key: :a
            in duplicate.phel:1

            1| {:a 1 :a 2}
                     ^^

            REPORT;

        self::assertSame($expected, $this->report('{:a 1 :a 2}'));
    }

    public function test_a_repeated_set_element_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL203] Duplicate key: "b"
            in duplicate.phel:1

            1| #{:a "b" 1 "b"}
                          ^^^

            REPORT;

        self::assertSame($expected, $this->report('#{:a "b" 1 "b"}'));
    }

    public function test_a_repeated_ratio_key_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL203] Duplicate key: 1/2
            in duplicate.phel:1

            1| {1/2 :a 2/4 :b}
                       ^^^

            REPORT;

        self::assertSame($expected, $this->report('{1/2 :a 2/4 :b}'));
    }

    public function test_a_repeated_symbol_key_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL203] Duplicate key: a
            in duplicate.phel:1

            1| {a 1 a 2}
                    ^

            REPORT;

        self::assertSame($expected, $this->report('{a 1 a 2}'));
    }

    public function test_a_repeated_vector_key_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL203] Duplicate key: [1 2]
            in duplicate.phel:1

            1| {[1 2] :a [1 2] :b}
                         ^^^^^

            REPORT;

        self::assertSame($expected, $this->report('{[1 2] :a [1 2] :b}'));
    }
}
