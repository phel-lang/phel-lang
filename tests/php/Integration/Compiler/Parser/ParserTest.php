<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Parser;

use Phel;
use Phel\Compiler\Application\Parser;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Domain\Parser\Exceptions\AbstractParserException;
use Phel\Compiler\Domain\Parser\Exceptions\KeywordParserException;
use Phel\Compiler\Domain\Parser\Exceptions\StringParserException;
use Phel\Compiler\Domain\Parser\Exceptions\UnexpectedParserException;
use Phel\Compiler\Domain\Parser\ExpressionParserFactory;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\BooleanNode;
use Phel\Shared\Parser\Node\CommaNode;
use Phel\Shared\Parser\Node\CommentMacroNode;
use Phel\Shared\Parser\Node\CommentNode;
use Phel\Shared\Parser\Node\KeywordNode;
use Phel\Shared\Parser\Node\ListNode;
use Phel\Shared\Parser\Node\MetaNode;
use Phel\Shared\Parser\Node\NewlineNode;
use Phel\Shared\Parser\Node\NilNode;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\NumberNode;
use Phel\Shared\Parser\Node\QuoteNode;
use Phel\Shared\Parser\Node\ReaderConditionalNode;
use Phel\Shared\Parser\Node\StringNode;
use Phel\Shared\Parser\Node\SymbolNode;
use Phel\Shared\Parser\Node\TaggedLiteralNode;
use Phel\Shared\Parser\Node\Token;
use Phel\Shared\Parser\Node\WhitespaceNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function sprintf;

final class ParserTest extends TestCase
{
    private CompilerFacadeInterface $compilerFacade;

