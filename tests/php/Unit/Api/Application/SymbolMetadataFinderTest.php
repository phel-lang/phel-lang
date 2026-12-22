<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Phel;
use Phel\Api\Application\SymbolMetadataFinder;
use Phel\Api\Domain\PhelFnNormalizerInterface;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\Munge;
use PHPUnit\Framework\TestCase;

use function array_map;

final class SymbolMetadataFinderTest extends TestCase
{
    private SymbolMetadataFinder $finder;

    public static function tearDownAfterClass(): void
    {
        Registry::getInstance()->clear();
    }

    protected function setUp(): void
    {
        Registry::getInstance()->clear();
        $catalog = $this->createStub(PhelFnNormalizerInterface::class);
        $catalog->method('getPhelFunctions')->willReturn([]);
        $this->finder = new SymbolMetadataFinder(new Munge(), $catalog);
    }

    public function test_it_returns_null_for_empty_symbol(): void
    {
        self::assertNull($this->finder->find(''));
    }

    public function test_it_returns_null_for_unknown_symbol(): void
    {
        self::assertNull($this->finder->find('does-not-exist'));
    }

    public function test_it_resolves_bare_symbol_in_current_namespace(): void
    {
        $this->register('user', 'greet', [
            'doc' => 'Says hi',
            'arglists' => $this->arglists(['name']),
        ], file: '/tmp/user.phel', line: 7);

        $fn = $this->finder->find('greet', 'user');

        self::assertNotNull($fn);
        self::assertSame('user', $fn->namespace);
        self::assertSame('greet', $fn->name);
        self::assertSame('Says hi', $fn->doc);
        self::assertSame(['(greet name)'], $fn->signatures);
        self::assertSame('/tmp/user.phel', $fn->file);
        self::assertSame(7, $fn->line);
    }

    public function test_it_falls_back_to_phel_core_for_bare_symbols(): void
    {
        $this->register('phel.core', 'map', [
            'doc' => 'Maps',
            'arglists' => $this->arglists(['f', '&', 'colls']),
        ]);

        $fn = $this->finder->find('map', 'user');

        self::assertNotNull($fn);
        self::assertSame('phel.core', $fn->namespace);
        self::assertSame(['(map f & colls)'], $fn->signatures);
    }

    public function test_it_resolves_qualified_symbol_with_dot_separator(): void
    {
        $this->register('phel.string', 'upper-case', [
            'doc' => 'Uppercases',
            'arglists' => $this->arglists(['s']),
        ]);

        $fn = $this->finder->find('phel.string/upper-case');

        self::assertNotNull($fn);
        self::assertSame('phel.string', $fn->namespace);
        self::assertSame('upper-case', $fn->name);
    }

    public function test_it_resolves_qualified_symbol_with_backslash_separator(): void
    {
        $this->register('phel.string', 'upper-case', [
            'doc' => 'Uppercases',
            'arglists' => $this->arglists(['s']),
        ]);

        $fn = $this->finder->find('phel\\string/upper-case');

        self::assertNotNull($fn);
        self::assertSame('phel.string', $fn->namespace);
        self::assertSame('upper-case', $fn->name);
    }

    public function test_it_handles_multi_arity_arglists(): void
    {
        $this->register('user', 'multi', [
            'doc' => '',
            'arglists' => $this->arglists([], ['x'], ['x', 'y']),
        ]);

        $fn = $this->finder->find('multi', 'user');

        self::assertNotNull($fn);
        self::assertSame(['(multi)', '(multi x)', '(multi x y)'], $fn->signatures);
    }

    public function test_it_falls_back_to_docstring_signatures_when_arglists_missing(): void
    {
        $this->register('user', 'doc-only', [
            'doc' => "```phel\n(doc-only x)\n```\nDescribes.",
        ]);

        $fn = $this->finder->find('doc-only', 'user');

        self::assertNotNull($fn);
        self::assertSame(['(doc-only x)'], $fn->signatures);
    }

    public function test_it_scans_all_namespaces_as_last_resort(): void
    {
        $this->register('totally.elsewhere', 'unique-name', [
            'doc' => '',
            'arglists' => $this->arglists([]),
        ]);

        $fn = $this->finder->find('unique-name', 'user');

        self::assertNotNull($fn);
        self::assertSame('totally.elsewhere', $fn->namespace);
    }

