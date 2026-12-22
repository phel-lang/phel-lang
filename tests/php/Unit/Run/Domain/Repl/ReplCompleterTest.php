<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\Repl;

use Phel;
use Phel\Api\Application\ReplCompleter;
use Phel\Api\Domain\PhelFnLoaderInterface;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Lang\FnInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Api\CompletionResultTransfer;
use PHPUnit\Framework\TestCase;

final class ReplCompleterTest extends TestCase
{
    private ReplCompleter $completer;

    public static function tearDownAfterClass(): void
    {
        Phel::clear();
    }

    protected function setUp(): void
    {
        Phel::clear();

        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $this->completer = new ReplCompleter($phelFnLoader);
    }

    public function test_empty_input_returns_nothing(): void
    {
        self::assertSame([], $this->completer->complete(''));
    }

    public function test_phel_function_completion(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel.core', 'myfn', $fn);

        self::assertSame(['myfn'], $this->completer->complete('my'));
    }

    public function test_php_function_completion(): void
    {
        $matches = $this->completer->complete('php/strl');

        self::assertContains('php/strlen', $matches);
    }

    public function test_php_class_completion(): void
    {
        $matches = $this->completer->complete('php/DateT');

        self::assertContains('php/DateTime', $matches);
    }

    public function test_php_superglobal_completion(): void
    {
        $matches = $this->completer->complete('php/$_S');

        self::assertSame(['php/$_SERVER', 'php/$_SESSION'], $matches);
    }

    public function test_php_superglobal_completion_carries_its_type(): void
    {
        $results = $this->completer->completeWithTypes('php/$GLOB');
        $globals = array_find($results, static fn($result): bool => $result->candidate === 'php/$GLOBALS');

        self::assertInstanceOf(CompletionResultTransfer::class, $globals);
        self::assertSame('php-variable', $globals->type);
    }

    public function test_qualified_completion_names_a_namespace_with_a_dash_by_its_source_name(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel.http_client', 'get', $fn);

        self::assertSame(['phel.http-client/get'], $this->completer->complete('phel.http-client/g'));
    }

    public function test_qualified_completion_keeps_the_underscore_of_a_user_namespace(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('my_app', 'ping', $fn);

        self::assertSame(['my_app/ping'], $this->completer->complete('my_app/p'));
    }

    public function test_alias_based_completion(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel\\html', 'html', $fn);
        Phel::addDefinition('phel\\html', 'div', $fn);

        $globalEnv = new GlobalEnvironment();
        $globalEnv->setNs('user');
        $globalEnv->addRequireAlias(
            'user',
            Symbol::create('h'),
            Symbol::create('phel\\html'),
        );

        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter($phelFnLoader, [], $globalEnv);

        $matches = $completer->complete('h/ht');

        self::assertContains('h/html', $matches);
        self::assertNotContains('h/div', $matches);
    }

    public function test_referred_symbol_completion(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel\\html', 'html', $fn);

        $globalEnv = new GlobalEnvironment();
        $globalEnv->setNs('user');
        $globalEnv->addRefer(
            'user',
            Symbol::create('html'),
            Symbol::create('phel\\html'),
        );

        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter($phelFnLoader, [], $globalEnv);

        $matches = $completer->complete('htm');

        self::assertContains('html', $matches);
    }

    public function test_the_current_namespace_completes_its_own_names(): void
    {
        $globalEnv = new GlobalEnvironment();
        $globalEnv->setNs('my-app.core');
        $globalEnv->addRefer('my-app.core', Symbol::create('own'), Symbol::create('other'));
        Phel::addDefinition('other', 'own', 'imported');
        Phel::addDefinition('my_app.core', 'own', self::createStub(FnInterface::class));
        Phel::addDefinition('elsewhere', 'owner', 1);

        $results = new ReplCompleter(self::createStub(PhelFnLoaderInterface::class), globalEnvironment: $globalEnv)->completeWithTypes('ow');

        self::assertEquals([new CompletionResultTransfer('own', 'function')], $results);
    }

    public function test_a_prompt_offers_its_names_in_each_namespace(): void
    {
        $globalEnv = new GlobalEnvironment();
        $globalEnv->setNs('my-app.core');
        $completer = new ReplCompleter(self::createStub(PhelFnLoaderInterface::class), globalEnvironment: $globalEnv);
        Phel::addDefinition('phel.repl', 'source', self::createStub(FnInterface::class));

        self::assertSame([], $completer->complete('sour'));

        Phel::addDefinition('phel.core', '*repl-mode*', true);
        self::assertSame(['source'], $completer->complete('sour'));

        Phel::addDefinition('my_app.core', 'source', 1);
        self::assertEquals([new CompletionResultTransfer('source', 'var')], $completer->completeWithTypes('sour'));
    }

    public function test_empty_input_returns_nothing_with_types(): void
    {
        self::assertSame([], $this->completer->completeWithTypes(''));
    }

    public function test_function_has_function_type(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel.core', 'myfn', $fn);

        $results = $this->completer->completeWithTypes('my');

        self::assertCount(1, $results);
        self::assertInstanceOf(CompletionResultTransfer::class, $results[0]);
        self::assertSame('myfn', $results[0]->candidate);
        self::assertSame('function', $results[0]->type);
    }

