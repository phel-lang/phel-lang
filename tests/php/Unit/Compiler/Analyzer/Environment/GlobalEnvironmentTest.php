<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\Environment;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\SourcePathNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Exceptions\DuplicateDefinitionException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\ReplConstants;
use PHPUnit\Framework\TestCase;

final class GlobalEnvironmentTest extends TestCase
{
    protected function setUp(): void
    {
        Phel::clear();
    }

    public function test_set_ns(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('foo');

        $this->assertSame('foo', $env->getNs());
    }

    public function test_add_definition(): void
    {
        $env = new GlobalEnvironment();
        $meta = Phel::map();
        $env->addDefinition('foo', Symbol::create('bar'));

        $this->assertTrue($env->hasDefinition('foo', Symbol::create('bar')));
        $this->assertFalse($env->hasDefinition('bar', Symbol::create('bar')));
        $this->assertEquals($meta, $env->getDefinition('foo', Symbol::create('bar')));
        $this->assertNotInstanceOf(PersistentMapInterface::class, $env->getDefinition('bar', Symbol::create('bar')));
    }

    public function test_require_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->addRequireAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $this->assertTrue($env->hasRequireAlias('foo', Symbol::create('b')));
        $this->assertFalse($env->hasRequireAlias('foo', Symbol::create('c')));
        $this->assertFalse($env->hasRequireAlias('foobar', Symbol::create('b')));
    }

    public function test_use_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->addUseAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $this->assertTrue($env->hasUseAlias('foo', Symbol::create('b')));
        $this->assertFalse($env->hasUseAlias('foo', Symbol::create('c')));
        $this->assertFalse($env->hasUseAlias('foobar', Symbol::create('b')));
    }

    public function test_resolve_dir(): void
    {
        $env = new GlobalEnvironment();
        $nodeEnv = NodeEnvironment::empty();
        $sym = Symbol::create('__DIR__');
        $sym->setStartLocation(new SourceLocation(__FILE__, 0, 0));

        $node = $env->resolve($sym, $nodeEnv);

        self::assertInstanceOf(SourcePathNode::class, $node);
        self::assertSame(__DIR__, $node->getValue());
        self::assertTrue($node->isDirectory());
        self::assertSame($sym->getStartLocation(), $node->getStartSourceLocation());
    }

    public function test_resolve_file(): void
    {
        $env = new GlobalEnvironment();
        $nodeEnv = NodeEnvironment::empty();
        $sym = Symbol::create('__FILE__');
        $sym->setStartLocation(new SourceLocation(__FILE__, 0, 0));

        $node = $env->resolve($sym, $nodeEnv);

        self::assertInstanceOf(SourcePathNode::class, $node);
        self::assertSame(__FILE__, $node->getValue());
        self::assertFalse($node->isDirectory());
        self::assertSame($sym->getStartLocation(), $node->getStartSourceLocation());
    }

    public function test_resolve_absolute_php_class(): void
    {
        $env = new GlobalEnvironment();
        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new PhpClassNameNode(
                $nodeEnv,
                Symbol::create('\\Exception'),
            ),
            $env->resolve(Symbol::create('\\Exception'), $nodeEnv),
        );
    }

    public function test_resolve_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('foo');
        $env->addUseAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new PhpClassNameNode(
                $nodeEnv,
                Symbol::create('bar'),
            ),
            $env->resolve(Symbol::create('b'), $nodeEnv),
        );
    }

    public function test_resolve_refer_definition(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('foo', Symbol::create('x'));
        $env->setNs('bar');
        $env->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new GlobalVarNode(
                $nodeEnv,
                'foo',
                Symbol::create('x'),
                Phel::map(),
            ),
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_private_definition_from_refer(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('foo', Symbol::create('x'));
        Phel::addDefinition(
            'foo',
            'x',
            null,
            Phel::map(Keyword::create('private'), true),
        );
        $env->setNs('bar');
        $env->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertNotInstanceOf(
            AbstractNode::class,
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_definition_in_same_ns(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('bar');
        $env->addDefinition('bar', Symbol::create('x'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new GlobalVarNode(
                $nodeEnv,
                'bar',
                Symbol::create('x'),
                Phel::map(),
            ),
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_interface_in_same_ns(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('bar');
        $env->addInterface('bar', Symbol::create('x'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new PhpClassNameNode(
                $nodeEnv,
                Symbol::createForNamespace('bar', 'x'),
            ),
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_definition_in_phel_core(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('phel.core', Symbol::create('x'));
        $env->setNs('bar');

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new GlobalVarNode(
                $nodeEnv,
                'phel.core',
                Symbol::create('x'),
                Phel::map(),
            ),
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_private_definition_in_phel_core(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('phel.core', Symbol::create('x'));
        Phel::addDefinition('phel.core', 'x', null, Phel::map(Keyword::create('private'), true));
        $env->setNs('bar');
        $nodeEnv = NodeEnvironment::empty();

        $this->assertNotInstanceOf(
            AbstractNode::class,
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_interface_in_phel_core(): void
    {
        $env = new GlobalEnvironment();
        $env->addInterface('phel.core', Symbol::create('x'));
        $env->setNs('bar');

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new PhpClassNameNode(
                $nodeEnv,
                Symbol::createForNamespace('phel.core', 'x'),
            ),
            $env->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_can_not_resolve_symbol_without_alias(): void
    {
        $env = new GlobalEnvironment();
        $this->assertNotInstanceOf(
            AbstractNode::class,
            $env->resolve(Symbol::create('foo'), NodeEnvironment::empty()),
        );
    }

    public function test_resolve_absolute_definition_name(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('bar', Symbol::create('x'));
        $env->setNs('foo');

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new GlobalVarNode(
                $nodeEnv,
                'bar',
                Symbol::create('x'),
                Phel::map(),
            ),
            $env->resolve(Symbol::createForNamespace('bar', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_absolute_definition_from_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('bar', Symbol::create('x'));
        $env->setNs('foo');
        $env->addRequireAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new GlobalVarNode(
                $nodeEnv,
                'bar',
                Symbol::create('x'),
                Phel::map(),
            ),
            $env->resolve(Symbol::createForNamespace('b', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_private_absolute_definition_name(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('bar', Symbol::create('x'));
        Phel::addDefinition('bar', 'x', null, Phel::map(Keyword::create('private'), true));
        $env->setNs('foo');
        $nodeEnv = NodeEnvironment::empty();

        $this->assertNotInstanceOf(
            AbstractNode::class,
            $env->resolve(Symbol::createForNamespace('bar', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_absolute_interface_name(): void
    {
        $env = new GlobalEnvironment();
        $env->addInterface('bar', Symbol::create('x'));
        $env->setNs('foo');

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new PhpClassNameNode(
                $nodeEnv,
                Symbol::createForNamespace('bar', 'x'),
            ),
            $env->resolve(Symbol::createForNamespace('bar', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_interface_from_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->addInterface('bar', Symbol::create('x'));
        $env->setNs('foo');
        $env->addRequireAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            new PhpClassNameNode(
                $nodeEnv,
                Symbol::createForNamespace('bar', 'x'),
            ),
            $env->resolve(Symbol::createForNamespace('b', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_as_symbol(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('bar');
        $env->addDefinition('bar', Symbol::create('x'));

        $nodeEnv = NodeEnvironment::empty();

        $this->assertEquals(
            Symbol::createForNamespace('bar', 'x'),
            $env->resolveAsSymbol(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_as_symbol_not_existing(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('bar');

        $nodeEnv = NodeEnvironment::empty();

        $this->assertNotInstanceOf(
            Symbol::class,
            $env->resolveAsSymbol(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_get_refers_returns_empty_array_for_unknown_namespace(): void
    {
        $env = new GlobalEnvironment();

        $this->assertSame([], $env->getRefers('unknown'));
    }

    public function test_get_refers_returns_added_refers(): void
    {
        $env = new GlobalEnvironment();
        $env->addRefer('foo', Symbol::create('x'), Symbol::create('bar'));
        $env->addRefer('foo', Symbol::create('y'), Symbol::create('baz'));

        $refers = $env->getRefers('foo');

        $this->assertCount(2, $refers);
        $this->assertSame('bar', $refers['x']->getName());
        $this->assertSame('baz', $refers['y']->getName());
    }

    public function test_get_require_aliases_returns_empty_array_for_unknown_namespace(): void
    {
        $env = new GlobalEnvironment();

        $this->assertSame([], $env->getRequireAliases('unknown'));
    }

    public function test_get_require_aliases_returns_added_aliases(): void
    {
        $env = new GlobalEnvironment();
        $env->addRequireAlias('foo', Symbol::create('b'), Symbol::create('bar'));
        $env->addRequireAlias('foo', Symbol::create('z'), Symbol::create('baz'));

        $aliases = $env->getRequireAliases('foo');

        $this->assertCount(2, $aliases);
        $this->assertSame('bar', $aliases['b']->getName());
        $this->assertSame('baz', $aliases['z']->getName());
    }

    public function test_get_use_aliases_returns_empty_array_for_unknown_namespace(): void
    {
        $env = new GlobalEnvironment();

        $this->assertSame([], $env->getUseAliases('unknown'));
    }

    public function test_get_use_aliases_returns_added_aliases(): void
    {
        $env = new GlobalEnvironment();
        $env->addUseAlias('foo', Symbol::create('b'), Symbol::create('bar'));
        $env->addUseAlias('foo', Symbol::create('z'), Symbol::create('baz'));

        $aliases = $env->getUseAliases('foo');

        $this->assertCount(2, $aliases);
        $this->assertSame('bar', $aliases['b']->getName());
        $this->assertSame('baz', $aliases['z']->getName());
    }

    public function test_get_refers_does_not_leak_across_namespaces(): void
    {
        $env = new GlobalEnvironment();
        $env->addRefer('foo', Symbol::create('x'), Symbol::create('bar'));

        $this->assertSame([], $env->getRefers('other'));
    }

    public function test_has_definition_with_hyphenated_namespace(): void
    {
        $env = new GlobalEnvironment();
        $sym = Symbol::create('m');
        $env->addDefinition('foo-bar', $sym);
        Phel::addDefinition('foo_bar', 'm', null);

        self::assertTrue($env->hasDefinition('foo-bar', $sym));
        self::assertNull($env->getDefinition('foo-bar', Symbol::create('other')));
    }

    public function test_runtime_nil_definition_resolves_without_an_analyzer_registration(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('from-file');

        $symbol = Symbol::create('later');
        $meta = Phel::map(Keyword::create('doc'), 'Forward declaration');
        Phel::addDefinition('from_file', 'later', null, $meta);

        self::assertTrue($env->hasDefinition('from-file', $symbol));
        self::assertSame($meta, $env->getDefinition('from-file', $symbol));
        self::assertInstanceOf(GlobalVarNode::class, $env->resolve($symbol, NodeEnvironment::empty()));
        self::assertFalse($env->hasDefinition('from-file', Symbol::create('missing')));
        self::assertNull($env->getDefinition('from-file', Symbol::create('missing')));
    }

    public function test_the_definition_that_ran_has_its_own_types_and_an_analysis_those_of_the_source(): void
    {
        $env = new GlobalEnvironment();
        $name = Symbol::create('f');
        $types = Keyword::create('param-tags');
        $env->addDefinition('app', $name);
        $env->setCompileTimeMeta('app', $name, Phel::map($types, 'of another branch'));
        Phel::addDefinition('app', 'f', null, Phel::map($types, 'of the branch that ran'));

        self::assertSame('of the branch that ran', $env->getDefinition('app', $name)?->find($types));

        $env->enterAnalysisMode();
        $env->setCompileTimeMeta('app', $name, Phel::map($types, 'of the edited source'));
        self::assertSame('of the edited source', $env->getDefinition('app', $name)?->find($types));
        $env->setCompileTimeMeta('app', $name, Phel::map());
        self::assertNull($env->getDefinition('app', $name)?->find($types));
        $env->leaveAnalysisMode();

        self::assertSame('of the branch that ran', $env->getDefinition('app', $name)?->find($types));
    }

    public function test_an_analysis_checks_against_the_newest_source_and_not_against_an_earlier_pass(): void
    {
        $env = new GlobalEnvironment();
        $name = Symbol::create('f');
        $arglists = Keyword::create('arglists');
        $env->addDefinition('app', $name);

        foreach ([1, 2] as $arity) {
            $env->enterAnalysisMode();
            $env->setCompileTimeMeta('app', $name, Phel::map($arglists, true, 'min-arity', $arity));
            self::assertSame($arity, $env->getDefinition('app', $name)?->find('min-arity'));
            $env->leaveAnalysisMode();
        }

        $env->enterAnalysisMode();
        $env->setCompileTimeMeta('app', $name, Phel::map($arglists, true, 'min-arity', 1));
        $env->setCompileTimeMeta('app', $name, Phel::map($arglists, true, 'min-arity', 2));
        self::assertNull($env->getDefinition('app', $name)?->find('min-arity'), 'two definitions in one pass');
        $env->leaveAnalysisMode();
    }

    public function test_add_duplicate_definition_points_at_the_redefinition_and_names_the_first_one(): void
    {
        $env = new GlobalEnvironment();
        $firstDefinition = Symbol::create('x');
        $firstDefinition->setStartLocation(new SourceLocation(__FILE__, 1, 0));

        $redefinition = Symbol::create('x');
        $redefinition->setStartLocation(new SourceLocation(__FILE__, 7, 4));
        $redefinition->setEndLocation(new SourceLocation(__FILE__, 7, 5));

        $env->addDefinition('foo', $firstDefinition);
        Phel::addDefinition('foo', 'x', 1);

        try {
            $env->addDefinition('foo', $redefinition);
            self::fail('Expected the redefinition of foo/x to be rejected');
        } catch (DuplicateDefinitionException $duplicateDefinitionException) {
            self::assertSame("Symbol 'x' is already bound in namespace 'foo'", $duplicateDefinitionException->getMessage());
            self::assertSame(ErrorCode::DUPLICATE_DEFINITION, $duplicateDefinitionException->getErrorCode());
            self::assertSame(7, $duplicateDefinitionException->getStartLocation()?->getLine());
            self::assertSame(7, $duplicateDefinitionException->getEndLocation()?->getLine());
            self::assertSame(
                'first defined at ' . __FILE__ . ':1',
                $duplicateDefinitionException->getRelatedLocationNote(),
            );
        }
    }

    public function test_add_duplicate_definition_of_an_unlocated_symbol_names_no_first_definition(): void
    {
        $env = new GlobalEnvironment();
        $sym = Symbol::create('x');

        $env->addDefinition('foo', $sym);
        Phel::addDefinition('foo', 'x', 1);

        try {
            $env->addDefinition('foo', $sym);
            self::fail('Expected the redefinition of foo/x to be rejected');
        } catch (DuplicateDefinitionException $duplicateDefinitionException) {
            self::assertNull($duplicateDefinitionException->getRelatedLocationNote());
        }
    }

    /**
     * `phel eval` and the nREPL server evaluate typed-in forms just like the
     * REPL prompt, so all three set `*interactive-mode*`. Gating on
     * `*repl-mode*` instead made only the prompt tolerate a re-definition
     * (#2896).
     */
    public function test_interactive_mode_allows_redefining_an_already_bound_symbol(): void
    {
        $env = new GlobalEnvironment();
        $sym = Symbol::create('x');

        $env->addDefinition('foo', $sym);
        Phel::addDefinition('foo', 'x', 1);
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);

        $env->addDefinition('foo', $sym);

        $this->assertTrue($env->hasDefinition('foo', $sym));
    }

    /**
     * `*repl-mode*` carries the `phel.repl` refer injection only. Leaving the
     * guard on it too is what kept `phel eval` broken, so a mode flip alone
     * must not reopen the guard.
     */
    public function test_repl_mode_alone_does_not_allow_redefining_an_already_bound_symbol(): void
    {
        $env = new GlobalEnvironment();
        $sym = Symbol::create('x');

        $env->addDefinition('foo', $sym);
        Phel::addDefinition('foo', 'x', 1);
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::REPL_MODE, true);

        $this->expectException(DuplicateDefinitionException::class);
        $this->expectExceptionMessage("Symbol 'x' is already bound in namespace 'foo'");

        $env->addDefinition('foo', $sym);
    }

    public function test_analysis_mode_allows_redefining_an_already_bound_symbol(): void
    {
        $env = new GlobalEnvironment();
        $sym = Symbol::create('x');

        $env->addDefinition('foo', $sym);
        Phel::addDefinition('foo', 'x', 1);

        $env->enterAnalysisMode();
        $env->addDefinition('foo', $sym);
        $env->leaveAnalysisMode();

        $this->assertTrue($env->hasDefinition('foo', $sym));
    }

    public function test_leaving_analysis_mode_restores_the_duplicate_definition_guard(): void
    {
        $env = new GlobalEnvironment();
        $sym = Symbol::create('x');

        $env->addDefinition('foo', $sym);
        Phel::addDefinition('foo', 'x', 1);

        $env->enterAnalysisMode();
        $env->leaveAnalysisMode();

        $this->expectException(DuplicateDefinitionException::class);
        $this->expectExceptionMessage("Symbol 'x' is already bound in namespace 'foo'");

        $env->addDefinition('foo', $sym);
    }

    public function test_analysis_mode_is_reentrant(): void
    {
        $env = new GlobalEnvironment();

        $env->enterAnalysisMode();
        $env->enterAnalysisMode();
        $env->leaveAnalysisMode();

        $this->assertTrue($env->isAnalysisMode());

        $env->leaveAnalysisMode();

        $this->assertFalse($env->isAnalysisMode());
    }

    public function test_rejected_namespaces_roll_back_at_the_outer_analysis_exit(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('original');

        $symbol = Symbol::create('value');

        $env->enterAnalysisMode();
        $env->setNs('rejected');
        $env->addDefinition('rejected', $symbol);
        $env->enterAnalysisMode();
        $env->rejectNamespace();
        $env->leaveAnalysisMode();
        $this->assertTrue($env->hasDefinition('rejected', $symbol));
        $this->assertSame('rejected', $env->getNs());

        $env->leaveAnalysisMode();
        $this->assertFalse($env->hasDefinition('rejected', $symbol));
        $this->assertSame('original', $env->getNs());

        $env->enterAnalysisMode();
        $env->addDefinition('valid', $symbol);
        $env->leaveAnalysisMode();
        $this->assertTrue($env->hasDefinition('valid', $symbol));
    }

    public function test_rejecting_a_namespace_outside_analysis_does_not_taint_the_next_pass(): void
    {
        $env = new GlobalEnvironment();
        $symbol = Symbol::create('value');

        $env->rejectNamespace();
        $env->enterAnalysisMode();
        $env->addDefinition('valid', $symbol);
        $env->leaveAnalysisMode();

        $this->assertTrue($env->hasDefinition('valid', $symbol));
    }

    public function test_interface_methods_round_trip(): void
    {
        $env = new GlobalEnvironment();
        $name = Symbol::create('IFoo');

        $this->assertNull($env->getInterfaceMethods('test-ns', $name));

        $env->setInterfaceMethods('test-ns', $name, ['do-it', 'undo-it']);

        $this->assertSame(['do-it', 'undo-it'], $env->getInterfaceMethods('test-ns', $name));
    }

    public function test_snapshot_captures_current_state(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('test-ns');
        $env->addDefinition('test-ns', Symbol::create('x'));
        $env->addRefer('test-ns', Symbol::create('y'), Symbol::create('other'));
        $env->addRequireAlias('test-ns', Symbol::create('a'), Symbol::create('alias-ns'));
        $env->addUseAlias('test-ns', Symbol::create('MyClass'), Symbol::create('\\Full\\MyClass'));
        $env->addInterface('test-ns', Symbol::create('IFoo'));

        $snapshot = $env->snapshot();

        $this->assertSame('test-ns', $snapshot['ns']);
        $this->assertArrayHasKey('test-ns', $snapshot['definitions']);
        $this->assertTrue($snapshot['definitions']['test-ns']['x']);
        $this->assertArrayHasKey('test-ns', $snapshot['refers']);
        $this->assertSame('other', $snapshot['refers']['test-ns']['y']->getName());
        $this->assertArrayHasKey('test-ns', $snapshot['requireAliases']);
        $this->assertSame('alias-ns', $snapshot['requireAliases']['test-ns']['a']->getName());
        $this->assertArrayHasKey('test-ns', $snapshot['useAliases']);
        $this->assertSame('\\Full\\MyClass', $snapshot['useAliases']['test-ns']['MyClass']->getName());
        $this->assertArrayHasKey('test-ns', $snapshot['interfaces']);
        $this->assertSame('IFoo', $snapshot['interfaces']['test-ns']['IFoo']->getName());
    }

    public function test_restore_rolls_back_namespace(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('original');

        $snapshot = $env->snapshot();

        $env->setNs('changed');
        $this->assertSame('changed', $env->getNs());

        $env->restore($snapshot);
        $this->assertSame('original', $env->getNs());
    }

    public function test_restore_rolls_back_added_definitions(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('test-ns');

        $snapshot = $env->snapshot();

        $env->addDefinition('test-ns', Symbol::create('new-def'));
        $this->assertTrue($env->hasDefinition('test-ns', Symbol::create('new-def')));

        $env->restore($snapshot);
        $this->assertFalse($env->hasDefinition('test-ns', Symbol::create('new-def')));
    }

    public function test_restore_rolls_back_added_require_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('test-ns');

        $snapshot = $env->snapshot();

        $env->addRequireAlias('test-ns', Symbol::create('a'), Symbol::create('alias-ns'));
        $this->assertTrue($env->hasRequireAlias('test-ns', Symbol::create('a')));

        $env->restore($snapshot);
        $this->assertFalse($env->hasRequireAlias('test-ns', Symbol::create('a')));
    }

    public function test_restore_rolls_back_added_use_alias(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('test-ns');

        $snapshot = $env->snapshot();

        $env->addUseAlias('test-ns', Symbol::create('MyClass'), Symbol::create('\\Full\\MyClass'));
        $this->assertTrue($env->hasUseAlias('test-ns', Symbol::create('MyClass')));

        $env->restore($snapshot);
        $this->assertFalse($env->hasUseAlias('test-ns', Symbol::create('MyClass')));
    }

    public function test_restore_rolls_back_added_refers(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('test-ns');

        $snapshot = $env->snapshot();

        $env->addRefer('test-ns', Symbol::create('y'), Symbol::create('other'));
        $this->assertCount(1, $env->getRefers('test-ns'));

        $env->restore($snapshot);
        $this->assertSame([], $env->getRefers('test-ns'));
    }

    public function test_restore_preserves_pre_existing_state(): void
    {
        $env = new GlobalEnvironment();
        $env->setNs('test-ns');
        $env->addDefinition('test-ns', Symbol::create('existing'));
        $env->addRequireAlias('test-ns', Symbol::create('b'), Symbol::create('bar'));

        $snapshot = $env->snapshot();

        $env->addDefinition('test-ns', Symbol::create('new-def'));
        $env->addRequireAlias('test-ns', Symbol::create('c'), Symbol::create('baz'));

        $env->restore($snapshot);

        $this->assertTrue($env->hasDefinition('test-ns', Symbol::create('existing')));
        $this->assertFalse($env->hasDefinition('test-ns', Symbol::create('new-def')));
        $this->assertTrue($env->hasRequireAlias('test-ns', Symbol::create('b')));
        $this->assertFalse($env->hasRequireAlias('test-ns', Symbol::create('c')));
    }

    public function test_def_fn_node_returns_null_when_unset(): void
    {
        $env = new GlobalEnvironment();

        $this->assertNotInstanceOf(FnNode::class, $env->getDefFnNode('user', Symbol::create('missing')));
    }

    public function test_set_and_get_def_fn_node(): void
    {
        $env = new GlobalEnvironment();
        $fnNode = new FnNode(
            NodeEnvironment::empty(),
            params: [Symbol::create('x')],
            body: PhpVarNode::withReturnContext('$x'),
            uses: [],
            isVariadic: false,
            recurs: false,
        );

        $env->setDefFnNode('user', Symbol::create('identity'), $fnNode);

        $this->assertSame($fnNode, $env->getDefFnNode('user', Symbol::create('identity')));
        $this->assertNotInstanceOf(FnNode::class, $env->getDefFnNode('user', Symbol::create('other')));
        $this->assertNotInstanceOf(FnNode::class, $env->getDefFnNode('other-ns', Symbol::create('identity')));
    }

    public function test_set_def_fn_node_overwrites_existing(): void
    {
        $env = new GlobalEnvironment();
        $first = new FnNode(
            NodeEnvironment::empty(),
            params: [],
            body: PhpVarNode::withReturnContext('$a'),
            uses: [],
            isVariadic: false,
            recurs: false,
        );
        $second = new FnNode(
            NodeEnvironment::empty(),
            params: [],
            body: PhpVarNode::withReturnContext('$b'),
            uses: [],
            isVariadic: false,
            recurs: false,
        );

        $env->setDefFnNode('user', Symbol::create('f'), $first);
        $env->setDefFnNode('user', Symbol::create('f'), $second);

        $this->assertSame($second, $env->getDefFnNode('user', Symbol::create('f')));
    }

    public function test_the_same_php_class_name_can_be_claimed_again(): void
    {
        $env = new GlobalEnvironment();
        $env->addPhpClass('app', Symbol::create('point'));
        $env->addPhpClass('app', Symbol::create('point'));

        self::assertEquals([Symbol::create('point')], $env->getPhpClasses('app'));
    }

    public function test_names_differing_only_in_case_live_in_different_namespaces(): void
    {
        $env = new GlobalEnvironment();
        $env->addPhpClass('app.a', Symbol::create('point'));
        $env->addPhpClass('app.b', Symbol::create('Point'));

        self::assertEquals([Symbol::create('point')], $env->getPhpClasses('app.a'));
        self::assertEquals([Symbol::create('Point')], $env->getPhpClasses('app.b'));
    }

    public function test_a_name_differing_only_in_case_cannot_claim_the_same_php_class(): void
    {
        $env = new GlobalEnvironment();
        $env->addPhpClass('app', Symbol::create('point'));

        try {
            $env->addPhpClass('app', Symbol::create('Point'));
            self::fail('Expected a duplicate PHP class to be rejected');
        } catch (DuplicateDefinitionException $duplicateDefinitionException) {
            self::assertSame("'point' and 'Point' compile to the same PHP class in namespace 'app'", $duplicateDefinitionException->getMessage());
            self::assertSame(ErrorCode::DUPLICATE_DEFINITION, $duplicateDefinitionException->getErrorCode());
        }
    }

    public function test_names_that_munge_to_the_same_php_class_are_rejected(): void
    {
        $env = new GlobalEnvironment();
        $env->addPhpClass('app', Symbol::create('my-point'));

        $this->expectException(DuplicateDefinitionException::class);
        $this->expectExceptionMessage("'my-point' and 'my_point' compile to the same PHP class in namespace 'app'");

        $env->addPhpClass('app', Symbol::create('my_point'));
    }

    public function test_analysis_mode_neither_claims_nor_checks_a_php_class(): void
    {
        $env = new GlobalEnvironment();
        $env->addPhpClass('app', Symbol::create('point'));
        $env->enterAnalysisMode();
        $env->addPhpClass('app', Symbol::create('Point'));
        $env->addPhpClass('app', Symbol::create('Box'));
        $env->leaveAnalysisMode();
        $env->addPhpClass('app', Symbol::create('box'));

        self::assertEquals([Symbol::create('point'), Symbol::create('box')], $env->getPhpClasses('app'));
    }

    public function test_an_ns_form_clears_the_claimed_php_classes_of_its_namespace(): void
    {
        $env = new GlobalEnvironment();
        $env->addPhpClass('app', Symbol::create('point'));
        $env->clearPhpClasses('app');
        $env->addPhpClass('app', Symbol::create('Point'));

        self::assertEquals([Symbol::create('Point')], $env->getPhpClasses('app'));
    }
}