    public static function setUpBeforeClass(): void
    {
        GlobalEnvironmentSingleton::reset();
    }

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Symbol::resetGen();
        $this->compilerFacade = new CompilerFacade();
    }

    public function test_read_number(): void
    {
        self::assertEquals(new NumberNode('1', $this->loc(1, 0), $this->loc(1, 1), 1), $this->parse('1'));
        self::assertEquals(new NumberNode('10', $this->loc(1, 0), $this->loc(1, 2), 10), $this->parse('10'));
        self::assertEquals(new NumberNode('100', $this->loc(1, 0), $this->loc(1, 3), 100), $this->parse('100'));
        self::assertEquals(new NumberNode('10.0', $this->loc(1, 0), $this->loc(1, 4), 10.0), $this->parse('10.0'));
        self::assertEquals(new NumberNode('1.1', $this->loc(1, 0), $this->loc(1, 3), 1.1), $this->parse('1.1'));
        self::assertEquals(new NumberNode('10.11', $this->loc(1, 0), $this->loc(1, 5), 10.11), $this->parse('10.11'));
        self::assertEquals(new NumberNode('0x539', $this->loc(1, 0), $this->loc(1, 5), 1337), $this->parse('0x539'));
        self::assertEquals(new NumberNode('0x5_3_9', $this->loc(1, 0), $this->loc(1, 7), 1337), $this->parse('0x5_3_9'));
        self::assertEquals(new NumberNode('02471', $this->loc(1, 0), $this->loc(1, 5), 1337), $this->parse('02471'));
        self::assertEquals(new NumberNode('024_71', $this->loc(1, 0), $this->loc(1, 6), 1337), $this->parse('024_71'));
        self::assertEquals(new NumberNode('0b10100111001', $this->loc(1, 0), $this->loc(1, 13), 1337), $this->parse('0b10100111001'));
        self::assertEquals(new NumberNode('0b0101_0011_1001', $this->loc(1, 0), $this->loc(1, 16), 1337), $this->parse('0b0101_0011_1001'));
        self::assertEquals(new NumberNode('1337e0', $this->loc(1, 0), $this->loc(1, 6), 1337), $this->parse('1337e0'));
        self::assertEquals(new NumberNode('-1337', $this->loc(1, 0), $this->loc(1, 5), -1337), $this->parse('-1337'));
        self::assertEquals(new NumberNode('-1337.0', $this->loc(1, 0), $this->loc(1, 7), -1337.0), $this->parse('-1337.0'));
        self::assertEquals(new NumberNode('+1337', $this->loc(1, 0), $this->loc(1, 5), 1337), $this->parse('+1337'));
        self::assertEquals(new NumberNode('+1337.0', $this->loc(1, 0), $this->loc(1, 7), 1337), $this->parse('+1337.0'));
        self::assertEquals(new NumberNode('1.2e3', $this->loc(1, 0), $this->loc(1, 5), 1.2e3), $this->parse('1.2e3'));
        self::assertEquals(new NumberNode('7E-10', $this->loc(1, 0), $this->loc(1, 5), 7E-10), $this->parse('7E-10'));
    }

    public function test_read_keyword(): void
    {
        self::assertEquals(
            new KeywordNode(':test', $this->loc(1, 0), $this->loc(1, 5), Keyword::create('test')),
            $this->parse(':test'),
        );
    }

    public function test_read_boolean(): void
    {
        self::assertEquals(
            new BooleanNode('true', $this->loc(1, 0), $this->loc(1, 4), true),
            $this->parse('true'),
        );
        self::assertEquals(
            new BooleanNode('false', $this->loc(1, 0), $this->loc(1, 5), false),
            $this->parse('false'),
        );
    }

    public function test_read_nil(): void
    {
        self::assertEquals(
            new NilNode('nil', $this->loc(1, 0), $this->loc(1, 3), null),
            $this->parse('nil'),
        );
    }

    public function test_read_symbol(): void
    {
        self::assertEquals(
            new SymbolNode('test', $this->loc(1, 0), $this->loc(1, 4), Symbol::create('test')),
            $this->parse('test'),
        );
    }

    public function test_read_list(): void
    {
        self::assertEquals(
            new ListNode(Token::T_OPEN_PARENTHESIS, $this->loc(1, 0), $this->loc(1, 2), []),
            $this->parse('()'),
        );
        self::assertEquals(
            new ListNode(Token::T_OPEN_PARENTHESIS, $this->loc(1, 0), $this->loc(1, 4), [
                new ListNode(Token::T_OPEN_PARENTHESIS, $this->loc(1, 1), $this->loc(1, 3), []),
            ]),
            $this->parse('(())'),
        );

        self::assertEquals(
            new ListNode(Token::T_OPEN_PARENTHESIS, $this->loc(1, 0), $this->loc(1, 3), [
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
            ]),
            $this->parse('(a)'),
        );

        self::assertEquals(
            new ListNode(Token::T_OPEN_PARENTHESIS, $this->loc(1, 0), $this->loc(1, 5), [
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
                new WhitespaceNode(' ', $this->loc(1, 2), $this->loc(1, 3)),
                new SymbolNode('b', $this->loc(1, 3), $this->loc(1, 4), Symbol::create('b')),
            ]),
            $this->parse('(a b)'),
        );
    }

    public function test_rdlist_bracket(): void
    {
        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACKET, $this->loc(1, 0), $this->loc(1, 2), []),
            $this->parse('[]'),
        );
        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACKET, $this->loc(1, 0), $this->loc(1, 4), [
                new ListNode(Token::T_OPEN_BRACKET, $this->loc(1, 1), $this->loc(1, 3), []),
            ]),
            $this->parse('[[]]'),
        );

        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACKET, $this->loc(1, 0), $this->loc(1, 3), [
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
            ]),
            $this->parse('[a]'),
        );

        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACKET, $this->loc(1, 0), $this->loc(1, 5), [
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
                new WhitespaceNode(' ', $this->loc(1, 2), $this->loc(1, 3)),
                new SymbolNode('b', $this->loc(1, 3), $this->loc(1, 4), Symbol::create('b')),
            ]),
            $this->parse('[a b]'),
        );
    }

    public function test_quote(): void
    {
        self::assertEquals(
            new QuoteNode(
                Token::T_QUOTE,
                $this->loc(1, 0),
                $this->loc(1, 2),
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
                "'",
            ),
            $this->parse("'a"),
        );
    }

    public function test_deref(): void
    {
        self::assertEquals(
            new QuoteNode(
                Token::T_DEREF,
                $this->loc(1, 0),
                $this->loc(1, 2),
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
                '@',
            ),
            $this->parse('@a'),
        );
    }

    public function test_unquote(): void
    {
        self::assertEquals(
            new CommaNode(',', $this->loc(1, 0), $this->loc(1, 1)),
            $this->parse(',a'),
        );
    }

    public function test_tilde_outside_quasiquote_is_a_quote_node(): void
    {
        $node = $this->parse('~a');

        self::assertInstanceOf(QuoteNode::class, $node);
        self::assertSame(Token::T_UNQUOTE, $node->getTokenType());
        self::assertSame('~a', $node->getCode());
    }

    public function test_tilde_splice_outside_quasiquote_is_a_quote_node(): void
    {
        $node = $this->parse('~@a');

        self::assertInstanceOf(QuoteNode::class, $node);
        self::assertSame(Token::T_UNQUOTE_SPLICING, $node->getTokenType());
        self::assertSame('~@a', $node->getCode());
    }

    public function test_var_quote(): void
    {
        self::assertEquals(
            new QuoteNode(
                Token::T_VAR_QUOTE,
                $this->loc(1, 0),
                $this->loc(1, 5),
                new SymbolNode('bar', $this->loc(1, 2), $this->loc(1, 5), Symbol::create('bar')),
                "#'",
            ),
            $this->parse("#'bar"),
        );
    }

    public function test_comma_is_trivia(): void
    {
        // `,@` was unquote-splicing; the comma is now plain trivia and the `@`
        // is a deref, so only the comma is consumed here.
        self::assertEquals(
            new CommaNode(',', $this->loc(1, 0), $this->loc(1, 1)),
            $this->parse(',@a'),
        );
    }

    public function test_quasiquote1(): void
    {
        self::assertEquals(
            new QuoteNode(
                Token::T_QUASIQUOTE,
                $this->loc(1, 0),
                $this->loc(1, 8),
                new SymbolNode('unquote', $this->loc(1, 1), $this->loc(1, 8), Symbol::create('unquote')),
                '`',
            ),
            $this->parse(sprintf('`%s', Symbol::NAME_UNQUOTE)),
        );
    }

    public function test_quasiquote2(): void
    {
        self::assertEquals(
            new QuoteNode(
                Token::T_QUASIQUOTE,
                $this->loc(1, 0),
                $this->loc(1, 2),
                new SymbolNode('a', $this->loc(1, 1), $this->loc(1, 2), Symbol::create('a')),
                '`',
            ),
            $this->parse('`a'),
        );
    }

    public function test_read_string(): void
    {
        self::assertEquals(
            new StringNode('"abc"', $this->loc(1, 0), $this->loc(1, 5), 'abc'),
            $this->parse('"abc"'),
        );

        self::assertEquals(
            new StringNode('"ab\"c"', $this->loc(1, 0), $this->loc(1, 7), 'ab"c'),
            $this->parse('"ab\"c"'),
        );

        self::assertEquals(
            new StringNode('"\\\\\r\n\t\f\v\e\$"', $this->loc(1, 0), $this->loc(1, 18), "\\\r\n\t\f\v\e\$"),
            $this->parse('"\\\\\r\n\t\f\v\e\$"'),
        );

        self::assertEquals(
            new StringNode('"read $abc sign"', $this->loc(1, 0), $this->loc(1, 16), 'read $abc sign'),
            $this->parse('"read $abc sign"'),
        );

        self::assertEquals(
            new StringNode('"\x41"', $this->loc(1, 0), $this->loc(1, 6), "\x41"),
            $this->parse('"\x41"'),
        );

        self::assertEquals(
            new StringNode('"\u{65}"', $this->loc(1, 0), $this->loc(1, 8), "\u{65}"),
            $this->parse('"\u{65}"'),
        );

        self::assertEquals(
            new StringNode('"\u{129}"', $this->loc(1, 0), $this->loc(1, 9), "\u{129}"),
            $this->parse('"\u{129}"'),
        );

        self::assertEquals(
            new StringNode('"\u{1000}"', $this->loc(1, 0), $this->loc(1, 10), "\u{1000}"),
            $this->parse('"\u{1000}"'),
        );

        self::assertEquals(
            new StringNode('"\u{10000}"', $this->loc(1, 0), $this->loc(1, 11), "\u{10000}"),
            $this->parse('"\u{10000}"'),
        );

        self::assertEquals(
            new StringNode('"\u2007"', $this->loc(1, 0), $this->loc(1, 8), "\u{2007}"),
            $this->parse('"\u2007"'),
        );

        self::assertEquals(
            new StringNode('"\77"', $this->loc(1, 0), $this->loc(1, 5), "\77"),
            $this->parse('"\77"'),
        );
    }

    public function test_read_empty_map(): void
    {
        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACE, $this->loc(1, 0), $this->loc(1, 2), []),
            $this->parse('{}'),
        );
    }

    public function test_read_map1(): void
    {
        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACE, $this->loc(1, 0), $this->loc(1, 6), [
                new KeywordNode(':a', $this->loc(1, 1), $this->loc(1, 3), Keyword::create('a')),
                new WhitespaceNode(' ', $this->loc(1, 3), $this->loc(1, 4)),
                new NumberNode('1', $this->loc(1, 4), $this->loc(1, 5), 1),
            ]),
            $this->parse('{:a 1}'),
        );
    }

    public function test_read_map2(): void
    {
        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACE, $this->loc(1, 0), $this->loc(1, 11), [
                new KeywordNode(':a', $this->loc(1, 1), $this->loc(1, 3), Keyword::create('a')),
                new WhitespaceNode(' ', $this->loc(1, 3), $this->loc(1, 4)),
                new NumberNode('1', $this->loc(1, 4), $this->loc(1, 5), 1),
                new WhitespaceNode(' ', $this->loc(1, 5), $this->loc(1, 6)),
                new KeywordNode(':b', $this->loc(1, 6), $this->loc(1, 8), Keyword::create('b')),
                new WhitespaceNode(' ', $this->loc(1, 8), $this->loc(1, 9)),
                new NumberNode('2', $this->loc(1, 9), $this->loc(1, 10), 2),
            ]),
            $this->parse('{:a 1 :b 2}'),
        );
    }

    public function test_read_empty_set(): void
    {
        self::assertEquals(
            new ListNode(Token::T_HASH_OPEN_BRACE, $this->loc(1, 0), $this->loc(1, 3), []),
            $this->parse('#{}'),
        );
    }

    public function test_read_set(): void
    {
        self::assertEquals(
            new ListNode(Token::T_HASH_OPEN_BRACE, $this->loc(1, 0), $this->loc(1, 6), [
                new NumberNode('1', $this->loc(1, 2), $this->loc(1, 3), 1),
                new WhitespaceNode(' ', $this->loc(1, 3), $this->loc(1, 4)),
                new NumberNode('2', $this->loc(1, 4), $this->loc(1, 5), 2),
            ]),
            $this->parse('#{1 2}'),
        );
    }

    public function test_read_namespaced_map(): void
    {
        $node = $this->parse('#:foo{:a 1}');

        self::assertEquals(
            new ListNode(Token::T_OPEN_BRACE, $this->loc(1, 0), $this->loc(1, 11), [
                new KeywordNode(':a', $this->loc(1, 6), $this->loc(1, 8), Keyword::create('a')),
                new WhitespaceNode(' ', $this->loc(1, 8), $this->loc(1, 9)),
                new NumberNode('1', $this->loc(1, 9), $this->loc(1, 10), 1),
            ], 'foo'),
            $node,
        );
        self::assertSame('#:foo{:a 1}', $node->getCode());
    }

    public function test_meta_keyword(): void
    {
        self::assertEquals(
            new MetaNode(
                new KeywordNode(':test', $this->loc(1, 1), $this->loc(1, 6), Keyword::create('test')),
                $this->loc(1, 0),
                $this->loc(1, 11),
                [
                    new WhitespaceNode(' ', $this->loc(1, 6), $this->loc(1, 7)),
                    new SymbolNode('test', $this->loc(1, 7), $this->loc(1, 11), Symbol::create('test')),
                ],
            ),
            $this->parse('^:test test'),
        );
    }

    public function test_meta_string(): void
    {
        self::assertEquals(
            new MetaNode(
                new StringNode('"test"', $this->loc(1, 1), $this->loc(1, 7), 'test'),
                $this->loc(1, 0),
                $this->loc(1, 12),
                [
                    new WhitespaceNode(' ', $this->loc(1, 7), $this->loc(1, 8)),
                    new SymbolNode('test', $this->loc(1, 8), $this->loc(1, 12), Symbol::create('test')),
                ],
            ),
            $this->parse('^"test" test'),
        );
    }

    public function test_meta_symbol(): void
    {
        self::assertEquals(
            new MetaNode(
                new SymbolNode('String', $this->loc(1, 1), $this->loc(1, 7), Symbol::create('String')),
                $this->loc(1, 0),
                $this->loc(1, 12),
                [
                    new WhitespaceNode(' ', $this->loc(1, 7), $this->loc(1, 8)),
                    new SymbolNode('test', $this->loc(1, 8), $this->loc(1, 12), Symbol::create('test')),
                ],
            ),
            $this->parse('^String test'),
        );
    }

    public function test_meta_map(): void
    {
        self::assertEquals(
            new MetaNode(
                new ListNode(Token::T_OPEN_BRACE, $this->loc(1, 1), $this->loc(1, 12), [
                    new KeywordNode(':a', $this->loc(1, 2), $this->loc(1, 4), Keyword::create('a')),
                    new WhitespaceNode(' ', $this->loc(1, 4), $this->loc(1, 5)),
                    new NumberNode('1', $this->loc(1, 5), $this->loc(1, 6), 1),
                    new WhitespaceNode(' ', $this->loc(1, 6), $this->loc(1, 7)),
                    new KeywordNode(':b', $this->loc(1, 7), $this->loc(1, 9), Keyword::create('b')),
                    new WhitespaceNode(' ', $this->loc(1, 9), $this->loc(1, 10)),
                    new NumberNode('2', $this->loc(1, 10), $this->loc(1, 11), 2),
                ]),
                $this->loc(1, 0),
                $this->loc(1, 17),
                [
                    new WhitespaceNode(' ', $this->loc(1, 12), $this->loc(1, 13)),
                    new SymbolNode('test', $this->loc(1, 13), $this->loc(1, 17), Symbol::create('test')),
                ],
            ),
            $this->parse('^{:a 1 :b 2} test'),
        );
    }

    public function test_concat_meta(): void
    {
        self::assertEquals(
            new MetaNode(
                new KeywordNode(':a', $this->loc(1, 1), $this->loc(1, 3), Keyword::create('a')),
                $this->loc(1, 0),
                $this->loc(1, 12),
                [
                    new WhitespaceNode(' ', $this->loc(1, 3), $this->loc(1, 4)),
                    new MetaNode(
                        new KeywordNode(':b', $this->loc(1, 5), $this->loc(1, 7), Keyword::create('b')),
                        $this->loc(1, 4),
                        $this->loc(1, 12),
                        [
                            new WhitespaceNode(' ', $this->loc(1, 7), $this->loc(1, 8)),
                            new SymbolNode('test', $this->loc(1, 8), $this->loc(1, 12), Symbol::create('test')),
                        ],
                    ),
                ],
            ),
            $this->parse('^:a ^:b test'),
        );
    }

    public function test_regex_literal(): void
    {
        self::assertEquals(
            new StringNode('#"\d+"', $this->loc(1, 0), $this->loc(1, 6), '/\d+/u'),
            $this->parse('#"\d+"'),
        );
    }

    public function test_read_short_fn_zero_args(): void
    {
        self::assertEquals(
            new ListNode(Token::T_HASH_FN, $this->loc(1, 0), $this->loc(1, 6), [
                new SymbolNode('add', $this->loc(1, 2), $this->loc(1, 5), Symbol::create('add')),
            ]),
            $this->parse('#(add)'),
        );
    }

    public function test_read_short_fn_one_arg(): void
    {
        self::assertEquals(
            new ListNode(Token::T_HASH_FN, $this->loc(1, 0), $this->loc(1, 8), [
                new SymbolNode('add', $this->loc(1, 2), $this->loc(1, 5), Symbol::create('add')),
                new WhitespaceNode(' ', $this->loc(1, 5), $this->loc(1, 6)),
                new SymbolNode('%', $this->loc(1, 6), $this->loc(1, 7), Symbol::create('%')),
            ]),
            $this->parse('#(add %)'),
        );
    }

    public function test_read_unbalanced_closed_paren(): void
    {
        $this->expectException(AbstractParserException::class);
        $this->expectExceptionMessage("Unexpected ')': there is no open form to close.");
        $this->parse(')');
    }

    public function test_read_unbalanced_open_paren(): void
    {
        $this->expectException(AbstractParserException::class);
        $this->expectExceptionMessage("Unterminated list starting at line 1. Did you forget a closing ')'?");
        $this->parse('(');
    }

    public function test_read_unbalanced_open_brace(): void
    {
        $this->expectException(AbstractParserException::class);
        $this->expectExceptionMessage("Unterminated map starting at line 1. Did you forget a closing '}'?");
        $this->parse('{');
    }

    public function test_eof(): void
    {
        $tokenStream = $this->compilerFacade->lexString('');

        self::assertNull($this->compilerFacade->parseNext($tokenStream));
    }

    public function test_invalid_generator(): void
    {
        $tokenStream = $this->compilerFacade->lexString('');

        $tokenStream->next();
        self::assertNull($this->compilerFacade->parseNext($tokenStream));
    }

    public function test_read_semicolon_comment(): void
    {
        self::assertEquals(
            new CommentNode('; Test', $this->loc(1, 0), $this->loc(1, 6)),
            $this->parse('; Test'),
        );
    }

    public function test_read_comment_macro(): void
    {
        self::assertEquals(
            new CommentMacroNode(
                new SymbolNode('a', $this->loc(1, 2), $this->loc(1, 3), Symbol::create('a')),
                $this->loc(1, 0),
            ),
            $this->parse('#_a'),
        );
    }

    #[TestWith(['#_ a'])]
    #[TestWith(['#_ #_ a b'])]
    #[TestWith(["#_ ; note\n  (a)"])]
    #[TestWith(['#_, a'])]
    public function test_a_comment_macro_keeps_its_text(string $code): void
    {
        self::assertSame($code, $this->parse($code)->getCode());
    }

    public function test_read_whitespace_only(): void
    {
        self::assertEquals(
            new WhitespaceNode(" \t", $this->loc(1, 0), $this->loc(1, 2)),
            $this->parse(" \t"),
        );
    }

    public function test_read_newline(): void
    {
        self::assertEquals(
            new NewlineNode("\n", $this->loc(1, 0), $this->loc(2, 0)),
            $this->parse("\n"),
        );
    }

    public function test_reader_conditional_returns_phel_branch(): void
    {
        self::assertEquals(
            new NumberNode('42', $this->loc(1, 9), $this->loc(1, 11), 42),
            $this->selected($this->parse('#?(:phel 42 :clj 99)')),
        );
    }

    public function test_reader_conditional_returns_default_branch(): void
    {
        self::assertEquals(
            new NumberNode('0', $this->loc(1, 20), $this->loc(1, 21), 0),
            $this->selected($this->parse('#?(:clj 99 :default 0)')),
        );
    }

    public function test_reader_conditional_no_matching_branch_returns_comment(): void
    {
        $node = $this->selected($this->parse('#?(:clj 99)'));
        self::assertInstanceOf(CommentNode::class, $node);
    }

    public function test_reader_conditional_phel_takes_priority_over_default(): void
    {
        self::assertEquals(
            new NumberNode('42', $this->loc(1, 20), $this->loc(1, 22), 42),
            $this->selected($this->parse('#?(:default 0 :phel 42)')),
        );
    }

    public function test_reader_conditional_duplicate_phel_uses_last(): void
    {
        self::assertEquals(
            new NumberNode('2', $this->loc(1, 17), $this->loc(1, 18), 2),
            $this->selected($this->parse('#?(:phel 1 :phel 2)')),
        );
    }

    public function test_reader_conditional_odd_forms_dangling_keyword(): void
    {
        $this->expectException(UnexpectedParserException::class);
        $this->expectExceptionMessage('Reader conditional requires an even number of forms');

        $this->parse('#?(:phel 42 :default)');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformed_reader_conditionals(): iterable
    {
        foreach (['#?(:phel)', '#?(:clj)', '#?@(:phel)', '#?(:clj #?(:phel))'] as $source) {
            yield $source => [$source, 'Reader conditional requires an even number of forms'];
        }

        foreach (['#?(1 2)', '#?@("phel" [1])', '#?(:phel 1 2 3)', '#?(:clj #?(1 2))'] as $source) {
            yield $source => [$source, 'Reader conditional feature must be a keyword'];
        }
    }

    #[DataProvider('malformed_reader_conditionals')]
    public function test_malformed_reader_conditional_has_a_located_parser_error(string $source, string $message): void
    {
        try {
            $this->parse($source);
            self::fail('Expected a parser error');
        } catch (UnexpectedParserException $unexpectedParserException) {
            self::assertSame($message, $unexpectedParserException->getMessage());
            $location = $unexpectedParserException->getStartLocation();
            self::assertNotNull($location);
            self::assertSame('string', $location->getFile());
            self::assertSame(1, $location->getLine());
        }
    }

    public function test_reader_conditional_trailing_newline_before_close_paren(): void
    {
        $node = $this->selected($this->parse("#?(:phel nil\n          :default identity\n         )"));
        self::assertInstanceOf(NilNode::class, $node);
    }

    public function test_reader_conditional_trailing_whitespace_before_close_paren(): void
    {
        self::assertEquals(
            new NumberNode('42', $this->loc(1, 9), $this->loc(1, 11), 42),
            $this->selected($this->parse('#?(:phel 42 :default 0   )')),
        );
    }

    public function test_reader_conditional_splicing_trailing_newline_before_close_paren(): void
    {
        $source = "[1 #?@(:phel [2 3]\n      ) 4]";
        $node = $this->parse($source);
        self::assertSame($source, $node->getCode());
        self::assertSame([1, 2, 3, 4], $this->compilerFacade->read($node)->getAst()->toArray());
    }

    public function test_reader_conditional_nested(): void
    {
        self::assertEquals(
            new NumberNode('1', $this->loc(1, 18), $this->loc(1, 19), 1),
            $this->selected($this->parse('#?(:phel #?(:phel 1 :default 2))')),
        );
    }

    public function test_reader_conditional_inside_list(): void
    {
        $tokenStream = $this->compilerFacade->lexString('(+ #?(:phel 1 :clj 2) 3)');
        $node = $this->compilerFacade->parseNext($tokenStream);

        self::assertInstanceOf(ListNode::class, $node);

        $nonTrivia = array_values(array_filter(
            $node->getChildren(),
            static fn(NodeInterface $n): bool => !$n instanceof WhitespaceNode && !$n instanceof NewlineNode,
        ));

        self::assertCount(3, $nonTrivia);
        self::assertInstanceOf(SymbolNode::class, $nonTrivia[0]);
        self::assertInstanceOf(ReaderConditionalNode::class, $nonTrivia[1]);
        self::assertSame(1, $nonTrivia[1]->getSelected()->getValue());
        self::assertInstanceOf(NumberNode::class, $nonTrivia[2]);
        self::assertSame(3, $nonTrivia[2]->getValue());
    }

    public function test_reader_conditional_splicing_inside_vector(): void
    {
        $source = '[1 #?@(:phel [2 3]) 4]';
        $node = $this->parse($source);
        self::assertSame($source, $node->getCode());
        self::assertSame([1, 2, 3, 4], $this->compilerFacade->read($node)->getAst()->toArray());
    }

    public function test_reader_conditional_splicing_default_branch(): void
    {
        $source = '[1 #?@(:clj [8 9] :default [2 3]) 4]';
        $node = $this->parse($source);
        self::assertSame($source, $node->getCode());
        self::assertSame([1, 2, 3, 4], $this->compilerFacade->read($node)->getAst()->toArray());
    }

    public function test_reader_conditional_splicing_no_match_drops_silently(): void
    {
        $source = '[1 #?@(:clj [8 9]) 4]';
        $node = $this->parse($source);
        self::assertSame($source, $node->getCode());
        self::assertSame([1, 4], $this->compilerFacade->read($node)->getAst()->toArray());
    }

    public function test_reader_conditional_splicing_at_top_level_throws(): void
    {
        $this->expectException(UnexpectedParserException::class);
        $this->expectExceptionMessage('not allowed at the top level');

        $this->parse('#?@(:phel [1 2])');
    }

    public function test_invalid_keyword_keeps_the_sub_parser_failure_as_previous(): void
    {
        try {
            $this->parse(':');
            self::fail('Expected an UnexpectedParserException');
        } catch (UnexpectedParserException $unexpectedParserException) {
            self::assertStringContainsString('not a valid keyword', $unexpectedParserException->getMessage());
            // The located parser error is what the user sees; the sub-parser
            // exception that produced the message stays reachable.
            self::assertInstanceOf(
                KeywordParserException::class,
                $unexpectedParserException->getPrevious(),
            );
        }
    }

    public function test_invalid_string_escape_keeps_the_sub_parser_failure_as_previous(): void
    {
        try {
            $this->parse('"\u{FFFFFFF}"');
            self::fail('Expected an UnexpectedParserException');
        } catch (UnexpectedParserException $unexpectedParserException) {
            self::assertStringContainsString('Codepoint too large', $unexpectedParserException->getMessage());
            self::assertInstanceOf(
                StringParserException::class,
                $unexpectedParserException->getPrevious(),
            );
        }
    }

    public function test_symbolic_number_inf(): void
    {
        /** @var NumberNode $node */
        $node = $this->parse('##Inf');
        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(INF, $node->getValue());
        self::assertSame('##Inf', $node->getCode());
    }

    public function test_symbolic_number_negative_inf(): void
    {
        /** @var NumberNode $node */
        $node = $this->parse('##-Inf');
        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(-INF, $node->getValue());
        self::assertSame('##-Inf', $node->getCode());
    }

    public function test_symbolic_number_nan(): void
    {
        /** @var NumberNode $node */
        $node = $this->parse('##NaN');
        self::assertInstanceOf(NumberNode::class, $node);
        self::assertNan($node->getValue());
        self::assertSame('##NaN', $node->getCode());
    }

    public function test_tagged_literal_wraps_next_form(): void
    {
        /** @var TaggedLiteralNode $node */
        $node = $this->parse('#cpp (foo bar)');
        self::assertInstanceOf(TaggedLiteralNode::class, $node);
        self::assertSame('cpp', $node->getTag());
        self::assertInstanceOf(ListNode::class, $node->getForm());
    }

    public function test_tagged_literal_retains_comments_without_changing_its_form(): void
    {
        $source = "#custom ; preserve this\n  1";
        $node = $this->parse($source);

        self::assertInstanceOf(TaggedLiteralNode::class, $node);
        self::assertSame($source, $node->getCode());
        self::assertSame('custom', $node->getTag());
        self::assertInstanceOf(NumberNode::class, $node->getForm());
        self::assertSame(1, $node->getForm()->getValue());
    }

    public function test_tagged_literal_with_atom_form(): void
    {
        /** @var TaggedLiteralNode $node */
        $node = $this->parse('#uuid "abc-123"');
        self::assertInstanceOf(TaggedLiteralNode::class, $node);
        self::assertSame('uuid', $node->getTag());
        self::assertInstanceOf(StringNode::class, $node->getForm());
    }

    public function test_tagged_literal_inside_unselected_reader_conditional_parses_cleanly(): void
    {
        $node = $this->selected($this->parse('#?(:phel 42 :jank (#cpp (foo bar)))'));
        self::assertInstanceOf(NumberNode::class, $node);
        self::assertSame(42, $node->getValue());
    }

    public function test_tagged_literal_in_selected_branch_reaches_parser(): void
    {
        /** @var TaggedLiteralNode $node */
        $node = $this->selected($this->parse('#?(:phel (#cpp 1) :default 0)'));
        self::assertInstanceOf(ListNode::class, $node);
    }

    public function test_repeated_parse_through_same_parser_is_identical(): void
    {
        // The sub-parsers are now reused across nodes (memoised on the
        // factory / built once in the Parser constructor). They must carry
        // no per-call state: parsing the same source twice through ONE
        // Parser instance must yield byte-identical trees, exercising every
        // memoised sub-parser (atom, string, char, regex, list, quote,
        // meta, reader-conditional).
        $source = <<<'PHEL'
            (a :b 1) [\x "s" #"re"] {:k 'v} #{1} `(~x ~@xs) ^:m s #?(:phel 1) [#?@(:phel [2])]
            PHEL;

        $parser = new Parser(new ExpressionParserFactory(), GlobalEnvironmentSingleton::getInstance());

        $first = $parser->parseAll($this->compilerFacade->lexString($source));
        $second = $parser->parseAll($this->compilerFacade->lexString($source));

        self::assertEquals($first, $second);
        self::assertNotSame([], $first->getChildren());
    }

    private function parse(string $string): NodeInterface
    {
        $tokenStream = $this->compilerFacade->lexString($string);

        return $this->compilerFacade->parseNext($tokenStream);
    }

    private function loc(int $line, int $column): SourceLocation
    {
        return new SourceLocation('string', $line, $column);
    }

    private function selected(NodeInterface $node): NodeInterface
    {
        while ($node instanceof ReaderConditionalNode) {
            $node = $node->getSelected();
        }

        return $node;
    }

}
