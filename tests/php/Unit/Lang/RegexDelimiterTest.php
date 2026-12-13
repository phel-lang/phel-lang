<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use Phel\Lang\RegexDelimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegexDelimiterTest extends TestCase
{
    public function test_long_error_excerpt_ends_at_a_utf8_boundary(): void
    {
        $prefix = str_repeat('x', 197);
        $problem = RegexDelimiter::delimiterProblem($prefix . '🐘\\');
        self::assertStringContainsString('"' . $prefix . '…": it ends in a lone backslash', (string) $problem);

        $exact = str_repeat('é', 100);
        self::assertStringContainsString('"' . $exact . '…"', (string) RegexDelimiter::delimiterProblem($exact . '\\'));
    }

    public static function providerWrap(): iterable
    {
        yield 'empty pattern' => ['', '/(?:)/u'];
        yield 'no quote' => ['a+b', '/a+b/u'];
        yield 'slash outside a quote' => ['a/b', '/a\/b/u'];
        yield 'escaped slash outside a quote' => ['a\/b', '/a\/b/u'];
        yield 'quote without slash' => ['\Qa.b\E', '/\Qa.b\E/u'];
        yield 'quote with slash' => ['\Q/\E', '/\Q\E\/\Q\E/u'];
        yield 'slash inside a quote between text' => ['a\Qx/y\Eb', '/a\Qx\E\/\Qy\Eb/u'];
        yield 'slash before and after a quote' => ['/\Q.\E/', '/\/\Q.\E\//u'];
        yield 'unterminated quote' => ['\Qa/b/', '/\Qa\E\/\Qb\E\/\Q/u'];
        yield 'end quote alone' => ['a\E/', '/a\E\//u'];
        yield 'backslash inside a quote is literal' => ['\Q\\\E/', '/\Q\\\E\//u'];
        yield 'backslash before a slash inside a quote' => ['\Q\/\E', '/\Q\\\E\/\Q\E/u'];
        yield 'escaped backslash before Q' => ['\\\\Q/', '/\\\\Q\//u'];
        yield 'quote inside a class' => ['[\Q/\E]', '/[\Q\E\/\Q\E]/u'];
        yield 'Q inside a comment opens no quote' => ['(?#\Q)a/b', '/(?#\Q)a\/b/u'];
        yield 'Q after a control escape opens no quote' => ['\c\Q/', '/\c\Q\//u'];
        yield 'quote after a comment' => ['(?#x)\Q/', '/(?#x)\Q\E\/\Q/u'];
    }

    #[DataProvider('providerWrap')]
    public function test_wrap(string $body, string $expected): void
    {
        self::assertSame($expected, RegexDelimiter::wrap($body));
    }

    public static function providerMatch(): iterable
    {
        yield 'quoted slash' => ['\Q/\E', '/', '/'];
        yield 'quoted slash between text' => ['a\Q/\Eb', 'a/b', 'a/b'];
        yield 'unterminated quote keeps later slashes literal' => ['\Q.*/x', 'a.*/x', '.*/x'];
        yield 'backslash then slash inside a quote' => ['\Q\/\E', 'a\/b', '\/'];
        yield 'literal backslash before the end quote' => ['\Q\\\E/', '\/', '\/'];
        yield 'quoted slash inside a class' => ['[\Q/\E]', 'a/b', '/'];
        yield 'Q inside a comment' => ['(?#\Q)a/b+', 'a/bbb', 'a/bbb'];
        yield 'Q after a control escape' => ['\c\Q/+', "\x1cQ///", "\x1cQ///"];
    }

    #[DataProvider('providerMatch')]
    public function test_wrapped_pattern_matches_as_pcre_reads_the_body(string $body, string $subject, string $expected): void
    {
        self::assertSame(1, preg_match(RegexDelimiter::wrap($body), $subject, $match));
        self::assertSame($expected, $match[0]);
    }

    public static function providerPcreParity(): iterable
    {
        yield 'quoted slash' => ['\Q/\E', 'a/b'];
        yield 'quoted slash inside a class' => ['[\Q/\E]+', 'a/b'];
        yield 'unterminated quote' => ['\Q[a/b]', 'x[a/b]'];
        yield 'Q inside a comment' => ['(?#\Q)a/b+', 'a/bbb'];
        yield 'Q after a control escape' => ['\c\Q/+', "\x1cQ//"];
        yield 'Q in an extended comment' => ["(?x)a # \\Q note\n/b+", 'a/bbb'];
        yield 'Q in an extended comment before digits' => ["(?x) # see \\Q docs\n\\d+/\\d+", '12/34'];
        yield 'Q in a scoped extended comment' => ["(?x: # \\Q\n a ) / b+", 'a/bb'];
        yield 'Q in an extended comment after a reset' => ["(?^x) # \\Q\n/b+", '/bb'];
        yield 'quote after extended mode is turned off' => ['(?x)a(?-x)\Q/ b\E', 'a/ b'];
        yield 'Q in a verb name' => ['(*MARK:\Q)a/b+', 'a/bbb'];
        yield 'Q in a verb name after text' => ['a(*MARK:\Q)/b+', 'a/bbb'];
        yield 'Q in a callout string' => ['(?C"\Q")a/b+', 'a/bbb'];
        yield 'quote after a start verb' => ['(*UTF8)\Q/\E', 'a/b'];
        yield 'quote inside a lowercase assertion' => ['(*pla:\Q/\E)/+', 'a/b'];
        yield 'quote inside an atomic group' => ['(*atomic:\Q/\E+)', 'a//b'];
        yield 'quote inside a script run' => ['(*sr:\Q/\E+)', 'a//b'];
        yield 'quote closing paren inside a lowercase assertion' => ['(*pla:a\Q)/\E)a\Q)/+', 'a)/+'];
    }

    #[DataProvider('providerPcreParity')]
    public function test_wrapped_pattern_matches_what_pcre_matches_for_the_body(string $body, string $subject): void
    {
        self::assertNotFalse(preg_match_all('~' . $body . '~u', $subject, $expected));
        self::assertNotFalse(preg_match_all(RegexDelimiter::wrap($body), $subject, $actual));
        self::assertSame($expected, $actual);
    }
}
