<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Exception;
use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\InvokeSymbol;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;
use PHPUnit\Framework\TestCase;

final class InvokeSymbolTest extends TestCase
{
    private AnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        Phel::clear();
        $env = new GlobalEnvironment();
        $env->addDefinition('user', Symbol::create('my-global-fn'));
        Phel::addDefinition(
            'user',
            'my-global-fn',
            static fn($a, $b): int => $a + $b,
            Phel::map('min-arity', 2, 'is-variadic', false),
        );

        $env->addDefinition('user', Symbol::create('my-variadic-fn'));
        Phel::addDefinition(
            'user',
            'my-variadic-fn',
            static fn($a, ...$rest): int => $a,
            Phel::map('min-arity', 1, 'is-variadic', true),
        );

        $env->addDefinition('user', Symbol::create('my-bounded-fn'));
        Phel::addDefinition(
            'user',
            'my-bounded-fn',
            static fn($a, $b = null): int => $a,
            Phel::map('min-arity', 1, 'is-variadic', false, 'max-arity', 2),
        );

        // Macros receive `&form` and `&env` as the first two implicit args.
        $env->addDefinition('user', Symbol::create('my-macro'));
        Phel::addDefinition(
            'user',
            'my-macro',
            static fn($form, $envMap, $a) => $a,
            Phel::map(Keyword::create('macro'), true),
        );

        $env->addDefinition('user', Symbol::create('my-one-arg-macro'));
        Phel::addDefinition(
            'user',
            'my-one-arg-macro',
            static fn($form, $envMap, $a): never => throw new Exception('expanded'),
            Phel::map(Keyword::create('macro'), true, 'min-arity', 1, 'is-variadic', false),
        );

        $env->addDefinition('user', Symbol::create('my-failed-macro'));
        Phel::addDefinition(
            'user',
            'my-failed-macro',
            static fn($form, $envMap, $a): never => throw new Exception('my-failed-macro message'),
            Phel::map(Keyword::create('macro'), true),
        );

        $env->addDefinition('user', Symbol::create('my-inline-fn'));
        Phel::addDefinition(
            'user',
            'my-inline-fn',
            static fn($a): int => 1,
            Phel::map(
                Keyword::create('inline'),
                static fn($a): int => 2,
            ),
        );

        $env->addDefinition('user', Symbol::create('my-inline-fn-with-arity'));
        Phel::addDefinition(
            'user',
            'my-inline-fn-with-arity',
            static fn($a, $b): int => 1,
            Phel::map(
                Keyword::create('inline'),
                static fn($a, $b): int => 2,
                Keyword::create('inline-arity'),
                static fn($n): bool => $n === 2,
            ),
        );

