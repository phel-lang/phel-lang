<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\Environment;

use ErrorException;
use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\SourcePathNode;
use Phel\Compiler\Domain\Analyzer\Environment\BackslashSeparatorDeprecator;
use Phel\Compiler\Domain\Analyzer\Environment\BundledNamespaceResolverInterface;
use Phel\Compiler\Domain\Analyzer\Environment\DeprecatedDefinitionWarner;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\MagicConstantResolver;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\SymbolResolver;
use Phel\Lang\BigInt;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\Registry;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use PhelTest\Support\CapturesDeprecationsTrait;
use PhelTest\Support\DefinesClassConstantCollisionTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function define;
use function defined;

final class SymbolResolverTest extends TestCase
{
    use CapturesDeprecationsTrait;
    use DefinesClassConstantCollisionTrait;

    private const string HOST_COLLISION = 'PHEL_TEST_RESOLVER_CLASS_CONSTANT_COLLISION';

    private const string HOST_CONSTANT_ONLY = 'PHEL_TEST_RESOLVER_CONSTANT_ONLY';

    private GlobalEnvironment $globalEnv;

    private SymbolResolver $resolver;

    public static function setUpBeforeClass(): void
    {
        self::defineClassConstantCollision(self::HOST_COLLISION, Keyword::class, 41);

        if (!defined(self::HOST_CONSTANT_ONLY)) {
            define(self::HOST_CONSTANT_ONLY, 42);
        }
    }

    protected function setUp(): void
    {
        Phel::clear();
        $this->globalEnv = new GlobalEnvironment();
        $this->resolver = new SymbolResolver($this->globalEnv, new MagicConstantResolver());
    }

    protected function tearDown(): void
    {
        $this->stopCapturingDeprecations();
    }

