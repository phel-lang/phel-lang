<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Gacela\Framework\Attribute\CacheableConfig;
use Gacela\Framework\Gacela;
use Phel\Api\Application\NameReader;
use Phel\Compiler\CompilerFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function mb_strlen;
use function str_replace;
use function strpos;
use function strrpos;
use function substr;
use function substr_count;

final class NameReaderTest extends TestCase
{
    private NameReader $names;

    protected function setUp(): void
    {
        CacheableConfig::reset();
        Gacela::bootstrap(__DIR__);
        $this->names = new NameReader(new CompilerFacade());
    }

    protected function tearDown(): void
    {
        CacheableConfig::reset();
    }

    #[DataProvider('provideSources')]
    public function test_it_finds_the_name_and_what_is_typed_of_it(string $marked, string $name, ?string $typed): void
    {
        [$source, $line, $col] = $this->caret($marked);

        $found = $this->names->at($source, $line, $col);

        self::assertSame($name, $found->name);
        self::assertSame($typed, $found->typed);
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function provideSources(): iterable
    {
        yield 'in a name' => ['(foo-b|ar 1)', 'foo-bar', 'foo-b'];
        yield 'before a name' => ['(|foo 1)', 'foo', ''];
        yield 'behind a name' => ['(foo| 1)', 'foo', 'foo'];
        yield 'behind the last bracket' => ['(foo 1)|', '', ''];
        yield 'white space' => ['(foo | 1)', '', ''];
        yield 'line behind the source' => ["foo\n\n|", '', ''];
        yield 'second line' => ["(foo\n  ba|r)", 'bar', 'ba'];
        yield 'question mark, star, plus' => ['(empty?*+| x)', 'empty?*+', 'empty?*+'];
        yield 'prime' => ["(inc|' 1)", "inc'", 'inc'];
        yield 'percent, ampersand, dollar, bar' => ['(a%b&c$d| 1)', 'a%b&c$d', 'a%b&c$d'];
        yield 'letters of other alphabets' => ['(grö|ße λ)', 'größe', 'grö'];
        yield 'behind letters of other alphabets' => ['("ä" λ|)', 'λ', 'λ'];
        yield 'alias' => ['(str/jo|in x)', 'str/join', 'str/jo'];
        yield 'full name' => ['(my-app.core/gre|et 1)', 'my-app.core/greet', 'my-app.core/gre'];
        yield 'full name with a backslash' => ['(my-app\\core/gre|et 1)', 'my-app\\core/greet', 'my-app\\core/gre'];
        yield 'method' => ['(.for|mat date)', '.format', '.for'];
        yield 'quoted' => ["(f 'na|me)", 'name', 'na'];
        yield 'var' => ["(f #'na|me)", 'name', 'na'];
        yield 'dereferenced' => ['(f @na|me)', 'name', 'na'];
        yield 'generated name' => ['`(let [x|# 1] x#)', 'x#', 'x'];
        yield 'keyword' => ['{:na|me 1}', '', null];
        yield 'keyword of a namespace' => ['{:a.b/na|me 1}', '', null];
        yield 'keyword of this namespace' => ['{::na|me 1}', '', null];
        yield 'string' => ['(f "the na|me")', '', null];
        yield 'string of two lines' => ["(f \"the\n na|me\")", '', null];
        yield 'behind a string' => ['(f "name"|)', '', ''];
        yield 'comment' => ["(f) ; the na|me\n(g)", '', null];
        yield 'regex' => ['(f #"na|me")', '', null];
        yield 'character' => ['(f \a|)', '', ''];
        yield 'number' => ['(f 1|2)', '', null];
        yield 'negative number' => ['(f -1|2)', '', null];
        yield 'minus' => ['(-| 1 2)', '-', '-'];
        yield 'nil, the start of nil?' => ['(nil|)', '', 'nil'];
        yield 'true, the start of true?' => ['(tr|ue)', '', 'tr'];
        yield 'comment in the last line' => ['(f) ; the na|', '', null];
        yield 'behind a comment and its line' => ["(f) ; the name\n|", '', ''];
        yield 'behind a string that is not closed' => ['(f "abc) (na|me 1)', 'name', 'na'];
        yield 'behind what the lexer refuses' => ['(f #) (na|me 1)', 'name', 'na'];
        yield 'white space behind what the lexer refuses' => ['(f #) (name | 1)', '', ''];
        yield 'keyword behind what the lexer refuses' => ['(f #) {:na|me 1}', '', null];
        yield 'quoted, behind what the lexer refuses' => ["(f #) (g 'in|c')", "inc'", 'in'];
    }

    /**
     * @return array{string, int, int}
     */
    private function caret(string $marked): array
    {
        $at = (int) strpos($marked, '|');
        $before = substr($marked, 0, $at);
        $lineStart = strrpos($before, "\n");

        return [
            str_replace('|', '', $marked),
            substr_count($before, "\n") + 1,
            mb_strlen($lineStart === false ? $before : substr($before, $lineStart + 1)) + 1,
        ];
    }
}
