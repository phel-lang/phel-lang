<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Lexer;

use Iterator;
use Phel\Compiler\CompilerFactory;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Parser\Node\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_values;
use function strlen;

final class LexerTest extends TestCase
{
    private CompilerFactory $compilerFactory;

    protected function setUp(): void
    {
        $this->compilerFactory = new CompilerFactory();
    }

    public function test_whitespace_with_newline(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_WHITESPACE, " \t", new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_NEWLINE, "\r\n", new SourceLocation('string', 1, 2), new SourceLocation('string', 2, 0)),
                new Token(Token::T_WHITESPACE, '  ', new SourceLocation('string', 2, 0), new SourceLocation('string', 2, 2)),
                new Token(Token::T_NEWLINE, "\n", new SourceLocation('string', 2, 2), new SourceLocation('string', 3, 0)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 3, 0), new SourceLocation('string', 3, 0)),
            ],
            $this->lex(" \t\r\n  \n"),
        );
    }

    public function test_multibyte_atom_columns_are_counted_in_code_points(): void
    {
        // `café` is 4 code points but 5 bytes (é = 2 bytes). Columns must
        // advance by code points so the following tokens line up with what a
        // user sees, not with the byte offset.
        self::assertEquals(
            [
                new Token(Token::T_ATOM, 'café', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 4)),
                new Token(Token::T_WHITESPACE, ' ', new SourceLocation('string', 1, 4), new SourceLocation('string', 1, 5)),
                new Token(Token::T_ATOM, 'x', new SourceLocation('string', 1, 5), new SourceLocation('string', 1, 6)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 6), new SourceLocation('string', 1, 6)),
            ],
            $this->lex('café x'),
        );
    }

    public function test_multibyte_after_newline_in_token_is_counted_in_code_points(): void
    {
        // A string literal spanning a newline whose trailing segment contains
        // a multibyte char: the end column counts the trailing code points
        // (`é"` = 2), not its 3 bytes.
        self::assertEquals(
            [
                new Token(Token::T_STRING, "\"a\né\"", new SourceLocation('string', 1, 0), new SourceLocation('string', 2, 2)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 2, 2), new SourceLocation('string', 2, 2)),
            ],
            $this->lex("\"a\né\""),
        );
    }

    public function test_read_semicolon_comment_without_text(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_COMMENT, ';', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 1)),
            ],
            $this->lex(';'),
        );
    }

    #[DataProvider('shebangLineEndings')]
    public function test_shebang_is_a_comment_without_consuming_the_line_ending(string $newline): void
    {
        $shebang = '#!/usr/bin/env phel';
        $length = strlen($shebang);
        $expected = [new Token(Token::T_COMMENT, $shebang, new SourceLocation('string', 1, 0), new SourceLocation('string', 1, $length))];
        $source = $shebang;
        if ($newline === '') {
            $expected[] = new Token(Token::T_EOF, '', new SourceLocation('string', 1, $length), new SourceLocation('string', 1, $length));
        } else {
            $source .= $newline . '42';
            $expected[] = new Token(Token::T_NEWLINE, $newline, new SourceLocation('string', 1, $length), new SourceLocation('string', 2, 0));
            $expected[] = new Token(Token::T_ATOM, '42', new SourceLocation('string', 2, 0), new SourceLocation('string', 2, 2));
            $expected[] = new Token(Token::T_EOF, '', new SourceLocation('string', 2, 2), new SourceLocation('string', 2, 2));
        }

        self::assertEquals($expected, $this->lex($source));
    }

    public static function shebangLineEndings(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CRLF' => ["\r\n"];
        yield 'no final newline' => [''];
    }

    public function test_shebang_text_inside_a_string_remains_a_string(): void
    {
        $source = '"#!/usr/bin/env phel"';
        $tokens = $this->lex($source);

        self::assertSame(Token::T_STRING, $tokens[0]->getType());
        self::assertSame($source, $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_read_semicolon_comment_without_new_line(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_COMMENT, '; Mein Kommentar', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 16)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 16), new SourceLocation('string', 1, 16)),
            ],
            $this->lex('; Mein Kommentar'),
        );
    }

    public function test_read_semicolon_comment_with_new_line(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_COMMENT, "; Mein Kommentar\n", new SourceLocation('string', 1, 0), new SourceLocation('string', 2, 0)),
                new Token(Token::T_COMMENT, '; Mein andere Kommentar', new SourceLocation('string', 2, 0), new SourceLocation('string', 2, 23)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 2, 23), new SourceLocation('string', 2, 23)),
            ],
            $this->lex("; Mein Kommentar\n; Mein andere Kommentar"),
        );
    }

    public function test_a_lone_carriage_return_is_a_newline(): void
    {
        self::assertSame(
            [[Token::T_ATOM, '1'], [Token::T_NEWLINE, "\r"], [Token::T_ATOM, '2'], [Token::T_EOF, '']],
            $this->typesAndCodes("1\r2"),
        );
    }

    public function test_a_lone_carriage_return_starts_a_new_line(): void
    {
        $tokens = array_values($this->lex("1\r;c\r2"));

        self::assertEquals(new SourceLocation('string', 2, 0), $tokens[2]->getStartLocation());
        self::assertEquals(new SourceLocation('string', 3, 0), $tokens[3]->getStartLocation());
    }

    public function test_a_lone_carriage_return_ends_a_comment(): void
    {
        self::assertSame(
            [[Token::T_COMMENT, ";foo\r"], [Token::T_ATOM, '3'], [Token::T_NEWLINE, "\n"], [Token::T_ATOM, '5'], [Token::T_EOF, '']],
            $this->typesAndCodes(";foo\r3\n5"),
        );
    }

    public function test_a_semicolon_ends_an_atom(): void
    {
        self::assertSame(
            [[Token::T_ATOM, '1'], [Token::T_COMMENT, ";:b 2\n"], [Token::T_ATOM, ':c'], [Token::T_EOF, '']],
            $this->typesAndCodes("1;:b 2\n:c"),
        );
    }

    public function test_read_comment_macro(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_COMMENT_MACRO, '#_', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_ATOM, 'a', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 3)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 3), new SourceLocation('string', 1, 3)),
            ],
            $this->lex('#_a'),
        );
    }

    public function test_read_single_syntax_char(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_OPEN_PARENTHESIS, '(', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 1)),
            ],
            $this->lex('('),
        );
    }

    public function test_read_empty_list(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_OPEN_PARENTHESIS, '(', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_CLOSE_PARENTHESIS, ')', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 2)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 2)),
            ],
            $this->lex('()'),
        );
    }

    public function test_read_set_literal(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_HASH_OPEN_BRACE, '#{', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_ATOM, '1', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 3)),
                new Token(Token::T_CLOSE_BRACE, '}', new SourceLocation('string', 1, 3), new SourceLocation('string', 1, 4)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 4), new SourceLocation('string', 1, 4)),
            ],
            $this->lex('#{1}'),
        );
    }

    public function test_read_word(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_ATOM, 'true', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 4)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 4), new SourceLocation('string', 1, 4)),
            ],
            $this->lex('true'),
        );
    }

    #[DataProvider('interiorHashSymbols')]
    public function test_symbol_with_interior_hash_is_one_atom(string $symbol): void
    {
        $end = strlen($symbol);
        self::assertEquals([
            new Token(Token::T_ATOM, $symbol, new SourceLocation('string', 1, 0), new SourceLocation('string', 1, $end)),
            new Token(Token::T_EOF, '', new SourceLocation('string', 1, $end), new SourceLocation('string', 1, $end)),
        ], $this->lex($symbol));
    }

    public static function interiorHashSymbols(): iterable
    {
        yield 'one' => ['foo#bar'];
        yield 'repeated' => ['foo##bar#baz'];
        yield 'qualified' => ['my.ns/foo#bar'];
        yield 'trailing' => ['foo#'];
    }

    public function test_read_number(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_ATOM, '1', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 1)),
            ],
            $this->lex('1'),
        );
    }

    public function test_read_empty_string(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_STRING, '""', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 2)),
            ],
            $this->lex('""'),
        );
    }

    public function test_read_string(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_STRING, '"test"', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 6)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 6), new SourceLocation('string', 1, 6)),
            ],
            $this->lex('"test"'),
        );
    }

    public function test_read_escaped_string(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_STRING, '"te\\"st"', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 8)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 8), new SourceLocation('string', 1, 8)),
            ],
            $this->lex('"te\\"st"'),
        );
    }

    public function test_read_vector(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_OPEN_BRACKET, '[', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_ATOM, 'true', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 5)),
                new Token(Token::T_WHITESPACE, ' ', new SourceLocation('string', 1, 5), new SourceLocation('string', 1, 6)),
                new Token(Token::T_ATOM, 'false', new SourceLocation('string', 1, 6), new SourceLocation('string', 1, 11)),
                new Token(Token::T_CLOSE_BRACKET, ']', new SourceLocation('string', 1, 11), new SourceLocation('string', 1, 12)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 12), new SourceLocation('string', 1, 12)),
            ],
            $this->lex('[true false]'),
        );
    }

    public function test_read_hash_fn(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_HASH_FN, '#(', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_ATOM, 'add', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 5)),
                new Token(Token::T_CLOSE_PARENTHESIS, ')', new SourceLocation('string', 1, 5), new SourceLocation('string', 1, 6)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 6), new SourceLocation('string', 1, 6)),
            ],
            $this->lex('#(add)'),
        );
    }

    public function test_read_hash_fn_with_percent_placeholder(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_HASH_FN, '#(', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_ATOM, 'add', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 5)),
                new Token(Token::T_WHITESPACE, ' ', new SourceLocation('string', 1, 5), new SourceLocation('string', 1, 6)),
                new Token(Token::T_ATOM, '%', new SourceLocation('string', 1, 6), new SourceLocation('string', 1, 7)),
                new Token(Token::T_CLOSE_PARENTHESIS, ')', new SourceLocation('string', 1, 7), new SourceLocation('string', 1, 8)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 8), new SourceLocation('string', 1, 8)),
            ],
            $this->lex('#(add %)'),
        );
    }

    public function test_regex_literal(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_REGEX, '#"\d+"', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 6)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 6), new SourceLocation('string', 1, 6)),
            ],
            $this->lex('#"\d+"'),
        );
    }

    public function test_deref_token(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_DEREF, '@', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_ATOM, 'a', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 2)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 2)),
            ],
            $this->lex('@a'),
        );
    }

    public function test_tilde_unquote_token(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_UNQUOTE, '~', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_ATOM, 'a', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 2)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 2)),
            ],
            $this->lex('~a'),
        );
    }

    public function test_tilde_unquote_splicing_token(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_UNQUOTE_SPLICING, '~@', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 2)),
                new Token(Token::T_ATOM, 'a', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 3)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 3), new SourceLocation('string', 1, 3)),
            ],
            $this->lex('~@a'),
        );
    }

    public function test_php_bitnot_symbol_is_single_atom(): void
    {
        $tokens = $this->lex('php/~');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('php/~', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_reader_conditional_token(): void
    {
        $tokens = $this->lex('#?(:phel 42 :default 0)');
        self::assertSame(Token::T_READER_COND, $tokens[0]->getType());
        self::assertSame('#?(', $tokens[0]->getCode());
    }

    public function test_reader_conditional_splicing_token(): void
    {
        $tokens = $this->lex('#?@(:phel [1 2])');
        self::assertSame(Token::T_READER_COND_SPLICING, $tokens[0]->getType());
        self::assertSame('#?@(', $tokens[0]->getCode());
    }

    public function test_atom_with_trailing_hash_is_single_token(): void
    {
        $tokens = $this->lex('foo#');
        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('foo#', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_html_shorthand_keyword_with_hash_is_single_token(): void
    {
        $tokens = $this->lex(':div#element-id.class1.class2');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame(':div#element-id.class1.class2', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_atom_with_trailing_hash_followed_by_reader_conditional(): void
    {
        $tokens = $this->lex('report-success# #?(:phel 1 :default 2)');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('report-success#', $tokens[0]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[1]->getType());
        self::assertSame(Token::T_READER_COND, $tokens[2]->getType());
        self::assertSame('#?(', $tokens[2]->getCode());
    }

    public function test_atom_with_trailing_quote_is_single_token(): void
    {
        $tokens = $this->lex("a'");

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame("a'", $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_atom_with_multiple_trailing_quotes(): void
    {
        $tokens = $this->lex("a''");

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame("a''", $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_atom_with_interior_quote(): void
    {
        $tokens = $this->lex("a'b");

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame("a'b", $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_leading_quote_still_quotes_symbol(): void
    {
        $tokens = $this->lex("'foo");

        self::assertSame(Token::T_QUOTE, $tokens[0]->getType());
        self::assertSame("'", $tokens[0]->getCode());
        self::assertSame(Token::T_ATOM, $tokens[1]->getType());
        self::assertSame('foo', $tokens[1]->getCode());
        self::assertSame(Token::T_EOF, $tokens[2]->getType());
    }

    public function test_leading_quote_on_list(): void
    {
        $tokens = $this->lex("'(1 2)");

        self::assertSame(Token::T_QUOTE, $tokens[0]->getType());
        self::assertSame("'", $tokens[0]->getCode());
        self::assertSame(Token::T_OPEN_PARENTHESIS, $tokens[1]->getType());
        self::assertSame(Token::T_ATOM, $tokens[2]->getType());
        self::assertSame('1', $tokens[2]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[3]->getType());
        self::assertSame(Token::T_ATOM, $tokens[4]->getType());
        self::assertSame('2', $tokens[4]->getCode());
        self::assertSame(Token::T_CLOSE_PARENTHESIS, $tokens[5]->getType());
        self::assertSame(Token::T_EOF, $tokens[6]->getType());
    }

    public function test_trailing_quote_in_def_list(): void
    {
        $tokens = $this->lex("(def a' 123)");

        self::assertSame(Token::T_OPEN_PARENTHESIS, $tokens[0]->getType());
        self::assertSame(Token::T_ATOM, $tokens[1]->getType());
        self::assertSame('def', $tokens[1]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[2]->getType());
        self::assertSame(Token::T_ATOM, $tokens[3]->getType());
        self::assertSame("a'", $tokens[3]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[4]->getType());
        self::assertSame(Token::T_ATOM, $tokens[5]->getType());
        self::assertSame('123', $tokens[5]->getCode());
        self::assertSame(Token::T_CLOSE_PARENTHESIS, $tokens[6]->getType());
        self::assertSame(Token::T_EOF, $tokens[7]->getType());
    }

    public function test_symbol_with_trailing_quote_and_hash(): void
    {
        // `a'#` — trailing hash still captured via the atom's `\#?` suffix.
        $tokens = $this->lex("a'#");

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame("a'#", $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_double_hash_inf_lexes_as_single_token(): void
    {
        $tokens = $this->lex('##Inf');

        self::assertSame(Token::T_SYMBOLIC_NUMBER, $tokens[0]->getType());
        self::assertSame('##Inf', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_double_hash_negative_inf_lexes_as_single_token(): void
    {
        $tokens = $this->lex('##-Inf');

        self::assertSame(Token::T_SYMBOLIC_NUMBER, $tokens[0]->getType());
        self::assertSame('##-Inf', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_double_hash_nan_lexes_as_single_token(): void
    {
        $tokens = $this->lex('##NaN');

        self::assertSame(Token::T_SYMBOLIC_NUMBER, $tokens[0]->getType());
        self::assertSame('##NaN', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_double_hash_with_space_does_not_lex_as_symbolic_number(): void
    {
        // `## Inf` with a space after `##` must NOT match the symbolic number rule.
        // `##` on its own is not a valid lexer state.
        $this->expectException(LexerValueException::class);
        $this->lex('## Inf');
    }

    public function test_hash_tag_lexes_as_single_token(): void
    {
        $tokens = $this->lex('#cpp');

        self::assertSame(Token::T_TAGGED_LITERAL, $tokens[0]->getType());
        self::assertSame('#cpp', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_hash_tag_does_not_consume_following_form(): void
    {
        // `#cpp (1 2 3)` → tag token, whitespace, ( , atoms..., )
        $tokens = $this->lex('#cpp (1 2 3)');

        self::assertSame(Token::T_TAGGED_LITERAL, $tokens[0]->getType());
        self::assertSame('#cpp', $tokens[0]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[1]->getType());
        self::assertSame(Token::T_OPEN_PARENTHESIS, $tokens[2]->getType());
        self::assertSame(Token::T_ATOM, $tokens[3]->getType());
        self::assertSame('1', $tokens[3]->getCode());
    }

    public function test_hash_tag_with_dashes_and_digits(): void
    {
        $tokens = $this->lex('#my-tag1');

        self::assertSame(Token::T_TAGGED_LITERAL, $tokens[0]->getType());
        self::assertSame('#my-tag1', $tokens[0]->getCode());
    }

    public function test_hash_underscore_still_form_skip(): void
    {
        // regression: #_ must still match T_COMMENT_MACRO, not T_TAGGED_LITERAL
        $tokens = $this->lex('#_a');

        self::assertSame(Token::T_COMMENT_MACRO, $tokens[0]->getType());
        self::assertSame('#_', $tokens[0]->getCode());
        self::assertSame(Token::T_ATOM, $tokens[1]->getType());
    }

    public function test_hash_brace_still_set_literal(): void
    {
        $tokens = $this->lex('#{1 2}');
        self::assertSame(Token::T_HASH_OPEN_BRACE, $tokens[0]->getType());
    }

    public function test_namespaced_map_opener_lexes_as_single_token(): void
    {
        $tokens = $this->lex('#:my.app{:a 1}');

        self::assertSame(Token::T_NAMESPACED_MAP, $tokens[0]->getType());
        self::assertSame('#:my.app{', $tokens[0]->getCode());
        self::assertSame(Token::T_ATOM, $tokens[1]->getType());
        self::assertSame(Token::T_CLOSE_BRACE, $tokens[4]->getType());
    }

    public function test_hash_paren_still_anon_fn(): void
    {
        $tokens = $this->lex('#(+ % 1)');
        self::assertSame(Token::T_HASH_FN, $tokens[0]->getType());
    }

    public function test_hash_question_still_reader_conditional(): void
    {
        $tokens = $this->lex('#?(:phel 1)');
        self::assertSame(Token::T_READER_COND, $tokens[0]->getType());
    }

    public function test_hash_quote_still_regex(): void
    {
        $tokens = $this->lex('#"foo"');
        self::assertSame(Token::T_REGEX, $tokens[0]->getType());
    }

    public function test_var_quote_prefix_lexes_as_single_token(): void
    {
        // `#'bar` → T_VAR_QUOTE token followed by atom `bar`.
        $tokens = $this->lex("#'bar");

        self::assertSame(Token::T_VAR_QUOTE, $tokens[0]->getType());
        self::assertSame("#'", $tokens[0]->getCode());
        self::assertSame(Token::T_ATOM, $tokens[1]->getType());
        self::assertSame('bar', $tokens[1]->getCode());
        self::assertSame(Token::T_EOF, $tokens[2]->getType());
    }

    public function test_var_quote_prefix_does_not_match_comment_rule(): void
    {
        // Regression: before the fix, `#'bar)` was eaten by the comment rule
        // up to EOL, which broke `(var? #'bar)` with an unterminated-list error.
        $tokens = $this->lex("(var? #'bar)");

        self::assertSame(Token::T_OPEN_PARENTHESIS, $tokens[0]->getType());
        self::assertSame(Token::T_ATOM, $tokens[1]->getType());
        self::assertSame('var?', $tokens[1]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[2]->getType());
        self::assertSame(Token::T_VAR_QUOTE, $tokens[3]->getType());
        self::assertSame(Token::T_ATOM, $tokens[4]->getType());
        self::assertSame('bar', $tokens[4]->getCode());
        self::assertSame(Token::T_CLOSE_PARENTHESIS, $tokens[5]->getType());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unicode_characters(): iterable
    {
        foreach (['é', 'Ā', "\u{800}", "\u{D7FF}", "\u{E000}", '€', '😀', "\u{10000}", "\u{10FFFF}"] as $character) {
            yield bin2hex($character) => [$character];
        }
    }

    #[DataProvider('unicode_characters')]
    public function test_unicode_character_literal_is_one_token(string $character): void
    {
        $literal = '\\' . $character;
        $tokens = $this->lex($literal);

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame($literal, $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
        self::assertSame(2, $tokens[0]->getEndLocation()->getColumn());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid_utf8_characters(): iterable
    {
        foreach (["\xE0\x80\x80", "\xE0\x9F\xBF", "\xED\xA0\x80", "\xED\xBF\xBF", "\xF0\x80\x80\x80", "\xF0\x8F\xBF\xBF", "\xF4\x90\x80\x80"] as $bytes) {
            yield bin2hex($bytes) => [$bytes];
        }
    }

    #[DataProvider('invalid_utf8_characters')]
    public function test_invalid_utf8_character_keeps_the_single_byte_fallback(string $bytes): void
    {
        $tokens = $this->lex('\\' . $bytes);

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\' . $bytes[0], $tokens[0]->getCode());
        self::assertSame(substr($bytes, 1), $tokens[1]->getCode());
        self::assertSame(Token::T_EOF, $tokens[2]->getType());
    }

    public function test_unicode_class_name_remains_one_atom(): void
    {
        $tokens = $this->lex('\\éClass');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('\\éClass', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_binary_source_still_accepts_byte_characters_and_strings(): void
    {
        $tokens = $this->lex("\\\xE9 \"\xFF\" \\é");

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame("\\\xE9", $tokens[0]->getCode());
        self::assertSame(Token::T_STRING, $tokens[2]->getType());
        self::assertSame("\"\xFF\"", $tokens[2]->getCode());
        self::assertSame(Token::T_CHAR, $tokens[4]->getType());
        self::assertSame('\\é', $tokens[4]->getCode());
    }

    public function test_char_literal_single_alpha(): void
    {
        $tokens = $this->lex('\\a');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\a', $tokens[0]->getCode());
        self::assertSame(Token::T_EOF, $tokens[1]->getType());
    }

    public function test_char_literal_single_digit(): void
    {
        $tokens = $this->lex('\\1');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\1', $tokens[0]->getCode());
    }

    public function test_char_literal_single_uppercase(): void
    {
        $tokens = $this->lex('\\Z');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\Z', $tokens[0]->getCode());
    }

    public function test_char_literal_named_space(): void
    {
        $tokens = $this->lex('\\space');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\space', $tokens[0]->getCode());
    }

    public function test_char_literal_named_newline(): void
    {
        $tokens = $this->lex('\\newline');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\newline', $tokens[0]->getCode());
    }

    public function test_char_literal_named_tab(): void
    {
        $tokens = $this->lex('\\tab');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\tab', $tokens[0]->getCode());
    }

    public function test_char_literal_named_formfeed(): void
    {
        $tokens = $this->lex('\\formfeed');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\formfeed', $tokens[0]->getCode());
    }

    public function test_char_literal_named_backspace(): void
    {
        $tokens = $this->lex('\\backspace');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\backspace', $tokens[0]->getCode());
    }

    public function test_char_literal_named_return(): void
    {
        $tokens = $this->lex('\\return');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\return', $tokens[0]->getCode());
    }

    public function test_char_literal_unicode_lowercase_hex(): void
    {
        $tokens = $this->lex('\\u03a9');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\u03a9', $tokens[0]->getCode());
    }

    public function test_char_literal_unicode_uppercase_hex(): void
    {
        $tokens = $this->lex('\\u03A9');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\u03A9', $tokens[0]->getCode());
    }

    public function test_char_literal_octal(): void
    {
        $tokens = $this->lex('\\o123');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\o123', $tokens[0]->getCode());
    }

    public function test_char_literal_paren(): void
    {
        $tokens = $this->lex('\\(');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\(', $tokens[0]->getCode());
    }

    public function test_char_literal_bracket(): void
    {
        $tokens = $this->lex('\\[');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\[', $tokens[0]->getCode());
    }

    public function test_char_literal_brace(): void
    {
        $tokens = $this->lex('\\{');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\{', $tokens[0]->getCode());
    }

    public function test_char_literal_backslash(): void
    {
        // Source `\\` — a backslash followed by a backslash, i.e. the char literal for `\`.
        $tokens = $this->lex('\\\\');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\\\', $tokens[0]->getCode());
    }

    public function test_char_literal_double_quote(): void
    {
        $tokens = $this->lex('\\"');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\"', $tokens[0]->getCode());
    }

    public function test_char_literal_comma(): void
    {
        $tokens = $this->lex('\\,');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\,', $tokens[0]->getCode());
    }

    public function test_char_literal_semicolon(): void
    {
        $tokens = $this->lex('\\;');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\;', $tokens[0]->getCode());
    }

    public function test_char_literal_followed_by_space(): void
    {
        $tokens = $this->lex('\\a ');

        self::assertSame(Token::T_CHAR, $tokens[0]->getType());
        self::assertSame('\\a', $tokens[0]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[1]->getType());
    }

    public function test_char_literal_inside_list(): void
    {
        $tokens = $this->lex('(\\a)');

        self::assertSame(Token::T_OPEN_PARENTHESIS, $tokens[0]->getType());
        self::assertSame(Token::T_CHAR, $tokens[1]->getType());
        self::assertSame('\\a', $tokens[1]->getCode());
        self::assertSame(Token::T_CLOSE_PARENTHESIS, $tokens[2]->getType());
    }

    public function test_char_literal_inside_vector(): void
    {
        $tokens = $this->lex('[\\a \\b]');

        self::assertSame(Token::T_OPEN_BRACKET, $tokens[0]->getType());
        self::assertSame(Token::T_CHAR, $tokens[1]->getType());
        self::assertSame('\\a', $tokens[1]->getCode());
        self::assertSame(Token::T_WHITESPACE, $tokens[2]->getType());
        self::assertSame(Token::T_CHAR, $tokens[3]->getType());
        self::assertSame('\\b', $tokens[3]->getCode());
        self::assertSame(Token::T_CLOSE_BRACKET, $tokens[4]->getType());
    }

    public function test_fqn_two_segments_still_atom(): void
    {
        // Regression: `\Phel\Lang` is an FQN atom, not two char literals.
        $tokens = $this->lex('\\Phel\\Lang');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('\\Phel\\Lang', $tokens[0]->getCode());
    }

    public function test_fqn_three_segments_still_atom(): void
    {
        // Regression: `\Phel\Lang\Symbol` is an FQN atom used in PHP interop.
        $tokens = $this->lex(Symbol::class);

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame(Symbol::class, $tokens[0]->getCode());
    }

    public function test_fqn_lowercase_still_atom(): void
    {
        // Regression: `\foo\bar` stays an FQN atom — not a char + atom pair.
        $tokens = $this->lex('\\foo\\bar');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('\\foo\\bar', $tokens[0]->getCode());
    }

    public function test_backslash_followed_by_identifier_chars_still_atom(): void
    {
        // Regression: `\aFoo` is a single atom, not char `a` + atom `Foo`, because
        // the char-literal lookahead rejects identifier continuation after the char.
        $tokens = $this->lex('\\aFoo');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('\\aFoo', $tokens[0]->getCode());
    }

    public function test_backslash_space_identifier_still_atom(): void
    {
        // `\spaces` is NOT `\space` + `s` — the lookahead rejects the `\space`
        // named form if followed by another identifier char, so the whole thing
        // falls through to the atom rule.
        $tokens = $this->lex('\\spaces');

        self::assertSame(Token::T_ATOM, $tokens[0]->getType());
        self::assertSame('\\spaces', $tokens[0]->getCode());
    }

    public function test_ascii_columns_use_byte_length_fast_path(): void
    {
        // Pure-ASCII source takes the strlen() fast path in moveCursor. Columns
        // must still be byte-for-byte identical to the code-point count: this
        // exercises both the no-newline increment branch and the post-newline
        // reset branch over a multi-line ASCII source.
        self::assertEquals(
            [
                new Token(Token::T_ATOM, 'foo', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 3)),
                new Token(Token::T_NEWLINE, "\n", new SourceLocation('string', 1, 3), new SourceLocation('string', 2, 0)),
                new Token(Token::T_ATOM, 'barbaz', new SourceLocation('string', 2, 0), new SourceLocation('string', 2, 6)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 2, 6), new SourceLocation('string', 2, 6)),
            ],
            $this->lex("foo\nbarbaz"),
        );
    }

    /**
     * The reader syntax removed in #2827. Each spelling is now simply not a
     * token: `#` and `#|` cannot start anything (the atom rule excludes a
     * leading `#`), so the lexer reports an unexpected state rather than
     * quietly reading something else.
     *
     * @return Iterator<int<0, max>, array{string}>
     */
    public static function provideRemovedSyntax(): Iterator
    {
        yield 'bare hash comment' => ['# a comment'];
        yield 'bare hash alone' => ['#'];
        yield 'multiline comment' => ['#|test|#'];
        yield 'nested multiline comment' => ['#|a #|b|# c|#'];
        yield 'empty multiline comment' => ['#||#'];
    }

    #[DataProvider('provideRemovedSyntax')]
    public function test_removed_reader_syntax_no_longer_lexes(string $code): void
    {
        $this->expectException(LexerValueException::class);

        $this->lex($code);
    }

    public function test_pipe_fn_is_no_longer_a_token(): void
    {
        // `|(` was the short-fn opener. `|` now falls through to the atom rule,
        // so the reader reports an unresolvable symbol instead of building a fn.
        self::assertEquals(
            [
                new Token(Token::T_ATOM, '|', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_OPEN_PARENTHESIS, '(', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 2)),
                new Token(Token::T_CLOSE_PARENTHESIS, ')', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 3)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 3), new SourceLocation('string', 1, 3)),
            ],
            $this->lex('|()'),
        );
    }

    public function test_comma_is_its_own_token_and_never_unquote(): void
    {
        self::assertEquals(
            [
                new Token(Token::T_ATOM, 'a', new SourceLocation('string', 1, 0), new SourceLocation('string', 1, 1)),
                new Token(Token::T_COMMA, ',', new SourceLocation('string', 1, 1), new SourceLocation('string', 1, 2)),
                new Token(Token::T_ATOM, 'b', new SourceLocation('string', 1, 2), new SourceLocation('string', 1, 3)),
                new Token(Token::T_EOF, '', new SourceLocation('string', 1, 3), new SourceLocation('string', 1, 3)),
            ],
            $this->lex('a,b'),
        );
    }

    public function test_comma_splicing_is_a_comma_followed_by_a_deref(): void
    {
        // `,@` was unquote-splicing. Both characters keep their own meaning
        // now, which is what Clojure does with the same input.
        $tokens = $this->lex(',@xs');

        self::assertSame(Token::T_COMMA, $tokens[0]->getType());
        self::assertSame(Token::T_DEREF, $tokens[1]->getType());
        self::assertSame(Token::T_ATOM, $tokens[2]->getType());
    }

    /**
     * @return list<array{0: int, 1: string}>
     */
    private function typesAndCodes(string $string): array
    {
        return array_map(
            static fn(Token $token): array => [$token->getType(), $token->getCode()],
            array_values($this->lex($string)),
        );
    }

    private function lex(string $string): array
    {
        $lexer = $this->compilerFactory->createLexer();

        return iterator_to_array($lexer->lexString($string, 'string'));
    }
}
