<?php

declare(strict_types=1);

namespace PhelTest\Unit\Printer\TypePrinter;

use Phel\Lang\PhelVar;
use Phel\Shared\Printer\TypePrinter\VarPrinter;
use PHPUnit\Framework\TestCase;

final class VarPrinterTest extends TestCase
{
    public function test_prints_with_var_quote_syntax(): void
    {
        $ref = new PhelVar('user', 'my-var');

        self::assertSame("#'user/my-var", new VarPrinter()->print($ref));
    }

    public function test_prints_namespace_with_dot_separator(): void
    {
        $ref = new PhelVar('phel.core', 'map');

        self::assertSame("#'phel.core/map", new VarPrinter()->print($ref));
    }

    public function test_prints_the_namespace_as_it_is_written(): void
    {
        $ref = new PhelVar('my_app.my_lib', 'my-var');

        self::assertSame("#'my-app.my-lib/my-var", new VarPrinter()->print($ref));
    }
}
