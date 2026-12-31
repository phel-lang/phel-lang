<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use PhelTest\Integration\Compiler\AbstractCompilerRuntimeTestCase;
use PhelTest\Support\RendersRejectionReportTrait;

/**
 * Pins what `~@` outside a collection prints. It used to escape the compiler
 * as a bare `SpliceNotInListException` with no location at all.
 */
final class InvalidSpliceReportTest extends AbstractCompilerRuntimeTestCase
{
    use RendersRejectionReportTrait;

    private const string SOURCE = 'splice.phel';

    public function test_a_splice_outside_a_collection_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL202] Unquote-splicing (~@) is only valid inside a collection within a quasiquote
            in splice.phel:1

            1| `~@xs
                ^^^^

            REPORT;

        self::assertSame($expected, $this->report('`~@xs'));
    }

    public function test_unquote_outside_quasiquote_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL210] ~ is not valid outside quasiquote
            in splice.phel:1

            1| ~xs
               ^^^

            REPORT;

        self::assertSame($expected, $this->report('~xs'));
    }

    public function test_splice_outside_quasiquote_is_a_located_reader_error(): void
    {
        $expected = <<<'REPORT'
            [PHEL210] ~@ is not valid outside quasiquote
            in splice.phel:1

            1| ~@xs
               ^^^^

            REPORT;

        self::assertSame($expected, $this->report('~@xs'));
    }
}
