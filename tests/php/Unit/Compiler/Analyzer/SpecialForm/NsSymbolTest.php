<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\NsNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\ReferCheckScope;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\NsSymbol;
use Phel\Lang\Collections\LazySeq\LazySeqInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;
use PhelTest\Support\CapturesDeprecationsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NsSymbolTest extends TestCase
{
    use CapturesDeprecationsTrait;

    private AnalyzerInterface $analyzer;

    private GlobalEnvironment $globalEnv;

    protected function setUp(): void
    {
        Registry::getInstance()->clear();
        $this->globalEnv = new GlobalEnvironment();
        $this->analyzer = new Analyzer($this->globalEnv);

        // Seed the Registry so clojure.* → phel.* remapping finds the target namespace
        Phel::addDefinition('phel.test', '__ns_marker', true, Phel::map());
    }

    protected function tearDown(): void
    {
        $this->stopCapturingDeprecations();
    }

    public function test_first_argument_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("First argument of 'ns must be a Symbol, got string");

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            'not-a-symbol',
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_invalid_namespace(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Invalid namespace.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('1invalid'),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_a_qualified_namespace_symbol_fails_at_its_location_without_changing_namespace(): void
    {
        $name = Symbol::create('a/b');
        $location = new SourceLocation('/app/main.phel', 2, 4);
        $name->setStartLocation($location);
        $previousNamespace = $this->globalEnv->getNs();
        $list = Phel::list([Symbol::create(Symbol::NAME_NS), $name]);

        try {
            new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
            self::fail('Expected an invalid namespace error.');
        } catch (AnalyzerException $analyzerException) {
            self::assertStringStartsWith('Invalid namespace.', $analyzerException->getMessage());
            self::assertSame(ErrorCode::INVALID_SPECIAL_FORM, $analyzerException->getErrorCode());
            self::assertSame($location, $analyzerException->getStartLocation());
        }

        self::assertSame($previousNamespace, $this->globalEnv->getNs());
    }

    #[DataProvider('phpKeywordNamespacePartProvider')]
    public function test_namespace_part_allows_php_keywords(string $keyword): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\' . $keyword),
        ]);

        $node = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('foo.' . $keyword, $node->getNamespace());
    }

    public static function phpKeywordNamespacePartProvider(): iterable
    {
        foreach (['and', 'or', 'list', 'class', 'for', 'if', 'function'] as $keyword) {
            yield $keyword => [$keyword];
        }
    }

    #[DataProvider('invalidNamespacePartProvider')]
    public function test_namespace_part_with_invalid_characters_is_rejected(string $keyword): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessageMatches('/^Invalid namespace\./');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\' . $keyword),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public static function invalidNamespacePartProvider(): iterable
    {
        yield 'leading digit' => ['1invalid'];
        yield 'contains space' => ['foo bar'];
        yield 'contains at sign' => ['foo@bar'];
        yield 'trailing backslash' => ['bar\\'];
        yield 'empty part' => [''];
    }

    public function test_import_must_be_list(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Import in 'ns must be Lists.");

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            42,
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_use_first_argument_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('First argument in :use must be a symbol.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('use'),
                'not-a-symbol',
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_use_import_must_exist(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Cannot import unknown PHP symbol \\Missing\\NsUseClass.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('Missing\\NsUseClass'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_use_alias_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Alias must be a Symbol, got string');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('Vendor\\Library'),
                Keyword::create('as'),
                'not-a-symbol',
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_ns_registers_default_lang_aliases_without_explicit_use(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $aliases = $this->globalEnv->getUseAliases('foo.bar');
        self::assertArrayHasKey('LazySeq', $aliases);
        self::assertSame('\\' . LazySeqInterface::class, $aliases['LazySeq']->getName());
        self::assertArrayHasKey('PersistentVector', $aliases);
        self::assertArrayHasKey('Keyword', $aliases);
        self::assertArrayHasKey('UUID', $aliases);
        self::assertArrayHasKey('Atom', $aliases);
        self::assertArrayHasKey('Var', $aliases);
        self::assertArrayHasKey('Future', $aliases);
        self::assertArrayHasKey('BigInt', $aliases);
        self::assertArrayHasKey('Ratio', $aliases);
        self::assertArrayHasKey('Cons', $aliases);
    }

    public function test_user_use_overrides_default_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('stdClass'),
                Keyword::create('as'),
                Symbol::create('Keyword'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $aliases = $this->globalEnv->getUseAliases('foo.bar');
        self::assertSame('\\stdClass', $aliases['Keyword']->getName());
    }

    public function test_require_first_argument_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('First argument in :require must be a symbol or vector.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('require'),
                'not-a-symbol',
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_require_accepts_single_vector_entry(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('vendor\\package'),
                ]),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('vendor.package'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('package')));
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('package'));
    }

    public function test_require_vector_with_as_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('vendor\\package'),
                    Keyword::create('as'),
                    Symbol::create('vp'),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('vp')));
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('vp'));
    }

    public function test_require_vector_with_refer(): void
    {
        Phel::addDefinition('vendor.package', 'foo', 'fooValue', Phel::map());
        Phel::addDefinition('vendor.package', 'bar', 'barValue', Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('vendor\\package'),
                    Keyword::create('refer'),
                    Phel::vector([
                        Symbol::create('foo'),
                        Symbol::create('bar'),
                    ]),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $fooNode = $this->globalEnv->resolve(Symbol::create('foo'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $fooNode);
        self::assertSame('vendor.package', $fooNode->getNamespace());

        $barNode = $this->globalEnv->resolve(Symbol::create('bar'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $barNode);
        self::assertSame('vendor.package', $barNode->getNamespace());
    }

    public function test_refer_of_a_name_a_loaded_namespace_does_not_define_fails(): void
    {
        Phel::addDefinition('app.util', 'f', 'fValue', Phel::map());

        try {
            new NsSymbol($this->analyzer)->analyze($this->nsReferring('app.util', ['f', 'nope']), NodeEnvironment::empty());
            self::fail('Expected an AnalyzerException.');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame("'nope' is referred from app.util, which does not define it.", $analyzerException->getMessage());
            self::assertSame(ErrorCode::UNRESOLVED_REFER, $analyzerException->getErrorCode());
        }

        self::assertInstanceOf(
            GlobalVarNode::class,
            $this->globalEnv->resolve(Symbol::create('f'), NodeEnvironment::empty()),
            'The defined refer is still registered, so analysis can read on',
        );
    }

    public function test_refer_of_a_private_name_fails(): void
    {
        Phel::addDefinition('app.util', 'secret', 'v', Phel::map(Keyword::create('private'), true));

        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("'secret' is referred from app.util, which keeps it private.");

        new NsSymbol($this->analyzer)->analyze($this->nsReferring('app.util', ['secret']), NodeEnvironment::empty());
    }

    public function test_refer_of_a_name_defined_as_nil_is_accepted(): void
    {
        Phel::addDefinition('app.util', 'nothing', null, Phel::map());

        new NsSymbol($this->analyzer)->analyze($this->nsReferring('app.util', ['nothing']), NodeEnvironment::empty());

        self::assertSame(['nothing'], array_keys($this->globalEnv->getRefers('app.core')));
    }

    public function test_refer_from_a_namespace_that_is_not_loaded_is_not_checked(): void
    {
        new NsSymbol($this->analyzer)->analyze($this->nsReferring('not.loaded', ['anything']), NodeEnvironment::empty());

        self::assertSame(['anything'], array_keys($this->globalEnv->getRefers('app.core')));
    }

    public function test_refer_is_not_checked_while_a_scan_reads_the_ns_form(): void
    {
        Phel::addDefinition('app.util', '*flag*', true, Phel::map());

        ReferCheckScope::without(
            fn(): NsNode => new NsSymbol($this->analyzer)->analyze($this->nsReferring('app.util', ['f']), NodeEnvironment::empty()),
        );

        self::assertSame(['f'], array_keys($this->globalEnv->getRefers('app.core')));
        self::assertFalse(ReferCheckScope::isSuspended(), 'The scope ends with its work');
    }

    public function test_require_vector_with_as_and_refer(): void
    {
        Phel::addDefinition('vendor.package', 'baz', 'bazValue', Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('vendor\\package'),
                    Keyword::create('as'),
                    Symbol::create('vp'),
                    Keyword::create('refer'),
                    Phel::vector([
                        Symbol::create('baz'),
                    ]),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('vp')));
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('vp'));

        $bazNode = $this->globalEnv->resolve(Symbol::create('baz'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $bazNode);
        self::assertSame('vendor.package', $bazNode->getNamespace());
    }

    public function test_require_multiple_vector_entries_in_one_clause(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('lib\\one'),
                    Keyword::create('as'),
                    Symbol::create('one'),
                ]),
                Phel::vector([
                    Symbol::create('lib\\two'),
                    Keyword::create('as'),
                    Symbol::create('two'),
                ]),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('lib.one'),
            Symbol::create('lib.two'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('one')));
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('two')));
        self::assertSame('lib.one', $this->globalEnv->resolveAlias('one'));
        self::assertSame('lib.two', $this->globalEnv->resolveAlias('two'));
    }

    public function test_require_mixed_vector_and_flat_entries_in_one_clause(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('lib\\one'),
                    Keyword::create('as'),
                    Symbol::create('one'),
                ]),
                Symbol::create('lib\\two'),
                Keyword::create('as'),
                Symbol::create('two'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('lib.one'),
            Symbol::create('lib.two'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('one')));
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('two')));
    }

    public function test_require_vector_with_dot_separator_normalized(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create('my.cljc.file'),
                    Keyword::create('as'),
                    Symbol::create('mcf'),
                ]),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('my.cljc.file'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('mcf')));
        self::assertSame('my.cljc.file', $this->globalEnv->resolveAlias('mcf'));
    }

    public function test_require_vector_first_element_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('First element of :require vector must be a symbol.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Keyword::create('not-a-symbol'),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_require_alias_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Alias must be a Symbol, got string');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor\\package'),
                Keyword::create('as'),
                'not-a-symbol',
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_require_refer_must_be_vector(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Refer must be a vector');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor\\package'),
                Keyword::create('refer'),
                Phel::list([]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_require_refer_elements_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Each refer element must be a Symbol, got string');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor\\package'),
                Keyword::create('refer'),
                Phel::vector(['not-a-symbol']),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_require_file_first_argument_must_be_string(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('First argument in :require-file must be a string.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('foo\\bar'),
            Phel::list([
                Keyword::create('require-file'),
                123,
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_dot_separator_in_namespace_is_normalized_to_dot(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('my.cljc.file'),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('my.cljc.file', $nsNode->getNamespace());
        self::assertSame('my.cljc.file', $this->analyzer->getNamespace());
    }

    public function test_dot_separator_in_require_is_normalized_to_dot(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor.package'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('app.core', $nsNode->getNamespace());
        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('vendor.package'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('package')));
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('package'));
    }

    public function test_dot_separator_in_use_is_normalized_to_dot(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('Phel.Lang.Keyword'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasUseAlias('app.core', Symbol::create('Keyword')));

        $phpClassNode = $this->globalEnv->resolve(Symbol::create('Keyword'), NodeEnvironment::empty());
        self::assertInstanceOf(PhpClassNameNode::class, $phpClassNode);
        self::assertSame('\\' . Keyword::class, $phpClassNode->getName()->getName());
    }

    public function test_mixed_separators_are_normalized(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('my.foo\\bar'),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('my.foo.bar', $nsNode->getNamespace());
    }

    public function test_dot_namespace_with_empty_part_is_still_rejected(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Invalid namespace.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('my..bar'),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_dot_namespace_with_php_keyword_part_is_allowed(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('my.list'),
        ]);

        $node = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('my.list', $node->getNamespace());
    }

    public function test_dot_namespace_with_invalid_character_part_is_still_rejected(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Invalid namespace.');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('my.foo@bar'),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_dot_separator_in_require_auto_derives_last_segment_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('my.cljc.file'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        // Auto-derived alias should be the last segment after normalization
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('file')));
        self::assertSame('my.cljc.file', $this->globalEnv->resolveAlias('file'));
    }

    public function test_dot_separator_in_require_with_explicit_as_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('my.cljc.file'),
                Keyword::create('as'),
                Symbol::create('mcf'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('mcf')));
        self::assertSame('my.cljc.file', $this->globalEnv->resolveAlias('mcf'));
    }

    public function test_dot_separator_in_require_with_refer(): void
    {
        Phel::addDefinition('vendor.package', 'foo', 'fooValue', Phel::map());
        Phel::addDefinition('vendor.package', 'bar', 'barValue', Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor.package'),
                Keyword::create('refer'),
                Phel::vector([
                    Symbol::create('foo'),
                    Symbol::create('bar'),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        // Both refers should resolve through the normalized vendor namespace
        $fooNode = $this->globalEnv->resolve(Symbol::create('foo'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $fooNode);
        self::assertSame('vendor.package', $fooNode->getNamespace());

        $barNode = $this->globalEnv->resolve(Symbol::create('bar'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $barNode);
        self::assertSame('vendor.package', $barNode->getNamespace());
    }

    public function test_dot_separator_in_require_with_both_as_and_refer(): void
    {
        Phel::addDefinition('vendor.package', 'baz', 'bazValue', Phel::map());

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor.package'),
                Keyword::create('as'),
                Symbol::create('vp'),
                Keyword::create('refer'),
                Phel::vector([
                    Symbol::create('baz'),
                ]),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('vp')));
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('vp'));

        $bazNode = $this->globalEnv->resolve(Symbol::create('baz'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $bazNode);
        self::assertSame('vendor.package', $bazNode->getNamespace());
    }

    public function test_dot_separator_in_multiple_require_symbols_same_clause(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('lib.one'),
                Symbol::create('lib.two'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('lib.one'),
            Symbol::create('lib.two'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('one')));
        self::assertTrue($this->globalEnv->hasRequireAlias('app.core', Symbol::create('two')));
    }

    public function test_dot_separator_in_multiple_require_clauses(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('first.lib'),
            ]),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('second.other'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('first.lib'),
            Symbol::create('second.other'),
        ], $nsNode->getRequireNs());
    }

    public function test_dot_separator_in_use_with_multiple_symbols(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('Phel.Lang.Keyword'),
                Symbol::create('Phel.Lang.Symbol'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasUseAlias('app.core', Symbol::create('Keyword')));
        self::assertTrue($this->globalEnv->hasUseAlias('app.core', Symbol::create('Symbol')));

        $libraryNode = $this->globalEnv->resolve(Symbol::create('Keyword'), NodeEnvironment::empty());
        self::assertInstanceOf(PhpClassNameNode::class, $libraryNode);
        self::assertSame('\\' . Keyword::class, $libraryNode->getName()->getName());

        $toolkitNode = $this->globalEnv->resolve(Symbol::create('Symbol'), NodeEnvironment::empty());
        self::assertInstanceOf(PhpClassNameNode::class, $toolkitNode);
        self::assertSame('\\' . Symbol::class, $toolkitNode->getName()->getName());
    }

    public function test_dot_separator_in_use_with_explicit_as_alias(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('Phel.Lang.Symbol'),
                Keyword::create('as'),
                Symbol::create('Kit'),
            ]),
        ]);

        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertTrue($this->globalEnv->hasUseAlias('app.core', Symbol::create('Kit')));

        $kitNode = $this->globalEnv->resolve(Symbol::create('Kit'), NodeEnvironment::empty());
        self::assertInstanceOf(PhpClassNameNode::class, $kitNode);
        self::assertSame('\\' . Symbol::class, $kitNode->getName()->getName());
    }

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

    public function test_non_clojure_namespace_not_remapped(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app\\core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor\\package'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('vendor.package'),
        ], $nsNode->getRequireNs());
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('package'));
    }

    public function test_backslash_only_namespaces_still_work_unchanged(): void
    {
        // Regression: confirm the legacy backslash form still normalizes to dot output
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('vendor\\package'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('other\\lib'),
                Keyword::create('as'),
                Symbol::create('ol'),
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('vendor.package', $nsNode->getNamespace());
        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('other.lib'),
        ], $nsNode->getRequireNs());
        self::assertTrue($this->globalEnv->hasRequireAlias('vendor.package', Symbol::create('ol')));
    }

    public function test_it_sets_namespace_and_registers_imports(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('my\\project'),
            Phel::list([
                Keyword::create('use'),
                Symbol::create('\\' . Keyword::class),
                Symbol::create('\\' . Symbol::class),
                Keyword::create('as'),
                Symbol::create('Kit'),
            ]),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('vendor\\package'),
                Keyword::create('refer'),
                Phel::vector([
                    Symbol::create('foo'),
                ]),
            ]),
            Phel::list([
                Keyword::create('require-file'),
                'src/config.phel',
            ]),
        ]);

        $nsNode = new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertInstanceOf(NsNode::class, $nsNode);
        self::assertSame('my.project', $nsNode->getNamespace());
        self::assertEquals([
            Symbol::create('phel.core'),
            Symbol::create('vendor.package'),
        ], $nsNode->getRequireNs());
        self::assertSame(['src/config.phel'], $nsNode->getRequireFiles());
        self::assertSame('my.project', $this->analyzer->getNamespace());
        self::assertTrue($this->globalEnv->hasUseAlias('my.project', Symbol::create('Keyword')));
        self::assertTrue($this->globalEnv->hasUseAlias('my.project', Symbol::create('Kit')));
        self::assertTrue($this->globalEnv->hasRequireAlias('my.project', Symbol::create('package')));
        self::assertSame('vendor.package', $this->globalEnv->resolveAlias('package'));

        $phpClassNode = $this->globalEnv->resolve(Symbol::create('Keyword'), NodeEnvironment::empty());
        self::assertInstanceOf(PhpClassNameNode::class, $phpClassNode);
        self::assertSame('\\' . Keyword::class, $phpClassNode->getName()->getName());

        $phpClassNodeAlias = $this->globalEnv->resolve(Symbol::create('Kit'), NodeEnvironment::empty());
        self::assertInstanceOf(PhpClassNameNode::class, $phpClassNodeAlias);
        self::assertSame('\\' . Symbol::class, $phpClassNodeAlias->getName()->getName());

        Phel::addDefinition('vendor.package', 'foo', 'value', Phel::map());
        $globalVarNode = $this->globalEnv->resolve(Symbol::create('foo'), NodeEnvironment::empty());
        self::assertInstanceOf(GlobalVarNode::class, $globalVarNode);
        self::assertSame('vendor.package', $globalVarNode->getNamespace());
    }

    public function test_backslash_ns_form_emits_deprecation(): void
    {
        $this->startCapturingDeprecations();

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            $this->locatedSymbol('my\\project', '/app/user.phel'),
        ]);
        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertCount(1, $this->capturedDeprecations());
        self::assertStringContainsString("'my\\project'", $this->capturedDeprecations()[0]);
        self::assertStringContainsString("'my.project'", $this->capturedDeprecations()[0]);

    }

    public function test_backslash_require_emits_deprecation(): void
    {
        $this->startCapturingDeprecations();

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            $this->locatedSymbol('my\\project', '/app/user.phel'),
            Phel::list([
                Keyword::create('require'),
                $this->locatedSymbol('phel\\walk', '/app/user.phel'),
            ]),
        ]);
        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $requireWarnings = array_values(array_filter(
            $this->capturedDeprecations(),
            static fn(string $m): bool => str_contains($m, "'phel\\walk'"),
        ));

        self::assertCount(1, $requireWarnings, 'exactly one warning for the backslash require symbol');
        self::assertStringContainsString("'phel.walk'", $requireWarnings[0]);

    }

    public function test_backslash_use_emits_deprecation(): void
    {
        $this->startCapturingDeprecations();

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            $this->locatedSymbol('my.project', '/app/user.phel'),
            Phel::list([
                Keyword::create('use'),
                $this->locatedSymbol('\\' . Keyword::class, '/app/user.phel'),
            ]),
        ]);
        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $useWarnings = array_values(array_filter(
            $this->capturedDeprecations(),
            static fn(string $m): bool => str_contains($m, "'\\Phel\\Lang\\Keyword'"),
        ));

        self::assertCount(1, $useWarnings, 'exactly one warning for the backslash use symbol');
        self::assertStringContainsString("'Phel.Lang.Keyword'", $useWarnings[0]);

    }

    public function test_dot_use_emits_no_deprecation(): void
    {
        $this->startCapturingDeprecations();

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            $this->locatedSymbol('my.project', '/app/user.phel'),
            Phel::list([
                Keyword::create('use'),
                $this->locatedSymbol('Phel.Lang.Keyword', '/app/user.phel'),
            ]),
        ]);
        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame([], $this->capturedDeprecations());

    }

    public function test_dot_ns_form_emits_no_deprecation(): void
    {
        $this->startCapturingDeprecations();

        $list = Phel::list([
            Symbol::create(Symbol::NAME_NS),
            $this->locatedSymbol('my.project', '/app/user.phel'),
            Phel::list([
                Keyword::create('require'),
                $this->locatedSymbol('phel.walk', '/app/user.phel'),
            ]),
        ]);
        new NsSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame([], $this->capturedDeprecations());

    }

    public function test_alias_bound_to_two_namespaces_fails_at_the_second_alias(): void
    {
        $secondAlias = Symbol::create('s');
        $secondAlias->setStartLocation(new SourceLocation('/app/core.phel', 3, 28));

        try {
            new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
                Phel::vector([Symbol::create('phel.string'), Keyword::create('as'), Symbol::create('s')]),
                Phel::vector([Symbol::create('phel.json'), Keyword::create('as'), $secondAlias]),
            ), NodeEnvironment::empty());
            self::fail('Expected an AnalyzerException.');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame(
                "Alias 's' already names phel.string in app.core, so it cannot also name phel.json.",
                $analyzerException->getMessage(),
            );
            self::assertSame(ErrorCode::DUPLICATE_DEFINITION, $analyzerException->getErrorCode());
            self::assertSame(3, $analyzerException->getStartLocation()?->getLine());
            self::assertSame(28, $analyzerException->getStartLocation()?->getColumn());
        }
    }

    public function test_alias_bound_to_two_namespaces_in_flat_require_fails(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Alias 's' already names phel.string in app.core, so it cannot also name phel.json.");

        new NsSymbol($this->analyzer)->analyze(Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Symbol::create('phel.string'),
                Keyword::create('as'),
                Symbol::create('s'),
                Symbol::create('phel.json'),
                Keyword::create('as'),
                Symbol::create('s'),
            ]),
        ]), NodeEnvironment::empty());
    }

    public function test_two_implicit_aliases_for_different_namespaces_fail_at_the_second_entry(): void
    {
        $secondEntry = Symbol::create('b.util');
        $secondEntry->setStartLocation(new SourceLocation('/app/core.phel', 3, 13));

        try {
            new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
                Phel::vector([Symbol::create('a.util')]),
                Phel::vector([$secondEntry]),
            ), NodeEnvironment::empty());
            self::fail('Expected an AnalyzerException.');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame(
                "Alias 'util' already names a.util in app.core, so it cannot also name b.util.",
                $analyzerException->getMessage(),
            );
            self::assertSame(ErrorCode::DUPLICATE_DEFINITION, $analyzerException->getErrorCode());
            self::assertSame(3, $analyzerException->getStartLocation()?->getLine());
            self::assertSame(13, $analyzerException->getStartLocation()?->getColumn());
        }
    }

    public function test_explicit_alias_matching_an_implicit_alias_of_another_namespace_fails(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Alias 'util' already names a.util in app.core, so it cannot also name x.y.");

        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('a.util')]),
            Phel::vector([Symbol::create('x.y'), Keyword::create('as'), Symbol::create('util')]),
        ), NodeEnvironment::empty());
    }

    public function test_implicit_alias_matching_an_explicit_alias_of_another_namespace_fails(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Alias 'util' already names x.y in app.core, so it cannot also name a.util.");

        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('x.y'), Keyword::create('as'), Symbol::create('util')]),
            Phel::vector([Symbol::create('a.util')]),
        ), NodeEnvironment::empty());
    }

    public function test_same_namespace_required_with_and_without_its_implicit_alias_is_allowed(): void
    {
        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('a.util')]),
            Phel::vector([Symbol::create('a.util'), Keyword::create('as'), Symbol::create('util')]),
            Phel::vector([Symbol::create('clojure.string')]),
            Phel::vector([Symbol::create('phel.string')]),
        ), NodeEnvironment::empty());

        self::assertSame('a.util', $this->globalEnv->getRequireAliases('app.core')['util']->getName());
    }

    public function test_same_alias_for_the_same_namespace_twice_is_allowed(): void
    {
        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('phel.string'), Keyword::create('as'), Symbol::create('s')]),
            Phel::vector([Symbol::create('phel.string'), Keyword::create('as'), Symbol::create('s')]),
        ), NodeEnvironment::empty());

        self::assertSame('phel.string', $this->globalEnv->getRequireAliases('app.core')['s']->getName());
    }

    public function test_same_alias_for_a_clojure_namespace_and_its_phel_target_is_allowed(): void
    {
        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('phel.string'), Keyword::create('as'), Symbol::create('s')]),
            Phel::vector([Symbol::create('clojure.string'), Keyword::create('as'), Symbol::create('s')]),
        ), NodeEnvironment::empty());

        self::assertArrayHasKey('s', $this->globalEnv->getRequireAliases('app.core'));
    }

    public function test_reevaluated_ns_may_point_an_alias_at_another_namespace(): void
    {
        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('phel.string'), Keyword::create('as'), Symbol::create('s')]),
        ), NodeEnvironment::empty());
        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('phel.json'), Keyword::create('as'), Symbol::create('s')]),
        ), NodeEnvironment::empty());

        self::assertSame('phel.json', $this->globalEnv->getRequireAliases('app.core')['s']->getName());
    }

    public function test_reevaluated_ns_may_import_another_class_under_the_same_alias(): void
    {
        foreach (['DateTime', 'DateTimeImmutable'] as $class) {
            new NsSymbol($this->analyzer)->analyze(Phel::list([
                Symbol::create(Symbol::NAME_NS),
                Symbol::create('app.core'),
                Phel::list([Keyword::create('use'), Symbol::create($class), Keyword::create('as'), Symbol::create('d')]),
            ]), NodeEnvironment::empty());
        }

        self::assertSame('\\DateTimeImmutable', $this->globalEnv->getUseAliases('app.core')['d']->getName());
    }

    public function test_use_clauses_cannot_import_different_classes_under_the_same_alias(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Alias 'd' already names \\DateTime in app.core, so it cannot also name \\DateTimeImmutable.");

        new NsSymbol($this->analyzer)->analyze(Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([Keyword::create('use'), Symbol::create('DateTime'), Keyword::create('as'), Symbol::create('d')]),
            Phel::list([Keyword::create('use'), Symbol::create('DateTimeImmutable'), Keyword::create('as'), Symbol::create('d')]),
        ]), NodeEnvironment::empty());
    }

    public function test_name_referred_from_two_namespaces_fails_at_the_second_refer(): void
    {
        Phel::addDefinition('app.a', 'f', 'aValue', Phel::map());
        Phel::addDefinition('app.b', 'f', 'bValue', Phel::map());
        $secondRefer = Symbol::create('f');
        $secondRefer->setStartLocation(new SourceLocation('/app/core.phel', 4, 30));

        try {
            new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
                Phel::vector([Symbol::create('app.a'), Keyword::create('refer'), Phel::vector([Symbol::create('f')])]),
                Phel::vector([Symbol::create('app.b'), Keyword::create('refer'), Phel::vector([$secondRefer])]),
            ), NodeEnvironment::empty());
            self::fail('Expected an AnalyzerException.');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame(
                "'f' is already referred from app.a in app.core, so it cannot also be referred from app.b.",
                $analyzerException->getMessage(),
            );
            self::assertSame(ErrorCode::DUPLICATE_DEFINITION, $analyzerException->getErrorCode());
            self::assertSame(4, $analyzerException->getStartLocation()?->getLine());
            self::assertSame(30, $analyzerException->getStartLocation()?->getColumn());
        }
    }

    public function test_same_name_referred_from_the_same_namespace_twice_is_allowed(): void
    {
        Phel::addDefinition('app.a', 'f', 'aValue', Phel::map());

        new NsSymbol($this->analyzer)->analyze($this->nsRequiring(
            Phel::vector([Symbol::create('app.a'), Keyword::create('refer'), Phel::vector([Symbol::create('f'), Symbol::create('f')])]),
            Phel::vector([Symbol::create('app.a'), Keyword::create('refer'), Phel::vector([Symbol::create('f')])]),
        ), NodeEnvironment::empty());

        self::assertSame('app.a', $this->globalEnv->getRefers('app.core')['f']->getName());
    }

    public function test_a_docstring_after_the_name_is_accepted(): void
    {
        $node = $this->analyzeNs(Symbol::create('app.core'), 'Docs.', Phel::list([Keyword::create('require'), Symbol::create('app.a')]));

        self::assertSame('app.core', $node->getNamespace());
        self::assertSame('app.a', $node->getRequireNs()[1]->getName());
    }

    public function test_an_attr_map_after_the_name_or_the_docstring_is_accepted(): void
    {
        $map = Phel::map(Keyword::create('author'), 'me');

        self::assertSame('app.core', $this->analyzeNs(Symbol::create('app.core'), $map)->getNamespace());
        self::assertSame('app.core', $this->analyzeNs(Symbol::create('app.core'), 'Docs.', $map)->getNamespace());
    }

    public function test_a_string_after_the_first_reference_fails(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Import in 'ns must be Lists.");

        $this->analyzeNs(Symbol::create('app.core'), Phel::list([Keyword::create('require'), Symbol::create('app.a')]), 'Docs.');
    }

    public function test_a_map_after_the_first_reference_fails(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Import in 'ns must be Lists.");

        $this->analyzeNs(Symbol::create('app.core'), Phel::list([Keyword::create('require'), Symbol::create('app.a')]), Phel::map(Keyword::create('a'), 1));
    }

    public function test_a_second_docstring_fails(): void
    {
        $this->expectException(AnalyzerException::class);

        $this->analyzeNs(Symbol::create('app.core'), 'One.', 'Two.');
    }

    public function test_refer_clojure_exclude_hides_the_listed_core_names(): void
    {
        $this->analyzeNs(Symbol::create('app.core'), $this->referClojure('exclude', ['inc']));

        self::assertFalse($this->globalEnv->isCoreNameReferred('app.core', 'inc'));
        self::assertTrue($this->globalEnv->isCoreNameReferred('app.core', 'dec'));
        self::assertTrue($this->globalEnv->isCoreNameReferred('other.ns', 'inc'));
    }

    public function test_refer_clojure_only_hides_every_unlisted_core_name(): void
    {
        $this->analyzeNs(Symbol::create('app.core'), $this->referClojure('only', ['inc']));

        self::assertTrue($this->globalEnv->isCoreNameReferred('app.core', 'inc'));
        self::assertFalse($this->globalEnv->isCoreNameReferred('app.core', 'dec'));
    }

    public function test_refer_clojure_applies_only_and_exclude_together(): void
    {
        $this->analyzeNs(Symbol::create('app.core'), Phel::list([
            Keyword::create('refer-clojure'),
            Keyword::create('only'),
            Phel::vector([Symbol::create('inc'), Symbol::create('dec')]),
            Keyword::create('exclude'),
            Phel::vector([Symbol::create('inc')]),
        ]));

        self::assertFalse($this->globalEnv->isCoreNameReferred('app.core', 'inc'));
        self::assertTrue($this->globalEnv->isCoreNameReferred('app.core', 'dec'));
        self::assertFalse($this->globalEnv->isCoreNameReferred('app.core', 'first'));
    }

    public function test_refer_clojure_exclude_before_only_gives_the_same_result(): void
    {
        $this->analyzeNs(Symbol::create('app.core'), Phel::list([
            Keyword::create('refer-clojure'),
            Keyword::create('exclude'),
            Phel::vector([Symbol::create('inc')]),
            Keyword::create('only'),
            Phel::vector([Symbol::create('inc'), Symbol::create('dec')]),
        ]));

        self::assertFalse($this->globalEnv->isCoreNameReferred('app.core', 'inc'));
        self::assertTrue($this->globalEnv->isCoreNameReferred('app.core', 'dec'));
    }

    public function test_refer_clojure_without_options_keeps_every_core_name(): void
    {
        $this->analyzeNs(Symbol::create('app.core'), Phel::list([Keyword::create('refer-clojure')]));

        self::assertTrue($this->globalEnv->isCoreNameReferred('app.core', 'inc'));
    }

    public function test_refer_clojure_rename_is_rejected(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage(':rename is not supported');

        $this->analyzeNs(Symbol::create('app.core'), Phel::list([
            Keyword::create('refer-clojure'),
            Keyword::create('rename'),
            Phel::map(Symbol::create('inc'), Symbol::create('plus-one')),
        ]));
    }

    public function test_refer_clojure_exclude_needs_a_vector_of_symbols(): void
    {
        $this->expectException(AnalyzerException::class);

        $this->analyzeNs(Symbol::create('app.core'), Phel::list([
            Keyword::create('refer-clojure'),
            Keyword::create('exclude'),
            Phel::vector(['inc']),
        ]));
    }

    public function test_reevaluating_the_namespace_resets_the_exclusion(): void
    {
        $this->analyzeNs(Symbol::create('app.core'), $this->referClojure('exclude', ['inc']));
        $this->analyzeNs(Symbol::create('app.core'));

        self::assertTrue($this->globalEnv->isCoreNameReferred('app.core', 'inc'));
    }

    public function test_an_excluded_core_name_no_longer_resolves_bare(): void
    {
        $this->globalEnv->addDefinition('phel.core', Symbol::create('inc'));
        $this->globalEnv->addDefinition('phel.core', Symbol::create('dec'));
        $this->analyzeNs(Symbol::create('app.core'), $this->referClojure('exclude', ['inc']));

        self::assertNotInstanceOf(GlobalVarNode::class, $this->globalEnv->resolve(Symbol::create('inc'), NodeEnvironment::empty()));
        self::assertInstanceOf(GlobalVarNode::class, $this->globalEnv->resolve(Symbol::create('dec'), NodeEnvironment::empty()));
        self::assertInstanceOf(GlobalVarNode::class, $this->globalEnv->resolve(Symbol::createForNamespace('phel.core', 'inc'), NodeEnvironment::empty()));
    }

    private function analyzeNs(mixed ...$args): NsNode
    {
        return new NsSymbol($this->analyzer)->analyze(
            Phel::list([Symbol::create(Symbol::NAME_NS), ...$args]),
            NodeEnvironment::empty(),
        );
    }

    /**
     * @param list<string> $names
     */
    private function referClojure(string $option, array $names): PersistentListInterface
    {
        return Phel::list([
            Keyword::create('refer-clojure'),
            Keyword::create($option),
            Phel::vector(array_map(Symbol::create(...), $names)),
        ]);
    }

    private function nsRequiring(mixed ...$entries): PersistentListInterface
    {
        return Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([Keyword::create('require'), ...$entries]),
        ]);
    }

    /**
     * @param list<string> $names
     */
    private function nsReferring(string $requiredNs, array $names): PersistentListInterface
    {
        return Phel::list([
            Symbol::create(Symbol::NAME_NS),
            Symbol::create('app.core'),
            Phel::list([
                Keyword::create('require'),
                Phel::vector([
                    Symbol::create($requiredNs),
                    Keyword::create('refer'),
                    Phel::vector(array_map(Symbol::create(...), $names)),
                ]),
            ]),
        ]);
    }

    private function locatedSymbol(string $name, string $file): Symbol
    {
        $symbol = Symbol::create($name);
        $symbol->setStartLocation(new SourceLocation($file, 1, 1));

        return $symbol;
    }
}
