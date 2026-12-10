<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\NsSymbol;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;

final class NsSymbolClojureRemapTest extends TestCase
{
    use AnalyzesNsFormTrait;

    public function test_clojure_namespace_remapped_to_phel_in_require(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\test'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('phel.test'),
        ], $nsNode->getRequireNs());
    }

    public function test_clojure_namespace_auto_alias_points_to_phel(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\test'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('test')));
        self::assertSame('phel.test', $this->globalEnv->resolveAlias('test'));
    }

    public function test_clojure_namespace_with_explicit_as_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\test'),
                Keyword::create('as'),
                Symbol::create('t'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('t')));
        self::assertSame('phel.test', $this->globalEnv->resolveAlias('t'));
    }

    public function test_clojure_namespace_with_refer(): void
    {
        Phel::addDefinition('phel.test', 'deftest', 'value', Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\test'),
                Keyword::create('refer'),
                Phel::vector([
                    Symbol::create('deftest'),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $node = $this->globalEnv->resolve(Symbol::create('deftest'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $node);
        self::assertSame('phel.test', $node->getNamespace());
    }

    public function test_clojure_namespace_original_registered_as_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\test'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('clojure.test')));
        self::assertSame('phel.test', $this->globalEnv->resolveAlias('clojure.test'));
    }

    public function test_clojure_namespace_via_dot_syntax(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure.test'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('phel.test'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('test')));
        self::assertSame('phel.test', $this->globalEnv->resolveAlias('test'));
    }

    public function test_clojure_namespace_vector_form_with_as_and_refer(): void
    {
        Phel::addDefinition('phel.test', 'is', 'value', Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('clojure.test'),
                    Keyword::create('as'),
                    Symbol::create('t'),
                    Keyword::create('refer'),
                    Phel::vector([
                        Symbol::create('is'),
                    ]),
                ]),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('phel.test'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('t')));
        self::assertSame('phel.test', $this->globalEnv->resolveAlias('t'));

        $isNode = $this->globalEnv->resolve(Symbol::create('is'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $isNode);
        self::assertSame('phel.test', $isNode->getNamespace());
    }

    public function test_clojure_namespace_not_remapped_when_phel_equivalent_missing(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\core-test\\portability'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('clojure.core-test.portability'),
        ], $nsNode->getRequireNs());
        self::assertSame('clojure.core-test.portability', $this->globalEnv->resolveAlias('portability'));
    }

    public function test_clojure_namespace_not_remapped_via_dot_syntax_when_phel_equivalent_missing(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure.core-test.portability'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('clojure.core-test.portability'),
        ], $nsNode->getRequireNs());
        self::assertSame('clojure.core-test.portability', $this->globalEnv->resolveAlias('portability'));
    }

    public function test_clojure_namespace_not_remapped_in_vector_form_when_phel_equivalent_missing(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('clojure.core-test.portability'),
                    Keyword::create('as'),
                    Symbol::create('p'),
                ]),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('clojure.core-test.portability'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('p')));
        self::assertSame('clojure.core-test.portability', $this->globalEnv->resolveAlias('p'));
    }

    public function test_clojure_namespace_no_spurious_original_alias_when_not_remapped(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\custom\\lib'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        // When no remap happens, resolvedSymbol === requireSymbol,
        // so the original clojure.* name should NOT be registered as a separate alias
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('lib')));
        self::assertFalse($this->globalEnv->hasRequireAlias('app.core', Symbol::create('clojure.custom.lib')));
    }

    public function test_clojure_remap_uses_munged_namespace_for_registry_lookup(): void
    {
        // Register with munged name (dashes -> underscores), matching how the compiler stores it
        Phel::addDefinition('phel.my_lib', '__ns_marker', true, Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('clojure\\my-lib'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        // Should remap because phel.my_lib exists (munged form of phel.my-lib)
        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('phel.my-lib'),
        ], $nsNode->getRequireNs());
    }
}
