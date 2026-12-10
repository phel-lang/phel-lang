<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Parser\ExpressionParser;

use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Parser\Exceptions\NumberParserException;
use Phel\Compiler\Domain\Parser\ExpressionParser\AtomParser;
use Phel\Lang\BigInt;
use Phel\Lang\SourceLocation;
use Phel\Shared\Parser\Node\NumberNode;
use Phel\Shared\Parser\Node\Token;
use PHPUnit\Framework\TestCase;

final class AtomParserRadixLiteralTest extends TestCase
{
    public function test_parse_binary_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 6);
        $node = $parser->parse(new Token(Token::T_ATOM, '2r1111', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(15, $node->getValue());
    }

    public function test_parse_octal_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 5);
        $node = $parser->parse(new Token(Token::T_ATOM, '8r777', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(511, $node->getValue());
    }

    public function test_parse_hexadecimal_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 5);
        $node = $parser->parse(new Token(Token::T_ATOM, '16rFF', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(255, $node->getValue());
    }

    public function test_parse_base_36_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 4);
        $node = $parser->parse(new Token(Token::T_ATOM, '36rZ', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(35, $node->getValue());
    }

    public function test_parse_base_36_double_digit_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 5);
        $node = $parser->parse(new Token(Token::T_ATOM, '36rZZ', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(1295, $node->getValue());
    }

    public function test_parse_radix_number_past_php_int_max_is_a_bigint(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 17);

        $node = $parser->parse(new Token(Token::T_ATOM, '36rZZZZZZZZZZZZZZ', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertInstanceOf(BigInt::class, $node->getValue());
        self::assertSame('6140942214464815497215', (string) $node->getValue());
    }

    public function test_parse_hexadecimal_past_php_int_max_is_a_bigint(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 18);

        $node = $parser->parse(new Token(Token::T_ATOM, '0xFFFFFFFFFFFFFFFF', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertInstanceOf(BigInt::class, $node->getValue());
        self::assertSame('18446744073709551615', (string) $node->getValue());
    }

    public function test_parse_radix_number_is_case_insensitive(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 5);

        $lower = $parser->parse(new Token(Token::T_ATOM, '16rff', $start, $end));
        $upper = $parser->parse(new Token(Token::T_ATOM, '16rFF', $start, $end));

        self::assertInstanceOf(NumberNode::class, $lower);
        self::assertInstanceOf(NumberNode::class, $upper);
        self::assertSame(255, $lower->getValue());
        self::assertSame(255, $upper->getValue());
    }

    public function test_parse_uppercase_radix_marker(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 6);
        $node = $parser->parse(new Token(Token::T_ATOM, '2R1111', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(15, $node->getValue());
    }

    public function test_parse_negative_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 7);
        $node = $parser->parse(new Token(Token::T_ATOM, '-2r1111', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(-15, $node->getValue());
    }

    public function test_parse_positive_signed_radix_number(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 7);
        $node = $parser->parse(new Token(Token::T_ATOM, '+2r1111', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(15, $node->getValue());
    }

    public function test_parse_radix_number_with_underscores(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 11);
        $node = $parser->parse(new Token(Token::T_ATOM, '2r1111_0000', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(240, $node->getValue());
    }

    public function test_parse_radix_number_with_leading_zero(): void
    {
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 6);
        $node = $parser->parse(new Token(Token::T_ATOM, '8r0777', $start, $end));

        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(511, $node->getValue());
    }

    public function test_invalid_digit_for_base_is_rejected(): void
    {
        $this->expectException(NumberParserException::class);
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 3);
        $parser->parse(new Token(Token::T_ATOM, '2r2', $start, $end));
    }

    public function test_base_greater_than_36_is_rejected(): void
    {
        $this->expectException(NumberParserException::class);
        $parser = new AtomParser(new GlobalEnvironment());
        $start = new SourceLocation('string', 0, 0);
        $end = new SourceLocation('string', 0, 4);
        $parser->parse(new Token(Token::T_ATOM, '37r0', $start, $end));
    }
}