    public function test_it_reads_names_through_the_imports_of_the_namespace(): void
    {
        foreach (['aaa.first', 'phel.string', 'shop.cart'] as $namespace) {
            $this->register($namespace, 'join', ['doc' => $namespace]);
        }

        $this->register('aaa.first', 'render', ['doc' => 'the first namespace that has one']);
        $this->register('shop.view', 'render', ['doc' => 'the imported one']);

        $environment = new GlobalEnvironment();
        $environment->addRequireAlias('shop.cart', Symbol::create('str'), Symbol::create('phel.string'));
        $environment->addRefer('shop.cart', Symbol::create('render'), Symbol::create('shop.view'));
        $finder = new SymbolMetadataFinder(new Munge(), $this->createStub(PhelFnNormalizerInterface::class), $environment);

        self::assertSame('phel.string', $finder->find('str/join', 'shop.cart')?->namespace);
        self::assertSame('shop.cart', $finder->find('join', 'shop.cart')?->namespace);
        self::assertSame('shop.view', $finder->find('render', 'shop.cart')?->namespace);
        self::assertNull($finder->find('str/join', 'elsewhere'), 'an alias of another namespace');
    }

    public function test_what_was_typed_at_a_prompt_has_no_file(): void
    {
        $this->register('user', 'typed', ['doc' => ''], file: 'string', line: 3);

        $fn = $this->finder->find('typed', 'user');

        self::assertSame(['', 0], [$fn?->file, $fn?->line]);
    }

    public function test_it_ignores_the_old_string_arglists_key(): void
    {
        $munge = new Munge();
        $meta = TypeFactory::getInstance()->persistentMapFromKVs('arglists', '[n]');
        Registry::getInstance()->addDefinition(
            $munge->encodeRegistryKey('user'),
            $munge->encode('old-shape'),
            null,
            $meta,
        );

        $fn = $this->finder->find('old-shape', 'user');

        self::assertNotNull($fn);
        self::assertSame([], $fn->signatures);
    }

    public function test_it_falls_back_to_static_catalog_for_native_special_forms(): void
    {
        $native = new PhelFunction(
            namespace: 'core',
            name: 'def',
            doc: 'Binds a value',
            signatures: ['(def name meta? value)'],
            description: '',
        );

        $catalog = $this->createStub(PhelFnNormalizerInterface::class);
        $catalog->method('getPhelFunctions')->willReturn([$native]);

        $finder = new SymbolMetadataFinder(new Munge(), $catalog);

        $fn = $finder->find('def', 'user');

        self::assertNotNull($fn);
        self::assertSame('def', $fn->name);
        self::assertSame('core', $fn->namespace);
    }

    /**
     * @param list<string> ...$arities
     *
     * @return PersistentListInterface<mixed>
     */
    private function arglists(array ...$arities): PersistentListInterface
    {
        return Phel::list(array_map(
            static fn(array $params): PersistentVectorInterface => Phel::vector(array_map(Symbol::create(...), $params)),
            $arities,
        ));
    }

    /**
     * @param array<string, mixed> $metaPairs
     */
    private function register(
        string $ns,
        string $name,
        array $metaPairs,
        ?string $file = null,
        ?int $line = null,
    ): void {
        $munge = new Munge();
        $encodedNs = $munge->encodeRegistryKey($ns);
        $encodedName = $munge->encode($name);

        $kvs = [];
        foreach ($metaPairs as $key => $value) {
            $kvs[] = Keyword::create($key);
            $kvs[] = $value;
        }

        if ($file !== null || $line !== null) {
            $location = TypeFactory::getInstance()->persistentMapFromKVs(
                Keyword::create('file'),
                $file ?? '',
                Keyword::create('line'),
                $line ?? 0,
            );
            $kvs[] = Keyword::create('start-location');
            $kvs[] = $location;
        }

        $meta = TypeFactory::getInstance()->persistentMapFromKVs(...$kvs);
        Registry::getInstance()->addDefinition($encodedNs, $encodedName, null, $meta);
    }
}
