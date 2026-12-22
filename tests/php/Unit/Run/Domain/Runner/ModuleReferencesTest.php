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
        yield 'legacy separator in a string' => ['(ns-publics "phel\\\\walk")', ['phel.walk'], []];
        yield 'underscore, in the name or as PHP spells a dash' => ['(phel.http_client/get url)', ['phel.http_client', 'phel.http-client'], ['phel.http_client', 'phel.http-client']];
        yield 'after an invalid byte' => ["; caf\xE9\n(phel.walk/postwalk f x)", ['phel.walk'], ['phel.walk']];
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

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function loaders(): iterable
    {
        yield 'eval' => ['(eval form)', true, true];
        yield 'eval as a value' => ['(map eval forms)', true, true];
        yield 'eval of the REPL module' => ['(phel.repl/eval-str "1")', true, true];
        yield 'compile' => ['(compile form)', true, true];
        yield 'a method of the PHP API' => ['(.eval facade code)', true, true];
        yield 'a file through the PHP API' => ['(.evalFile facade file)', true, true];
        yield 'a facade of the PHP API' => ['(.compileForm (new Phel.Compiler.CompilerFacade) form)', true, true];
        yield 'an import of one' => ['(:use Phel\Shared\Facade\RunFacadeInterface)', true, true];
        yield 'a program' => ['(Phel/run dir "app.main")', true, true];
        yield 'a file' => ['(load-file "fixtures/a.phel")', true, true];
        yield 'a string' => ['(load-string source)', true, true];
        yield 'a part of the namespace' => ['(load "core/numbers")', false, true];
        yield 'longer names' => ['(evaluate x) (my-eval x) (eval? x) (load-files x) (reload x) (load-config x) (compile-time x) (.evaluate x) (new App.MyRunFacade)', false, false];
    }

    #[DataProvider('loaders')]
    public function test_it_tells_when_code_is_loaded_that_nobody_read(string $source, bool $scanned, bool $elsewhere): void
    {
        self::assertSame($scanned, ModuleReferences::loadsUnseenCode($source, isScanned: true));
        self::assertSame($elsewhere, ModuleReferences::loadsUnseenCode($source, isScanned: false));
    }
}
