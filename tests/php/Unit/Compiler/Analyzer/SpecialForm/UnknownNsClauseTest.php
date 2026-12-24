<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\ReferCheckScope;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\UnknownNsClause;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use PhelTest\Support\CapturesCompilerWarningsTrait;
use PHPUnit\Framework\TestCase;

final class UnknownNsClauseTest extends TestCase
{
    use CapturesCompilerWarningsTrait;

    protected function setUp(): void
    {
        $this->startCapturingCompilerWarnings();
    }

    protected function tearDown(): void
    {
        $this->stopCapturingCompilerWarnings();
    }

    public function test_a_clause_without_its_colon(): void
    {
        UnknownNsClause::report($this->clause([Symbol::create('require'), Symbol::create('app.calc')]));

        self::assertSame(
            ['(require ...) in the ns form does nothing (at /app/main.phel:2). Write (:require ...), with a colon.'],
            $this->capturedCompilerWarnings(),
        );
    }

    public function test_an_empty_list(): void
    {
        UnknownNsClause::report($this->clause([]));

        self::assertSame(
            ['A list in the ns form does nothing (at /app/main.phel:2). A clause starts with :require, :use or :refer-clojure.'],
            $this->capturedCompilerWarnings(),
        );
    }

    public function test_a_scan_of_the_ns_form_leaves_the_warning_to_the_compile(): void
    {
        ReferCheckScope::without(fn() => UnknownNsClause::report($this->clause([Symbol::create('use')])));

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    public function test_a_comment_is_meant_to_do_nothing(): void
    {
        UnknownNsClause::report($this->clause([Symbol::create('comment'), 1]));

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    public function test_an_unknown_keyword_is_an_error(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Unexpected keyword import encountered');

        UnknownNsClause::report($this->clause([Keyword::create('import')]));
    }

    /**
     * @param list<mixed> $parts
     *
     * @return PersistentListInterface<mixed>
     */
    private function clause(array $parts): PersistentListInterface
    {
        return Phel::list($parts)->setStartLocation(new SourceLocation('/app/main.phel', 2, 2));
    }
}
