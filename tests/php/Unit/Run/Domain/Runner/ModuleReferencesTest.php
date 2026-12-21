<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\Runner;

use Phel\Run\Domain\Runner\ModuleReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleReferencesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function sources(): iterable
    {
        yield 'qualified call' => ['(phel.json/encode x)', ['phel.json'], ['phel.json']];
        yield 'nested module' => ['(phel.test.selector/match? x)', ['phel.test.selector'], ['phel.test.selector']];
        yield 'legacy separator' => ['(phel\\json/encode x)', ['phel.json'], ['phel.json']];
        yield 'clojure name' => ['(clojure.string/trim s)', ['phel.string'], ['phel.string']];
        yield 'clojure name without a module of its own' => ['(clojure.set/union a b)', ['phel.core'], ['phel.core']];
        yield 'bare name' => ["(find-ns 'phel.walk)", ['phel.walk'], []];
        yield 'end of a sentence' => ['; see phel.walk.', ['phel.walk'], []];
        yield 'part of another name' => ['(my.phel.json/x) (my-phel.json/x) phelx.json/y', [], []];
    }

    /**
     * @param list<string> $mentioned
     * @param list<string> $called
     */
    #[DataProvider('sources')]
    public function test_it_finds_the_modules_a_source_names(string $source, array $mentioned, array $called): void
    {
        self::assertSame($mentioned, ModuleReferences::mentionedIn($source));
        self::assertSame($called, ModuleReferences::calledIn($source));
    }
}
