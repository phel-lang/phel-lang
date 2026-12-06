<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Generator;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\LocalBindingName;
use Phel\Lang\Symbol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalBindingNameTest extends TestCase
{
    #[DataProvider('providerUserNames')]
    public function test_a_user_name_can_match_a_generated_name_only_when_its_php_name_ends_in_an_underscore_and_digits(
        string $name,
        bool $expected,
    ): void {
        self::assertSame($expected, LocalBindingName::canMatchGeneratedName(Symbol::create($name)));
    }

    public static function providerUserNames(): Generator
    {
        yield 'underscore and digit' => ['o_1', true];
        yield 'hyphen and digits, munged to an underscore' => ['target-12', true];
        yield 'munged character before the digit' => ['o?1', true];
        yield 'only an underscore and digits' => ['_7', true];
        yield 'digit without a separator' => ['x1', false];
        yield 'trailing underscore' => ['x_', false];
        yield 'letter after the digit' => ['o_1a', false];
        yield 'plain name' => ['acc', false];
    }

    public function test_a_generated_name_is_left_alone(): void
    {
        self::assertFalse(LocalBindingName::canMatchGeneratedName(Symbol::gen('o_')));
    }
}