    public function test_an_empty_symbol_stays_unresolved_without_a_php_warning(): void
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        });

        try {
            self::assertNull($this->resolver->resolve(Symbol::create(''), NodeEnvironment::empty()));
        } finally {
            restore_error_handler();
        }
    }

    public function test_resolve_magic_dir_constant(): void
    {
        $nodeEnv = NodeEnvironment::empty();
        $sym = Symbol::create('__DIR__');
        $sym->setStartLocation(new SourceLocation(__FILE__, 0, 0));

        self::assertEquals(
            new SourcePathNode($nodeEnv, __DIR__, true, $sym->getStartLocation()),
            $this->resolver->resolve($sym, $nodeEnv),
        );
    }

    public function test_resolve_magic_file_constant(): void
    {
        $nodeEnv = NodeEnvironment::empty();
        $sym = Symbol::create('__FILE__');
        $sym->setStartLocation(new SourceLocation(__FILE__, 0, 0));

        self::assertEquals(
            new SourcePathNode($nodeEnv, __FILE__, false, $sym->getStartLocation()),
            $this->resolver->resolve($sym, $nodeEnv),
        );
    }

    public function test_resolve_absolute_php_class(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\Exception')),
            $this->resolver->resolve(Symbol::create('\\Exception'), $nodeEnv),
        );
    }

    public function test_resolve_via_use_alias(): void
    {
        $this->globalEnv->setNs('foo');
        $this->globalEnv->addUseAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('bar')),
            $this->resolver->resolve(Symbol::create('b'), $nodeEnv),
        );
    }

    public function test_an_own_definition_wins_over_a_use_alias(): void
    {
        $this->globalEnv->setNs('app');
        $this->globalEnv->addUseAlias('app', Symbol::create('Date'), Symbol::create('\\DateTime'));
        $this->globalEnv->addDefinition('app', Symbol::create('Date'));

        $env = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($env, 'app', Symbol::create('Date'), Phel::map()),
            $this->resolver->resolve(Symbol::create('Date'), $env),
        );
    }

    public function test_a_qualified_definition_is_not_intercepted_by_a_bare_import(): void
    {
        $this->globalEnv->setNs('app');
        $this->globalEnv->addDefinition('app', Symbol::create('Date'));
        $this->globalEnv->addDefinition('other', Symbol::create('Date'));
        $this->globalEnv->addUseAlias('app', Symbol::create('Date'), Symbol::create('\\DateTime'));

        $env = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($env, 'other', Symbol::create('Date'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('other', 'Date'), $env),
        );
    }

    public function test_a_use_alias_still_wins_over_refers_and_core(): void
    {
        $this->globalEnv->setNs('app');
        $this->globalEnv->addDefinition('other', Symbol::create('Date'));
        $this->globalEnv->addDefinition('phel.core', Symbol::create('Date'));
        $this->globalEnv->addRefer('app', Symbol::create('Date'), Symbol::create('other'));

        $target = Symbol::create('\\DateTime');
        $this->globalEnv->addUseAlias('app', Symbol::create('Date'), $target);
        $env = NodeEnvironment::empty();

        self::assertEquals(new PhpClassNameNode($env, $target), $this->resolver->resolve(Symbol::create('Date'), $env));
    }

    public function test_use_alias_prefers_a_class_over_a_same_named_global_constant(): void
    {
        $this->globalEnv->setNs('foo');
        $target = Symbol::create('\\' . self::HOST_COLLISION);
        $this->globalEnv->addUseAlias('foo', Symbol::create('Collision'), $target);

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, $target),
            $this->resolver->resolve(Symbol::create('Collision'), $nodeEnv),
        );
    }

    public function test_use_alias_keeps_a_global_constant_when_no_class_has_that_name(): void
    {
        $this->globalEnv->setNs('foo');
        $target = Symbol::create('\\' . self::HOST_CONSTANT_ONLY);
        $this->globalEnv->addUseAlias('foo', Symbol::create('ConstantOnly'), $target);

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpVarNode($nodeEnv, $target->getName()),
            $this->resolver->resolve(Symbol::create('ConstantOnly'), $nodeEnv),
        );
    }

    public function test_resolve_qualified_symbol_via_require_alias(): void
    {
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        $this->globalEnv->setNs('foo');
        $this->globalEnv->addRequireAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'bar', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('b', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_qualified_symbol_without_alias_uses_namespace_as_is(): void
    {
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        $this->globalEnv->setNs('foo');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'bar', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('bar', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_unqualified_via_refer(): void
    {
        $this->globalEnv->addDefinition('foo', Symbol::create('x'));
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'foo', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_own_definition_wins_over_a_refer_of_the_same_name(): void
    {
        $this->globalEnv->addDefinition('foo', Symbol::create('x'));
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        $this->globalEnv->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'bar', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_own_private_definition_wins_over_a_public_refer(): void
    {
        $this->globalEnv->addDefinition('foo', Symbol::create('x'));
        $this->globalEnv->setNs('bar');
        Phel::addDefinition('bar', 'x', null, Phel::map(Keyword::create('private'), true));
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        $this->globalEnv->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'bar', Symbol::create('x'), Phel::map(Keyword::create('private'), true)),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_own_interface_wins_over_a_refer_of_the_same_name(): void
    {
        $this->globalEnv->addDefinition('foo', Symbol::create('Shape'));
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addInterface('bar', Symbol::create('Shape'));
        $this->globalEnv->addRefer('bar', Symbol::create('Shape'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::createForNamespace('bar', 'Shape')),
            $this->resolver->resolve(Symbol::create('Shape'), $nodeEnv),
        );
    }

    public function test_refer_still_resolves_when_the_current_namespace_has_no_definition(): void
    {
        $this->globalEnv->addDefinition('foo', Symbol::create('x'));
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'foo', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_referred_name_absent_from_its_namespace_still_falls_back_to_phel_core(): void
    {
        $this->globalEnv->addDefinition('phel.core', Symbol::create('x'));
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addRefer('bar', Symbol::create('x'), Symbol::create('foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.core', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_unqualified_falls_back_to_current_ns(): void
    {
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'bar', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_unqualified_falls_back_to_phel_core(): void
    {
        $this->globalEnv->addDefinition('phel.core', Symbol::create('x'));
        $this->globalEnv->setNs('bar');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.core', Symbol::create('x'), Phel::map()),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_a_name_of_the_prompt_comes_after_everything_else(): void
    {
        Phel::addDefinition('phel.core', '*repl-mode*', true);
        foreach (['doc', 'source', 'use', 'load-file', 'fix'] as $name) {
            Phel::addDefinition('phel.repl', $name, 1);
        }

        Phel::addDefinition('lib', 'source', 1);
        Phel::addDefinition('mine', 'use', 1);
        Phel::addDefinition('phel.core', 'load-file', 1);
        $this->globalEnv->setNs('mine');
        $this->globalEnv->addRefer('mine', Symbol::create('source'), Symbol::create('lib'));

        foreach (['doc' => 'phel.repl', 'source' => 'lib', 'use' => 'mine', 'load-file' => 'phel.core'] as $name => $namespace) {
            $node = $this->resolver->resolve(Symbol::create($name), NodeEnvironment::empty());

            self::assertInstanceOf(GlobalVarNode::class, $node, $name);
            self::assertSame($namespace, $node->getNamespace(), $name);
        }

        self::assertNotInstanceOf(AbstractNode::class, $this->resolver->resolve(Symbol::create('fix'), NodeEnvironment::empty()));
    }

    public function test_a_program_has_no_names_of_the_prompt(): void
    {
        Phel::addDefinition('phel.repl', 'doc', 1);

        self::assertNotInstanceOf(AbstractNode::class, $this->resolver->resolve(Symbol::create('doc'), NodeEnvironment::empty()));
    }

    public function test_resolve_returns_null_when_symbol_is_unknown(): void
    {
        self::assertNotInstanceOf(
            AbstractNode::class,
            $this->resolver->resolve(Symbol::create('foo'), NodeEnvironment::empty()),
        );
    }

    public function test_resolve_ignores_private_definition_by_default(): void
    {
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        Phel::addDefinition('bar', 'x', null, Phel::map(Keyword::create('private'), true));
        $this->globalEnv->setNs('foo');

        self::assertNotInstanceOf(
            AbstractNode::class,
            $this->resolver->resolve(Symbol::createForNamespace('bar', 'x'), NodeEnvironment::empty()),
        );
    }

    public function test_resolve_allows_private_definition_when_access_level_active(): void
    {
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        Phel::addDefinition('bar', 'x', null, Phel::map(Keyword::create('private'), true));
        $this->globalEnv->setNs('foo');
        $this->globalEnv->addLevelToAllowPrivateAccess();

        $nodeEnv = NodeEnvironment::empty();

        self::assertInstanceOf(
            GlobalVarNode::class,
            $this->resolver->resolve(Symbol::createForNamespace('bar', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_current_ns_exposes_own_private_definitions(): void
    {
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addDefinition('bar', Symbol::create('x'));
        Phel::addDefinition('bar', 'x', null, Phel::map(Keyword::create('private'), true));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode(
                $nodeEnv,
                'bar',
                Symbol::create('x'),
                Phel::map(Keyword::create('private'), true),
            ),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_interface_in_current_ns(): void
    {
        $this->globalEnv->setNs('bar');
        $this->globalEnv->addInterface('bar', Symbol::create('x'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::createForNamespace('bar', 'x')),
            $this->resolver->resolve(Symbol::create('x'), $nodeEnv),
        );
    }

    public function test_resolve_interface_via_alias(): void
    {
        $this->globalEnv->addInterface('bar', Symbol::create('x'));
        $this->globalEnv->setNs('foo');
        $this->globalEnv->addRequireAlias('foo', Symbol::create('b'), Symbol::create('bar'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::createForNamespace('bar', 'x')),
            $this->resolver->resolve(Symbol::createForNamespace('b', 'x'), $nodeEnv),
        );
    }

    public function test_resolve_fqn_with_dot_namespace_separator(): void
    {
        $this->globalEnv->addDefinition('phel.stacktrace', Symbol::create('print-cause-trace'));
        $this->globalEnv->setNs('app.core');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.stacktrace', Symbol::create('print-cause-trace'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('phel.stacktrace', 'print-cause-trace'), $nodeEnv),
        );
    }

    public function test_resolve_dot_namespace_via_require_alias(): void
    {
        $this->globalEnv->addDefinition('phel.stacktrace', Symbol::create('print-cause-trace'));
        $this->globalEnv->setNs('app.core');
        $this->globalEnv->addRequireAlias('app.core', Symbol::create('phel.stacktrace'), Symbol::create('phel.stacktrace'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.stacktrace', Symbol::create('print-cause-trace'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('phel.stacktrace', 'print-cause-trace'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_backslash_fqn_remaps_to_phel(): void
    {
        Registry::getInstance()->addDefinition('phel.stacktrace', '__ns_marker', true);
        $this->globalEnv->addDefinition('phel.stacktrace', Symbol::create('print-cause-trace'));
        $this->globalEnv->setNs('app.core');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.stacktrace', Symbol::create('print-cause-trace'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('clojure\\stacktrace', 'print-cause-trace'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_dot_fqn_normalizes_and_remaps(): void
    {
        Registry::getInstance()->addDefinition('phel.stacktrace', '__ns_marker', true);
        $this->globalEnv->addDefinition('phel.stacktrace', Symbol::create('print-cause-trace'));
        $this->globalEnv->setNs('app.core');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.stacktrace', Symbol::create('print-cause-trace'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('clojure.stacktrace', 'print-cause-trace'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_fqn_not_remapped_when_phel_missing(): void
    {
        $this->globalEnv->addDefinition('clojure.custom-lib', Symbol::create('my-fn'));
        $this->globalEnv->setNs('app.core');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'clojure.custom-lib', Symbol::create('my-fn'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('clojure\\custom-lib', 'my-fn'), $nodeEnv),
        );
    }

    public function test_resolve_backslash_fqn_still_works(): void
    {
        $this->globalEnv->addDefinition('phel.stacktrace', Symbol::create('print-cause-trace'));
        $this->globalEnv->setNs('app.core');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.stacktrace', Symbol::create('print-cause-trace'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('phel\\stacktrace', 'print-cause-trace'), $nodeEnv),
        );
    }

    public function test_resolve_bare_dot_fqn_as_php_class(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\' . Symbol::class)),
            $this->resolver->resolve(Symbol::create('Phel.Lang.Symbol'), $nodeEnv),
        );
    }

    public function test_resolve_bare_dot_fqn_falls_through_when_lowercase(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertNotInstanceOf(
            PhpClassNameNode::class,
            $this->resolver->resolve(Symbol::create('phel.foo'), $nodeEnv),
        );
    }

    public function test_resolve_bare_top_level_class(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\Exception')),
            $this->resolver->resolve(Symbol::create('Exception'), $nodeEnv),
        );
    }

    /**
     * Value position reads the constant even where a class of the same name is
     * loadable. The class used to win, which made the emitted PHP depend on
     * what the compiling process had autoloaded (#3064); class position says
     * "class" lexically instead, and `BareHostClass` reads it there.
     */
    public function test_all_caps_reads_as_a_constant_even_when_a_class_exists(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpVarNode($nodeEnv, self::HOST_COLLISION),
            $this->resolver->resolve(Symbol::create(self::HOST_COLLISION), $nodeEnv),
        );
    }

    public function test_all_caps_global_constant_stays_a_constant_when_no_class_has_that_name(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpVarNode($nodeEnv, self::HOST_CONSTANT_ONLY),
            $this->resolver->resolve(Symbol::create(self::HOST_CONSTANT_ONLY), $nodeEnv),
        );
    }

    public function test_resolve_bare_lowercase_php_class(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\stdClass')),
            $this->resolver->resolve(Symbol::create('stdClass'), $nodeEnv),
        );
    }

    public function test_bare_lowercase_name_does_not_become_class_fqn(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertNotInstanceOf(
            PhpClassNameNode::class,
            $this->resolver->resolve(Symbol::create('foo-undefined'), $nodeEnv),
        );
    }

    public function test_user_defined_def_wins_over_bare_class_fallback(): void
    {
        // When a user defines `(def Foo 42)` in the current ns, the bare `Foo`
        // must resolve to that GlobalVar, not to a PHP class FQN `\Foo`.
        $this->globalEnv->setNs('user');
        $this->globalEnv->addDefinition('user', Symbol::create('Foo'));

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'user', Symbol::create('Foo'), Phel::map()),
            $this->resolver->resolve(Symbol::create('Foo'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_lang_bigint_remaps_to_phel_biginteger(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\' . BigInt::class)),
            $this->resolver->resolve(Symbol::create('clojure.lang.BigInt'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_lang_ratio_remaps_to_phel_rational(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\' . Ratio::class)),
            $this->resolver->resolve(Symbol::create('clojure.lang.Ratio'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_lang_auto_aliases_matching_phel_class(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\' . Symbol::class)),
            $this->resolver->resolve(Symbol::create('clojure.lang.Symbol'), $nodeEnv),
        );

        self::assertEquals(
            new PhpClassNameNode($nodeEnv, Symbol::create('\\' . Keyword::class)),
            $this->resolver->resolve(Symbol::create('clojure.lang.Keyword'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_lang_unknown_class_falls_through(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertNull(
            $this->resolver->resolve(Symbol::create('clojure.lang.DoesNotExist'), $nodeEnv),
        );
    }

    public function test_resolve_clojure_lang_nested_segment_falls_through(): void
    {
        $nodeEnv = NodeEnvironment::empty();

        self::assertNull(
            $this->resolver->resolve(Symbol::create('clojure.lang.foo.Bar'), $nodeEnv),
        );
    }

    public function test_resolve_fires_backslash_deprecation_when_wired(): void
    {
        $this->startCapturingDeprecations();
        $resolver = new SymbolResolver(
            $this->globalEnv,
            new MagicConstantResolver(),
            BackslashSeparatorDeprecator::getInstance(),
        );

        $sym = Symbol::createForNamespace(null, 'phel\\core/map');
        $sym->setStartLocation(new SourceLocation('/app/user.phel', 1, 1));

        $resolver->resolve($sym, NodeEnvironment::empty());

        $captured = $this->capturedDeprecations();
        self::assertCount(1, $captured);
        self::assertStringContainsString("'phel\\core/map'", $captured[0]);
    }

    public function test_resolve_fires_deprecated_definition_warning_when_wired(): void
    {
        $this->startCapturingDeprecations();
        $resolver = new SymbolResolver(
            $this->globalEnv,
            new MagicConstantResolver(),
            null,
            DeprecatedDefinitionWarner::getInstance(),
        );

        $this->globalEnv->addDefinition('bar', Symbol::create('old-fn'));
        Phel::addDefinition('bar', 'old-fn', null, Phel::map(
            Keyword::create('deprecated'),
            '0.32.0',
            Keyword::create('superseded-by'),
            'new-fn',
        ));

        $sym = Symbol::createForNamespace('bar', 'old-fn');
        $sym->setStartLocation(new SourceLocation('/app/user.phel', 3, 5));

        self::assertInstanceOf(GlobalVarNode::class, $resolver->resolve($sym, NodeEnvironment::empty()));
        $captured = $this->capturedDeprecations();
        self::assertCount(1, $captured);
        self::assertStringContainsString("'bar/old-fn'", $captured[0]);
        self::assertStringContainsString("Use 'new-fn' instead.", $captured[0]);
    }

    public function test_resolve_stays_silent_for_a_definition_without_deprecated_metadata(): void
    {
        $this->startCapturingDeprecations();
        $resolver = new SymbolResolver(
            $this->globalEnv,
            new MagicConstantResolver(),
            null,
            DeprecatedDefinitionWarner::getInstance(),
        );

        $this->globalEnv->addDefinition('bar', Symbol::create('fresh-fn'));

        $sym = Symbol::createForNamespace('bar', 'fresh-fn');
        $sym->setStartLocation(new SourceLocation('/app/user.phel', 3, 5));

        self::assertInstanceOf(GlobalVarNode::class, $resolver->resolve($sym, NodeEnvironment::empty()));
        self::assertSame([], $this->capturedDeprecations());
    }

    public function test_the_parameter_types_of_a_library_function_are_for_the_library(): void
    {
        $types = Keyword::create('param-tags');
        Phel::addDefinition('phel.string', 'repeat', null, Phel::map($types, 'string'));
        Phel::addDefinition('app.lib', 'repeat', null, Phel::map($types, 'string'));

        $typesSeenFrom = function (string $namespace, string $name) use ($types): mixed {
            $this->globalEnv->setNs($namespace);
            $node = $this->resolver->resolve(Symbol::createForNamespace($name, 'repeat'), NodeEnvironment::empty());
            self::assertInstanceOf(GlobalVarNode::class, $node);

            return $node->getMeta()->find($types);
        };

        self::assertNull($typesSeenFrom('app.main', 'phel.string'));
        self::assertSame('string', $typesSeenFrom('phel.html', 'phel.string'));
        self::assertSame('string', $typesSeenFrom('app.main', 'app.lib'));
    }

    public function test_resolve_clojure_fqn_uses_munged_registry_lookup(): void
    {
        Registry::getInstance()->addDefinition('phel.my_lib', '__ns_marker', true);
        $this->globalEnv->addDefinition('phel.my-lib', Symbol::create('some-fn'));
        $this->globalEnv->setNs('app.core');

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.my-lib', Symbol::create('some-fn'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('clojure.my-lib', 'some-fn'), $nodeEnv),
        );
    }

    public function test_fqn_to_unloaded_bundled_namespace_loads_on_demand_then_resolves(): void
    {
        // Simulates the lazy REPL: `phel.json` is not loaded yet, so the first
        // resolution attempt fails. The registered resolver "loads" it (here by
        // registering the definition), then resolution retries and succeeds.
        $this->globalEnv->setNs('user');

        $loadCalls = [];
        $globalEnv = $this->globalEnv;
        $namespaceMeta = Phel::map(Keyword::create('dynamic'), true);
        Phel::addDefinition('phel.core', '*ns*', 'user', $namespaceMeta);
        Phel::addDefinition('phel.core', '*file*', '/project/main.phel');
        $this->globalEnv->setBundledNamespaceResolver(
            new class($globalEnv, $loadCalls) implements BundledNamespaceResolverInterface {
                /**
                 * @param list<string> $loadCalls
                 */
                public function __construct(
                    private readonly GlobalEnvironment $env,
                    private array &$loadCalls,
                ) {}

                public function resolveBundledNamespace(string $namespace): bool
                {
                    $this->loadCalls[] = $namespace;
                    $this->env->setNs($namespace);
                    Phel::addDefinition('phel.core', '*ns*', $namespace);
                    Phel::addDefinition('phel.core', '*file*', '/cache/json.phel');
                    $this->env->addDefinition($namespace, Symbol::create('encode'));

                    return true;
                }
            },
        );

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.json', Symbol::create('encode'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('phel.json', 'encode'), $nodeEnv),
        );
        self::assertSame(['phel.json'], $loadCalls);
        self::assertSame('user', $this->globalEnv->getNs());
        self::assertSame('user', Phel::getDefinition('phel.core', '*ns*'));
        self::assertSame('/project/main.phel', Phel::getDefinition('phel.core', '*file*'));
        self::assertSame($namespaceMeta, Registry::getInstance()->getDefinitionMetaData('phel.core', '*ns*'));
    }

    public function test_lazy_load_failure_restores_the_callers_scope(): void
    {
        $this->globalEnv->setNs('user');
        Phel::addDefinition('phel.core', '*ns*', 'user');
        Phel::addDefinition('phel.core', '*file*', '/project/main.phel');
        $globalEnv = $this->globalEnv;
        $loader = $this->createStub(BundledNamespaceResolverInterface::class);
        $loader->method('resolveBundledNamespace')->willReturnCallback(
            static function () use ($globalEnv): never {
                $globalEnv->setNs('phel.json');
                Phel::addDefinition('phel.core', '*ns*', 'phel.json');
                Phel::addDefinition('phel.core', '*file*', '/cache/json.phel');
                throw new RuntimeException('Broken lazy load');
            },
        );
        $this->globalEnv->setBundledNamespaceResolver($loader);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Broken lazy load');
        try {
            $this->resolver->resolve(Symbol::createForNamespace('phel.json', 'encode'), NodeEnvironment::empty());
        } finally {
            self::assertSame('user', $this->globalEnv->getNs());
            self::assertSame('user', Phel::getDefinition('phel.core', '*ns*'));
            self::assertSame('/project/main.phel', Phel::getDefinition('phel.core', '*file*'));
        }
    }

    public function test_fqn_resolution_does_not_invoke_loader_when_already_resolvable(): void
    {
        $this->globalEnv->setNs('user');
        $this->globalEnv->addDefinition('phel.json', Symbol::create('encode'));

        $loadCalls = [];
        $this->globalEnv->setBundledNamespaceResolver(
            new class($loadCalls) implements BundledNamespaceResolverInterface {
                /**
                 * @param list<string> $loadCalls
                 */
                public function __construct(private array &$loadCalls) {}

                public function resolveBundledNamespace(string $namespace): bool
                {
                    $this->loadCalls[] = $namespace;

                    return false;
                }
            },
        );

        $nodeEnv = NodeEnvironment::empty();

        self::assertEquals(
            new GlobalVarNode($nodeEnv, 'phel.json', Symbol::create('encode'), Phel::map()),
            $this->resolver->resolve(Symbol::createForNamespace('phel.json', 'encode'), $nodeEnv),
        );
        self::assertSame([], $loadCalls, 'Loader must not run when the symbol already resolves');
    }

    public function test_fqn_resolution_returns_null_when_loader_loads_nothing(): void
    {
        $this->globalEnv->setNs('user');

        $this->globalEnv->setBundledNamespaceResolver(
            new class() implements BundledNamespaceResolverInterface {
                public function resolveBundledNamespace(string $namespace): bool
                {
                    return false;
                }
            },
        );

        self::assertNull(
            $this->resolver->resolve(
                Symbol::createForNamespace('phel.not-bundled', 'nope'),
                NodeEnvironment::empty(),
            ),
        );
    }
}
