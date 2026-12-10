<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Parser\ExpressionParser;

use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Parser\ExpressionParser\AtomParser;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\SourceLocation;
use Phel\Shared\Parser\Node\NumberNode;
use Phel\Shared\Parser\Node\Token;
use PHPUnit\Framework\TestCase;

final class AtomParserBigNumberLiteralTest extends TestCase
{
    public function test_parse_bigint_literal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 2);
        $node = $parser->parse(new Token(Token::T_ATOM, '1N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(1, $node->getValue());
    }

    public function test_parse_zero_bigint_literal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 2);
        $node = $parser->parse(new Token(Token::T_ATOM, '0N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(0, $node->getValue());
    }

    public function test_parse_negative_bigint_literal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 5);
        $node = $parser->parse(new Token(Token::T_ATOM, '-123N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(-123, $node->getValue());
    }

    public function test_parse_positive_signed_bigint_literal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 5);
        $node = $parser->parse(new Token(Token::T_ATOM, '+123N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(123, $node->getValue());
    }

    public function test_parse_bigint_literal_with_underscores(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 10);
        $node = $parser->parse(new Token(Token::T_ATOM, '1_000_000N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(1_000_000, $node->getValue());
    }

    public function test_parse_bigint_literal_above_php_int_max_promotes(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 20);
        $node = $parser->parse(new Token(Token::T_ATOM, '9223372036854775808N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigInt::class, $value);
        self::assertSame('9223372036854775808', (string) $value);
    }

    public function test_parse_bigint_literal_below_php_int_min_promotes(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 21);
        $node = $parser->parse(new Token(Token::T_ATOM, '-9223372036854775809N', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigInt::class, $value);
        self::assertSame('-9223372036854775809', (string) $value);
    }

    public function test_parse_bigdec_literal_integer(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 2);
        $node = $parser->parse(new Token(Token::T_ATOM, '1M', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigDecimal::class, $value);
        self::assertSame('1', (string) $value);
    }

    public function test_parse_bigdec_literal_decimal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 4);
        $node = $parser->parse(new Token(Token::T_ATOM, '1.5M', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigDecimal::class, $value);
        self::assertSame('1.5', (string) $value);
    }

    public function test_parse_negative_bigdec_literal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 9);
        $node = $parser->parse(new Token(Token::T_ATOM, '-123.456M', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigDecimal::class, $value);
        self::assertSame('-123.456', (string) $value);
    }

    public function test_parse_zero_bigdec_literal(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 2);
        $node = $parser->parse(new Token(Token::T_ATOM, '0M', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigDecimal::class, $value);
        self::assertSame('0', (string) $value);
    }

    public function test_parse_bigdec_literal_with_exponent(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 6);
        $node = $parser->parse(new Token(Token::T_ATOM, '1.5e3M', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigDecimal::class, $value);
        self::assertSame('1500', (string) $value);
    }

    public function test_parse_bigdec_literal_with_underscores(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 10);
        $node = $parser->parse(new Token(Token::T_ATOM, '1_000.5_5M', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        $value = $node->getValue();
        self::assertInstanceOf(BigDecimal::class, $value);
        self::assertSame('1000.55', (string) $value);
    }
}
