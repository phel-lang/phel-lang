<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use Phel;
use Phel\Compiler\CompilerFactory;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Parser\Node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function sprintf;

final class ReaderQuasiquoteTest extends TestCase
{
    use ReadsSourceTrait;

    public function test_quote(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 2),
            $this->read("'a"),
        );
    }

    public function test_deref(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                Symbol::create(Symbol::NAME_DEREF),
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 2),
            $this->read('@a'),
        );
    }

    public function test_var_quote_expands_to_var_special_form(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                Symbol::create(Symbol::NAME_VAR),
                $this->loc(Symbol::create('bar'), 1, 2, 1, 5),
            ]), 1, 0, 1, 5),
            $this->read("#'bar"),
        );
    }

    public function test_var_quote_inside_list(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create('var?'), 1, 1, 1, 5),
                $this->loc(Phel::list([
                    Symbol::create(Symbol::NAME_VAR),
                    $this->loc(Symbol::create('bar'), 1, 8, 1, 11),
                ]), 1, 6, 1, 12),
            ]), 1, 0, 1, 12),
            $this->read("(var? #'bar)"),
        );
    }

    public function test_comma_outside_quasiquote_is_ignored(): void
    {
        self::assertEquals(
            $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            $this->read(',a'),
        );
    }

    public function test_comma_before_a_deref_is_just_whitespace(): void
    {
        // `,@` used to be unquote-splicing. Both characters keep their own
        // meaning now, so this reads exactly like `@a`, as it does in Clojure.
        // Compared by value: the leading comma shifts the source columns by
        // one, which is the only difference between the two readings.
        self::assertTrue($this->read('@a')->equals($this->read(',@a')));
    }

    #[DataProvider('unquotes_outside_quasiquote')]
    public function test_unquote_outside_quasiquote_reports_its_location(string $source, int $column): void
    {
        try {
            $this->read($source);
            self::fail('An unquote outside quasiquote must be rejected.');
        } catch (ReaderException $readerException) {
            self::assertSame(ErrorCode::READER_ERROR, $readerException->getErrorCode());
            self::assertEquals(new SourceLocation('string', 1, $column), $readerException->getStartLocation());
            self::assertStringContainsString('outside quasiquote', $readerException->getMessage());
            self::assertSame($source, $readerException->getCodeSnippet()->getCode());
        }
    }

    public static function unquotes_outside_quasiquote(): iterable
    {
        yield 'unquote' => ['~a', 0];
        yield 'splice' => ['~@a', 0];
        yield 'list' => ['(println ~a)', 9];
        yield 'vector' => ['[~@a]', 1];
        yield 'ordinary quote' => ["'~a", 1];
        yield 'excess unquote' => ['`(~~a)', 3];
    }

    public function test_nested_quasiquote_allows_matching_unquote_depth(): void
    {
        self::assertTrue($this->read('a')->equals($this->read('``~~a')));
        $expected = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo)) (phel.core/list (apply phel.core/list (phel.core/concat (phel.core/list (quote bar)) (phel.core/list a))))))');
        self::assertTrue($expected->equals($this->read('`(foo ~`(bar ~a))')));
    }

    public function test_reader_restores_quasiquote_context_after_errors(): void
    {
        $reader = new CompilerFactory()->createReader();
        foreach (['`(~~a)', '`~@a', '~a'] as $source) {
            $node = $this->compilerFacade->parseNext($this->compilerFacade->lexString($source));
            self::assertInstanceOf(NodeInterface::class, $node);
            try {
                $reader->read($node);
                self::fail('Expected a reader error.');
            } catch (ReaderException $exception) {
                self::assertSame($source === '`~@a' ? ErrorCode::INVALID_SPLICE : ErrorCode::READER_ERROR, $exception->getErrorCode());
            }
        }

        $node = $this->compilerFacade->parseNext($this->compilerFacade->lexString('`(foo ~a)'));
        self::assertInstanceOf(NodeInterface::class, $node);
        self::assertTrue($reader->read($node)->getAst()->equals($this->read('`(foo ~a)')));
    }

    public function test_quasiquote1(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create(Symbol::NAME_QUOTE), 1, 1, 1, 8),
                $this->loc(Symbol::create(Symbol::NAME_UNQUOTE), 1, 1, 1, 8),
            ]), 1, 0, 1, 8),
            $this->read(sprintf('`%s', Symbol::NAME_UNQUOTE)),
        );
    }

    public function test_quasiquote2(): void
    {
        self::assertEquals(
            $this->loc(Phel::list([
                $this->loc(Symbol::create(Symbol::NAME_QUOTE), 1, 1, 1, 2),
                $this->loc(Symbol::create('a'), 1, 1, 1, 2),
            ]), 1, 0, 1, 2),
            $this->read('`a'),
        );
    }

    public function test_quasiquote3(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo)) (phel.core/list bar)))', true);
        $l2 = $this->read('`(foo ~bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote4(): void
    {
        $l1 = $this->read("'a", true);
        $l2 = $this->read('``~a', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote5(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo)) bar))', true);
        $l2 = $this->read('`(foo ~@bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote6(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list foo) bar))', true);
        $l2 = $this->read('`(~foo ~@bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote7(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat foo bar))', true);
        $l2 = $this->read('`(~@foo ~@bar)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote8(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat foo bar (phel.core/list 1) (phel.core/list "string") (phel.core/list :keyword) (phel.core/list true) (phel.core/list nil)))', true);
        $l2 = $this->read('`(~@foo ~@bar 1 "string" :keyword true nil)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_with_tilde_unquote(): void
    {
        $comma = $this->read('`(foo ~bar)', true);
        $tilde = $this->read('`(foo ~bar)', true);
        self::assertTrue($comma->equals($tilde));
    }

    public function test_quasiquote_with_tilde_unquote_splicing(): void
    {
        $comma = $this->read('`(foo ~@bar)', true);
        $tilde = $this->read('`(foo ~@bar)', true);
        self::assertTrue($comma->equals($tilde));
    }

    public function test_quasiquote_map_with_tilde_quote_unquote(): void
    {
        $comma = $this->read("`{:actual ~'error}", true);
        $tilde = $this->read("`{:actual ~'error}", true);
        self::assertTrue($comma->equals($tilde));
    }

    public function test_quasiquote_map_matches_issue_1201_shape(): void
    {
        // Faithful reproduction of the `success-opts#` map from issue #1201:
        // a quasiquoted map containing multiple `'~x` entries plus a `~'sym`.
        // The original bug surfaced as "Maps must have an even number of
        // parameters" because the lexer did not recognise `~` as unquote.
        $tildeSrc = "`{:type :pass :message '~msg :expected '~form :actual ~'error}";

        // Reading it at all is the assertion: the bug raised on read.
        self::assertNotNull($this->read($tildeSrc, true));
    }

    public function test_quasiquote_auto_gensym(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote bar__2))))', true);
        $l2 = $this->read('`(foo# bar#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_cached_value(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote foo__1))))', true);
        $l2 = $this->read('`(foo# foo#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_mixed_values(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote bar__2)) (phel.core/list (quote foo__1))))', true);
        $l2 = $this->read('`(foo# bar# foo#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_hash_suffix(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote bar__2))))', true);
        $l2 = $this->read('`(foo# bar#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_auto_gensym_hash_suffix_cached_value(): void
    {
        $l1 = $this->read('(apply phel.core/list (phel.core/concat (phel.core/list (quote foo__1)) (phel.core/list (quote foo__1))))', true);
        $l2 = $this->read('`(foo# foo#)', true);
        self::assertTrue($l1->equals($l2));
    }

    public function test_quasiquote_hash_auto_gensym_does_not_emit_deprecation(): void
    {
        // Syntax deprecations are opt-in (`--warn-deprecations`).
        DeprecationWarnings::enable();

        $warning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$warning): bool {
            $warning = $errstr;
            return true;
        }, E_USER_DEPRECATED);

        try {
            $this->read('`(foo#)', true);
        } finally {
            restore_error_handler();
        }

        self::assertNull($warning);
    }
}
