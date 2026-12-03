<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Parser;

use Phel\Compiler\Application\Lexer;
use Phel\Compiler\Application\Parser;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Parser\Exceptions\UnexpectedParserException;
use Phel\Compiler\Domain\Parser\ExpressionParserFactory;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Parser\Node\FileNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NestingDepthParserTest extends TestCase
{
    public static function provideOpenerAndCloser(): iterable
    {
        yield 'list' => ['(', ')'];
        yield 'vector' => ['[', ']'];
        yield 'map' => ['{', '}'];
        yield 'quote' => ["'", ''];
        yield 'meta' => ['^:a ', ''];
    }

    #[DataProvider('provideOpenerAndCloser')]
    public function test_it_rejects_forms_nested_past_the_limit(string $opener, string $closer): void
    {
        $code = str_repeat($opener, 100_000) . 'x' . str_repeat($closer, 100_000);

        try {
            $this->parse($code);
            self::fail('Expected an UnexpectedParserException');
        } catch (UnexpectedParserException $unexpectedParserException) {
            self::assertSame('Forms nest deeper than 1024 levels.', $unexpectedParserException->getMessage());
            self::assertSame(ErrorCode::PARSER_ERROR, $unexpectedParserException->getErrorCode());
        }
    }

    public function test_it_reads_forms_nested_up_to_the_limit(): void
    {
        $code = str_repeat('[', 1023) . 'x' . str_repeat(']', 1023);

        self::assertCount(1, $this->parse($code)->getChildren());
    }

    public function test_the_limit_counts_depth_not_length(): void
    {
        $code = '[' . str_repeat('[x] ', 5000) . ']';

        self::assertCount(1, $this->parse($code)->getChildren());
    }

    private function parse(string $code): FileNode
    {
        $parser = new Parser(new ExpressionParserFactory(), new GlobalEnvironment());

        return $parser->parseAll(new Lexer()->lexString($code, 'deep.phel'));
    }
}
