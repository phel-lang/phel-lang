<?php

declare(strict_types=1);

namespace PhelTest\Unit\Command\Domain\Exceptions;

use Generator;
use Phel\Command\Domain\Exceptions\ExceptionArgsPrinter;
use Phel\Shared\Printer\Printer;
use Phel\Shared\Printer\PrinterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ExceptionArgsPrinterTest extends TestCase
{
    public function test_parse_args_as_string(): void
    {
        $argsPrinter = $this->createExceptionArgsPrinter();
        $actual = $argsPrinter->parseArgsAsString(['1', '2']);
        self::assertSame(' 1 2', $actual);
    }

    public function test_parse_args_as_string_truncates_long_args(): void
    {
        $argsPrinter = $this->createExceptionArgsPrinter();
        $longArg = str_repeat('x', 250);
        $actual = $argsPrinter->parseArgsAsString([$longArg]);
        self::assertSame(' ' . str_repeat('x', 200) . '...', $actual);
    }

    public function test_parse_args_as_string_renders_a_host_object_as_a_single_argument(): void
    {
        $argsPrinter = new ExceptionArgsPrinter(Printer::readable());
        $actual = $argsPrinter->parseArgsAsString([new stdClass(), 1]);
        self::assertSame(' #<stdClass> 1', $actual);
    }

    public function test_parse_args_as_string_marks_an_argument_that_throws_when_printed(): void
    {
        $printer = $this->createStub(PrinterInterface::class);
        $printer->method('print')->willReturnCallback(static fn(mixed $arg): string => $arg === 'bad'
            ? throw new RuntimeException('boom')
            : (string) $arg);

        $actual = new ExceptionArgsPrinter($printer)->parseArgsAsString(['bad', 'ok']);

        self::assertSame(' #<unprintable: RuntimeException> ok', $actual);
    }

    #[DataProvider('providerBuildPhpArgsString')]
    public function test_build_php_args_string(array $args, string $expected): void
    {
        $argsPrinter = $this->createExceptionArgsPrinter();
        $actual = $argsPrinter->buildPhpArgsString($args);
        self::assertSame($expected, $actual);
    }

    public static function providerBuildPhpArgsString(): Generator
    {
        yield 'null' => [
            [null],
            'NULL',
        ];

        yield 'short string' => [
            ['short string'],
            "'short string'",
        ];

        yield 'long string' => [
            ['example long string'],
            "'example long st...'",
        ];

        yield 'booleans' => [
            [true, false],
            'true, false',
        ];

        yield 'array' => [
            [[1,2,3]],
            'Array',
        ];

        yield 'object' => [
            [new stdClass()],
            'Object(stdClass)',
        ];

        $resource = tmpfile();
        yield 'resource' => [
            [$resource],
            (string) $resource,
        ];
    }

    private function createExceptionArgsPrinter(): ExceptionArgsPrinter
    {
        return new ExceptionArgsPrinter($this->stubPrinter());
    }

    private function stubPrinter(): PrinterInterface
    {
        $printer = $this->createStub(PrinterInterface::class);
        $printer->method('print')->willReturnCallback(static fn($arg): string => $arg);

        return $printer;
    }
}