        $this->analyzer = new Analyzer($env);
    }

    public function test_quoted_symbol_in_call_position_is_callable(): void
    {
        // Symbols implement FnInterface (look themselves up in collections),
        // so a quoted-symbol call head must be accepted by the analyzer.
        $list = Phel::list([
            Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Symbol::create('foobar'),
            ]),
        ]);

        $node = new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertNotNull($node);
    }

    public function test_integer_literal_in_call_position_raises_phel011(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Value 42 of type int is not callable.');

        new InvokeSymbol($this->analyzer)->analyze(Phel::list([42]), NodeEnvironment::empty());
    }

    public function test_string_literal_in_call_position_raises_phel011(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Value "foo" of type string is not callable.');

        new InvokeSymbol($this->analyzer)->analyze(Phel::list(['foo']), NodeEnvironment::empty());
    }

    public function test_nil_in_call_position_raises_phel011(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Value nil of type null is not callable.');

        new InvokeSymbol($this->analyzer)->analyze(Phel::list([null]), NodeEnvironment::empty());
    }

    public function test_not_enough_args_provided_then_error(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to function "user/my-global-fn". Got: 1. Expected: 2');

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-global-fn'),
            '1arg',
        ]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_too_many_args_to_single_arity_fn_then_error(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to function "user/my-global-fn". Got: 3. Expected: 2');

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-global-fn'),
            '1arg',
            '2arg',
            '3arg',
        ]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_a_def_only_the_analyzer_knows_is_arity_checked(): void
    {
        $name = Symbol::create('analyzed-only-fn');
        $this->analyzer->addDefinition('user', $name);
        $this->analyzer->setCompileTimeMeta('user', $name, Phel::map('min-arity', 1, 'is-variadic', false));

        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to function "user/analyzed-only-fn". Got: 2. Expected: 1');

        $list = Phel::list([Symbol::createForNamespace('user', 'analyzed-only-fn'), '1arg', '2arg']);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_a_rebindable_fn_is_not_arity_checked(): void
    {
        foreach (['dynamic', 'redef'] as $flag) {
            $name = Symbol::create('rebindable-' . $flag);
            $this->analyzer->addDefinition('user', $name);
            $this->analyzer->setCompileTimeMeta(
                'user',
                $name,
                Phel::map('min-arity', 1, 'is-variadic', false, Keyword::create($flag), true),
            );

            $list = Phel::list([Symbol::createForNamespace('user', 'rebindable-' . $flag), '1arg', '2arg']);

            $node = new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

            self::assertInstanceOf(CallNode::class, $node);
            self::assertCount(2, $node->getArguments());
        }
    }

    public function test_variadic_fn_accepts_any_count_above_min_arity(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-variadic-fn'),
            '1arg',
            '2arg',
            '3arg',
        ]);

        $node = new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertInstanceOf(CallNode::class, $node);
        self::assertCount(3, $node->getArguments());
    }

    public function test_variadic_function_error_message(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to function "user/my-variadic-fn". Got: 0. Expected: at least 1');

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-variadic-fn'),
        ]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_bounded_function_too_few_args(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to function "user/my-bounded-fn". Got: 0. Expected: 1 or 2');

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-bounded-fn'),
        ]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_bounded_function_too_many_args(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to function "user/my-bounded-fn". Got: 3. Expected: 1 or 2');

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-bounded-fn'),
            '1arg',
            '2arg',
            '3arg',
        ]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_valid_enough_args_provided(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-global-fn'),
            '1arg',
            '2arg',
        ]);

        $node = new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertInstanceOf(CallNode::class, $node);
        self::assertCount(2, $node->getArguments());
    }

    public function test_invoke_without_arguments(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('php', '+'),
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        $this->assertEquals(
            new CallNode(
                $env,
                new PhpVarNode($env->withExpressionContext()->withDisallowRecurFrame(), '+'),
                [],
            ),
            $node,
        );
    }

    public function test_invoke_with_one_arguments(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('php', '+'),
            1,
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        $this->assertEquals(
            new CallNode(
                $env,
                new PhpVarNode($env->withExpressionContext()->withDisallowRecurFrame(), '+'),
                [
                    new LiteralNode($env->withExpressionContext()->withDisallowRecurFrame(), 1),
                ],
            ),
            $node,
        );
    }

    public function test_macro_expand(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-macro'),
            Phel::vector([
                Phel::vector([1]),
            ]),
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        $this->assertEquals(
            new VectorNode(
                $env,
                [
                    new VectorNode(
                        $env->withExpressionContext()->withDisallowRecurFrame(),
                        [
                            new LiteralNode($env->withExpressionContext()->withDisallowRecurFrame()->withDisallowRecurFrame(), 1),
                        ],
                    ),

                ],
            ),
            $node,
        );
    }

    /**
     * A list the user wrote and passed to a macro keeps its own position when
     * the expansion hands it back; only forms the expansion synthesised are
     * stamped with the call site. Every `is` inside a `deftest` used to
     * report the `deftest` line because of this (#3228).
     */
    public function test_macro_expansion_keeps_the_location_of_a_list_argument(): void
    {
        $argument = Phel::list([Symbol::create('quote'), Phel::list([1, 2])])
            ->setStartLocation(new SourceLocation('t.phel', 7, 4))
            ->setEndLocation(new SourceLocation('t.phel', 7, 16));
        $call = Phel::list([Symbol::createForNamespace('user', 'my-macro'), $argument])
            ->setStartLocation(new SourceLocation('t.phel', 4, 0))
            ->setEndLocation(new SourceLocation('t.phel', 8, 1));

        $node = new InvokeSymbol($this->analyzer)->analyze($call, NodeEnvironment::empty());

        $start = $node->getStartSourceLocation();
        self::assertInstanceOf(SourceLocation::class, $start);
        self::assertSame(7, $start->getLine());
        self::assertSame(4, $start->getColumn());
        self::assertNull($start->getExpansionOrigin(), 'a form the user wrote is not an expansion product');
    }

    public function test_too_many_args_to_a_macro_fail_before_expansion(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to macro "user/my-one-arg-macro". Got: 2. Expected: 1');

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-one-arg-macro'),
            1,
            2,
        ]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_too_few_args_to_a_macro_do_not_count_form_and_env(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Wrong number of arguments to macro "user/my-one-arg-macro". Got: 0. Expected: 1');

        $list = Phel::list([Symbol::createForNamespace('user', 'my-one-arg-macro')]);

        new InvokeSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_macro_expand_failure(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-failed-macro'),
            Phel::vector([1]),
        ]);
        $env = NodeEnvironment::empty();

        try {
            new InvokeSymbol($this->analyzer)->analyze($list, $env);
            self::fail('Expected AnalyzerException to be thrown');
        } catch (AnalyzerException $analyzerException) {
            self::assertStringContainsString('Error in expanding macro "user/my-failed-macro"', $analyzerException->getMessage());
            self::assertStringContainsString('Expanding: (user/my-failed-macro [1])', $analyzerException->getMessage());
            self::assertStringContainsString('Cause: my-failed-macro message', $analyzerException->getMessage());
        }
    }

    public function test_macro_undefined_macro(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Cannot resolve symbol 'user/my-undefined-macro'");

        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-undefined-macro'),
            Phel::vector([1]),
        ]);
        $env = NodeEnvironment::empty();
        new InvokeSymbol($this->analyzer)->analyze($list, $env);
    }

    public function test_inline_expand(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-inline-fn'),
            'foo',
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        $this->assertEquals(
            new LiteralNode($env->withStatementContext(), 2),
            $node,
        );
    }

    public function test_inline_expand_with_arity_check(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-inline-fn-with-arity'),
            'foo', 'bar',
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        $this->assertEquals(
            new LiteralNode($env->withStatementContext(), 2),
            $node,
        );
    }

    public function test_inline_expand_with_arity_check_failed(): void
    {
        $list = Phel::list([
            Symbol::createForNamespace('user', 'my-inline-fn-with-arity'),
            'foo',
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        // Arity mismatch: the inline expansion is skipped and a normal call to
        // the global var is produced. The var meta carries the inline closures,
        // which cannot be compared by value (PHPUnit compares closures by
        // identity), so assert the structure instead of a full object equality.
        self::assertInstanceOf(CallNode::class, $node);

        $fn = $node->getFn();
        self::assertInstanceOf(GlobalVarNode::class, $fn);
        self::assertSame('user', $fn->getNamespace());
        self::assertEquals(Symbol::create('my-inline-fn-with-arity'), $fn->getName());

        self::assertEquals(
            [new LiteralNode($env->withExpressionContext()->withDisallowRecurFrame(), 'foo')],
            $node->getArguments(),
        );
    }

    public function test_macro_expand_with_hyphenated_namespace(): void
    {
        $ns = 'cli-skeleton\\macro-demo';
        $macroName = 'my-hyphen-macro';

        $this->analyzer->addDefinition($ns, Symbol::create($macroName));

        $mungedNs = new Munge()->encodeRegistryKey($ns);
        Phel::addDefinition(
            $mungedNs,
            $macroName,
            static fn($form, $envMap, $x) => $x,
            Phel::map(Keyword::create('macro'), true),
        );

        $list = Phel::list([
            Symbol::createForNamespace($ns, $macroName),
            'foo',
        ]);
        $env = NodeEnvironment::empty();
        $node = new InvokeSymbol($this->analyzer)->analyze($list, $env);

        $this->assertEquals(
            new LiteralNode($env->withStatementContext(), 'foo'),
            $node,
        );
    }
}
