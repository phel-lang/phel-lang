<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Compile;

use Phel;
use Phel\Build\Domain\Compile\SymbolMetaStripper;
use Phel\Lang\Keyword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SymbolMetaStripperTest extends TestCase
{
    public function test_strips_location_meta_argument(): void
    {
        $code = <<<'PHP'
\Phel::addDefinition(
  "user",
  "x",
  1,
  static fn() => \Phel::locationMeta(
    \Phel::location("string", 1, 0),
    \Phel::location("string", 1, 10)
  )
);
PHP;
        $stripped = SymbolMetaStripper::strip($code);

        self::assertStringNotContainsString('locationMeta', $stripped);
        self::assertStringContainsString('"user"', $stripped);
        self::assertSame(substr_count($stripped, '('), substr_count($stripped, ')'));
    }

    public function test_docstring_parens_do_not_break_stripping(): void
    {
        $code = <<<'PHP'
\Phel::addDefinition(
  "user",
  "f",
  new class() extends \Phel\Lang\AbstractFn {
    public function __invoke($x) {
      return $x;
    }
  },
  static fn() => \Phel::locationMeta(
    \Phel::location("string", 2, 0),
    \Phel::location("string", 2, 20),
    \Phel\Lang\Keyword::create("doc"), "```phel\n(f x) ; => (identity (x))\n```\n",
    "min-arity", 1
  )
);
PHP;
        $stripped = SymbolMetaStripper::strip($code);

        self::assertStringNotContainsString('locationMeta', $stripped);
        self::assertStringNotContainsString('min-arity', $stripped);
        self::assertStringContainsString('__invoke', $stripped);
    }

    /**
     * `binding` and `eval` ask for them in the built app.
     */
    #[DataProvider('provideFlags')]
    public function test_what_decides_how_code_runs_stays(string $entries, string $kept): void
    {
        $code = '\\' . Phel::class . '::addDefinition("user", "x", 1, static fn() => \\' . Phel::class . '::locationMeta($start, $end' . $entries . '));';

        self::assertSame('\\' . Phel::class . '::addDefinition("user", "x", 1' . $kept . ');', SymbolMetaStripper::strip($code));
    }

    public static function provideFlags(): iterable
    {
        $keyword = '\\' . Keyword::class;
        $map = ', static fn() => \\' . Phel::class . '::map(';

        yield 'a dynamic var' => [", {$keyword}::create(\"dynamic\"), true", "{$map}{$keyword}::create(\"dynamic\"),true)"];
        yield 'a macro with more' => [
            ",\n  {$keyword}::create(\"doc\"), \"(f)\",\n  {$keyword}::create(\"macro\"), true,\n  \"min-arity\", 1",
            "{$map}{$keyword}::create(\"macro\"),true)",
        ];
        yield 'both' => [
            ", {$keyword}::create(\"macro\"), true, {$keyword}::create(\"dynamic\"), true",
            "{$map}{$keyword}::create(\"macro\"),true, {$keyword}::create(\"dynamic\"),true)",
        ];
        yield 'the flag is off' => [", {$keyword}::create(\"dynamic\"), false", ''];
        yield 'only in a text' => [", {$keyword}::create(\"doc\"), \"{:macro true}\"", ''];
        yield 'only in a value' => [", {$keyword}::create(\"example\"), \\" . Phel::class . "::map({$keyword}::create(\"macro\"), true)", ''];
    }

    public function test_definitions_without_meta_pass_through_unchanged(): void
    {
        $code = <<<'PHP'
\Phel::addDefinition(
  "user",
  "y",
  2
);
PHP;
        self::assertSame($code, SymbolMetaStripper::strip($code));
    }

    public function test_a_value_with_the_shape_of_a_location_stays(): void
    {
        $code = <<<'PHP'
\f(1, \Phel::locationMeta(\Phel::location("s", 1, 0), \Phel::location("s", 1, 5)));
PHP;

        self::assertSame($code, SymbolMetaStripper::strip($code));
    }

    public function test_strips_every_occurrence(): void
    {
        $one = <<<'PHP'
\Phel::addDefinition(
  "user",
  "a",
  1,
  static fn() => \Phel::locationMeta(\Phel::location("s", 1, 0), \Phel::location("s", 1, 5))
);

PHP;
        $code = $one . $one;

        $stripped = SymbolMetaStripper::strip($code);

        self::assertStringNotContainsString('locationMeta', $stripped);
        self::assertSame(2, substr_count($stripped, 'addDefinition'));
    }
}
