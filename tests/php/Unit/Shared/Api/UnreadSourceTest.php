<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Api;

use Phel\Shared\Api\Location;
use Phel\Shared\Api\UnreadSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnreadSourceTest extends TestCase
{
    #[DataProvider('provideTexts')]
    public function test_it_finds_the_name_as_a_word(string $text, bool $expected): void
    {
        self::assertSame($expected, $this->source($text)->mayUse('app.main', 'total', []));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideTexts(): iterable
    {
        foreach (['(total 1)', '(a/total 1)', "'total", "#'total", "#'a/total", '@total', '~total', '[1,total]', '^total x', '{:k total}'] as $text) {
            yield $text => [$text, true];
        }

        foreach (['subtotal', 'total-of', 'total?', "total'", ':total', '::total', ':a/total', 'x.total', '-total'] as $text) {
            yield $text => [$text, false];
        }

        yield 'in a string, which can be code' => ['"(total 1)"', true];
        yield 'in a line that is a comment' => ["(a\n  ; the total of all\n)", false];
        yield 'in a comment behind code' => ['(a) ; the total', true];
        yield 'in text that is not UTF-8' => ["\xff total", true];
    }

    public function test_a_place_that_the_index_knows_is_no_surprise(): void
    {
        $source = $this->source("(a \"😀ä\" total)\n(b/total)");

        self::assertFalse($source->mayUse('app.main', 'total', ['1:9' => true, '2:4' => true]));
        self::assertTrue($source->mayUse('app.main', 'total', ['1:9' => true]));
    }

    public function test_a_file_that_does_not_know_the_namespace_cannot_use_the_name(): void
    {
        self::assertFalse($this->source('(total 1)')->mayUse('app.other', 'total', []));
    }

    public function test_known_places_do_not_count_when_nobody_knows_the_aliases(): void
    {
        self::assertTrue($this->source('(total 1)', hasAliases: false)->mayUse('app.main', 'total', ['1:2' => true]));
    }

    private function source(string $text, bool $hasAliases = true): UnreadSource
    {
        return new UnreadSource('main.phel', $text, new Location('main.phel', 7, 1), ['app.main'], $hasAliases);
    }
}
