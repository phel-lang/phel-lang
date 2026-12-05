<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use Phel\Lang\RegexDelimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegexDelimiterTest extends TestCase
{
    public static function providerWrap(): iterable
    {
        yield 'empty pattern' => ['', '/(?:)/'];
        yield 'no quote' => ['a+b', '/a+b/'];
        yield 'slash outside a quote' => ['a/b', '/a\/b/'];
        yield 'escaped slash outside a quote' => ['a\/b', '/a\/b/'];
        yield 'quote without slash' => ['\Qa.b\E', '/\Qa.b\E/'];
        yield 'quote with slash' => ['\Q/\E', '/\Q\E\/\Q\E/'];
        yield 'slash inside a quote between text' => ['a\Qx/y\Eb', '/a\Qx\E\/\Qy\Eb/'];
        yield 'slash before and after a quote' => ['/\Q.\E/', '/\/\Q.\E\//'];
        yield 'unterminated quote' => ['\Qa/b/', '/\Qa\E\/\Qb\E\/\Q/'];
        yield 'end quote alone' => ['a\E/', '/a\E\//'];
        yield 'backslash inside a quote is literal' => ['\Q\\\E/', '/\Q\\\E\//'];
        yield 'backslash before a slash inside a quote' => ['\Q\/\E', '/\Q\\\E\/\Q\E/'];
        yield 'escaped backslash before Q' => ['\\\\Q/', '/\\\\Q\//'];
        yield 'quote inside a class' => ['[\Q/\E]', '/[\Q\E\/\Q\E]/'];
        yield 'Q inside a comment opens no quote' => ['(?#\Q)a/b', '/(?#\Q)a\/b/'];
        yield 'Q after a control escape opens no quote' => ['\c\Q/', '/\c\Q\//'];
        yield 'quote after a comment' => ['(?#x)\Q/', '/(?#x)\Q\E\/\Q/'];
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
}
