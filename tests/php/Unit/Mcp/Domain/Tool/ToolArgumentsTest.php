<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Domain\Tool;

use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

final class ToolArgumentsTest extends TestCase
{
    public function test_typed_reads(): void
    {
        $arguments = new ToolArguments(['s' => 'x', 'i' => 2.0, 'l' => ['a', 'b'], 'n' => null]);

        self::assertSame('x', $arguments->requiredString('s'));
        self::assertNull($arguments->optionalString('n'));
        self::assertSame(2, $arguments->requiredInt('i', 1, 3));
        self::assertSame(7, $arguments->optionalInt('missing', 7, 1, 9));
        self::assertSame(['a', 'b'], $arguments->requiredStringList('l'));
        self::assertSame([], $arguments->optionalStringList('missing'));
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideInvalidReads')]
    public function test_invalid_reads_name_the_argument(array $values, string $read, string $message): void
    {
        $arguments = new ToolArguments($values);

        $this->expectException(InvalidToolArgumentException::class);
        $this->expectExceptionMessage($message);

        match ($read) {
            'string' => $arguments->requiredString('a'),
            'int' => $arguments->requiredInt('a', 1, 5),
            default => $arguments->requiredStringList('a'),
        };
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidReads(): iterable
    {
        yield 'missing string' => [[], 'string', 'Missing required argument "a".'];
        yield 'number for a string' => [['a' => 1], 'string', 'Argument "a" must be a string.'];
        yield 'fraction for an int' => [['a' => 2.5], 'int', 'Argument "a" must be an integer.'];
        yield 'int out of range' => [['a' => 9], 'int', 'Argument "a" must be between 1 and 5, got 9.'];
        yield 'object for a list' => [['a' => ['k' => 'v']], 'list', 'Argument "a" must be an array of strings.'];
        yield 'empty entry' => [['a' => ['']], 'list', 'Argument "a" must be an array of non-empty strings.'];
        yield 'empty list' => [['a' => []], 'list', 'Argument "a" must list at least one entry.'];
    }

    public function test_a_result_payload_is_always_a_json_object(): void
    {
        $result = ToolResult::success([])->toArray();

        self::assertSame('{}', json_encode($result['structuredContent'], JSON_THROW_ON_ERROR));
        self::assertSame('{}', $result['content'][0]['text']);
        self::assertFalse($result['isError']);
    }
}