    public function test_macro_has_macro_type(): void
    {
        $fn = self::createStub(FnInterface::class);
        $meta = Phel::map(Keyword::create('macro'), true);
        Phel::addDefinition('phel.core', 'my-macro', $fn, $meta);

        $results = $this->completer->completeWithTypes('my-mac');

        self::assertCount(1, $results);
        self::assertSame('my-macro', $results[0]->candidate);
        self::assertSame('macro', $results[0]->type);
    }

    public function test_var_has_var_type(): void
    {
        Phel::addDefinition('phel.core', 'my-var', 42);

        $results = $this->completer->completeWithTypes('my-va');

        self::assertCount(1, $results);
        self::assertSame('my-var', $results[0]->candidate);
        self::assertSame('var', $results[0]->type);
    }

    public function test_keyword_has_keyword_type(): void
    {
        Phel::addDefinition('phel.core', 'my-kw', Keyword::create('test'));

        $results = $this->completer->completeWithTypes('my-kw');

        self::assertCount(1, $results);
        self::assertSame('my-kw', $results[0]->candidate);
        self::assertSame('keyword', $results[0]->type);
    }

    public function test_php_function_has_php_function_type(): void
    {
        $results = $this->completer->completeWithTypes('php/strl');
        $strlen = array_find($results, static fn($result): bool => $result->candidate === 'php/strlen');

        self::assertNotNull($strlen);
        self::assertSame('php-function', $strlen->type);
    }

    public function test_php_class_has_class_type(): void
    {
        $results = $this->completer->completeWithTypes('php/DateT');
        $dateTime = array_find($results, static fn($result): bool => $result->candidate === 'php/DateTime');

        self::assertNotNull($dateTime);
        self::assertSame('class', $dateTime->type);
    }

    public function test_alias_completion_has_type(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel\\html', 'html', $fn);

        $globalEnv = new GlobalEnvironment();
        $globalEnv->setNs('user');
        $globalEnv->addRequireAlias(
            'user',
            Symbol::create('h'),
            Symbol::create('phel\\html'),
        );

        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter($phelFnLoader, [], $globalEnv);

        $results = $completer->completeWithTypes('h/ht');

        self::assertCount(1, $results);
        self::assertSame('h/html', $results[0]->candidate);
        self::assertSame('function', $results[0]->type);
    }

    public function test_referred_symbol_has_type(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel\\html', 'html', $fn);

        $globalEnv = new GlobalEnvironment();
        $globalEnv->setNs('user');
        $globalEnv->addRefer(
            'user',
            Symbol::create('html'),
            Symbol::create('phel\\html'),
        );

        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter($phelFnLoader, [], $globalEnv);

        $results = $completer->completeWithTypes('htm');

        self::assertCount(1, $results);
        self::assertSame('html', $results[0]->candidate);
        self::assertSame('function', $results[0]->type);
    }

    public function test_complete_still_returns_strings(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel.core', 'myfn', $fn);

        $results = $this->completer->complete('my');

        self::assertSame(['myfn'], $results);
        self::assertContainsOnlyString($results);
    }

    public function test_special_forms_are_completed(): void
    {
        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter(
            $phelFnLoader,
            [],
            null,
            null,
            ['def', 'defn', 'defmacro', 'let', 'if'],
        );

        $matches = $completer->complete('def');

        self::assertContains('def', $matches);
        self::assertContains('defn', $matches);
        self::assertContains('defmacro', $matches);
        self::assertNotContains('let', $matches);
    }

    public function test_special_form_has_special_form_type(): void
    {
        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter($phelFnLoader, [], null, null, ['recur']);

        $results = $completer->completeWithTypes('rec');

        self::assertCount(1, $results);
        self::assertSame('recur', $results[0]->candidate);
        self::assertSame('special-form', $results[0]->type);
    }

    public function test_registry_definition_wins_over_native_symbol_type(): void
    {
        // A real def shadowing a native name keeps its richer registry type.
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel.core', 'apply', $fn);

        $phelFnLoader = self::createStub(PhelFnLoaderInterface::class);
        $completer = new ReplCompleter($phelFnLoader, [], null, null, ['apply']);

        $results = $completer->completeWithTypes('app');
        $apply = array_find($results, static fn($r): bool => $r->candidate === 'apply');

        self::assertNotNull($apply);
        self::assertSame('function', $apply->type);
    }

    public function test_qualified_function_in_non_core_namespace(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel\\string', 'join', $fn);

        $results = $this->completer->completeWithTypes('phel\\string\\jo');

        self::assertCount(1, $results);
        self::assertSame('phel.string/join', $results[0]->candidate);
        self::assertSame('function', $results[0]->type);
    }

    public function test_a_qualified_name_completes_with_a_slash_however_it_is_typed(): void
    {
        $fn = self::createStub(FnInterface::class);
        Phel::addDefinition('phel.string', 'upper-case', $fn);

        self::assertSame(['phel.string/upper-case'], $this->completer->complete('phel.string/upp'));
        self::assertSame(['phel.string/upper-case'], $this->completer->complete('phel.string\\upp'));
        self::assertSame(['phel.string/upper-case'], $this->completer->complete('phel.str'));
    }
}
