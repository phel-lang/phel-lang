<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\TagHandlers;

use Phel\Lang\TagHandlerException;
use Phel\Lang\TagHandlers\RegexTagHandler;
use PHPUnit\Framework\TestCase;

final class RegexTagHandlerTest extends TestCase
{
    private RegexTagHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new RegexTagHandler();
    }

    public function test_it_wraps_pattern_in_slashes(): void
    {
        self::assertSame('/[a-z]+/u', ($this->handler)('[a-z]+'));
    }

    public function test_it_escapes_unescaped_forward_slash(): void
    {
        self::assertSame('/a\\/b/u', ($this->handler)('a/b'));
    }

    public function test_it_leaves_escaped_forward_slash_alone(): void
    {
        self::assertSame('/a\\/b/u', ($this->handler)('a\\/b'));
    }

    public function test_it_escapes_a_forward_slash_after_an_even_backslash_run(): void
    {
        self::assertSame('/a\\\\\/b/u', ($this->handler)('a\\\\/b'));
    }

    public function test_it_spells_the_empty_pattern_with_an_empty_group(): void
    {
        self::assertSame('/(?:)/u', ($this->handler)(''));
    }

    public function test_it_rejects_a_pattern_ending_in_a_lone_backslash(): void
    {
        $this->expectException(TagHandlerException::class);
        $this->expectExceptionMessage('#regex: invalid pattern "a\\\\": ');

        ($this->handler)('a\\');
    }

    public function test_it_truncates_a_long_pattern_in_the_error(): void
    {
        $this->expectException(TagHandlerException::class);
        $this->expectExceptionMessage('#regex: invalid pattern "' . str_repeat('a', 200) . '…": it ends in a lone backslash');

        ($this->handler)(str_repeat('a', 300) . '\\');
    }

    public function test_it_keeps_an_even_trailing_backslash_run(): void
    {
        self::assertSame('/a\\\\/u', ($this->handler)('a\\\\'));
    }

    public function test_it_wraps_invalid_bodies_and_unicode_escapes(): void
    {
        self::assertSame('/\\x{1F600}/u', ($this->handler)('\\x{1F600}'));
        self::assertSame('/[a-/u', ($this->handler)('[a-'));
    }

    public function test_it_rejects_non_string(): void
    {
        $this->expectException(TagHandlerException::class);
        $this->expectExceptionMessage('#regex expects a string literal');

        ($this->handler)(1);
    }
}
