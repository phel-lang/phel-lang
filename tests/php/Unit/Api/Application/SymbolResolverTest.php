<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Phel\Api\Application\SymbolResolver;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\ProjectIndex;
use PHPUnit\Framework\TestCase;

final class SymbolResolverTest extends TestCase
{
    public function test_it_resolves_qualified_symbol(): void
    {
        $resolver = new SymbolResolver();
        $index = $this->indexWith([$this->makeDefinition('user\\foo', 'bar')]);

        $def = $resolver->resolve($index, 'user\\other', 'user\\foo/bar');

        self::assertNotNull($def);
        self::assertSame('user\\foo/bar', $def->fullName());
    }

    public function test_it_resolves_in_current_namespace(): void
    {
        $resolver = new SymbolResolver();
        $index = $this->indexWith([$this->makeDefinition('user\\foo', 'bar')]);

        $def = $resolver->resolve($index, 'user\\foo', 'bar');

        self::assertNotNull($def);
        self::assertSame('bar', $def->name);
    }

    public function test_it_resolves_an_alias_and_a_referred_name_through_the_namespace_requires(): void
    {
        $resolver = new SymbolResolver();
        $definitions = [];
        foreach ([$this->makeDefinition('app.user-repository', 'find-user'), $this->makeDefinition('other.ns', 'find-user')] as $definition) {
            $definitions[$definition->fullName()] = $definition;
        }

        $index = new ProjectIndex($definitions, [], [], [
            'app.main' => ['aliases' => ['repo' => 'app.user-repository'], 'refers' => ['find-user' => 'app.user-repository']],
        ]);

        self::assertSame('app.user-repository/find-user', $resolver->resolve($index, 'app.main', 'repo/find-user')?->fullName());
        self::assertSame('app.user-repository/find-user', $resolver->resolve($index, 'app.main', 'find-user')?->fullName());
        self::assertNull($resolver->resolve($index, 'app.main', 'nope/find-user'));
    }

    public function test_a_required_name_matches_its_namespace_in_either_spelling_and_never_another(): void
    {
        $resolver = new SymbolResolver();
        $definitions = [];
        foreach ([$this->makeDefinition('app.a', 'add'), $this->makeDefinition('app\\calc', 'add')] as $definition) {
            $definitions[$definition->fullName()] = $definition;
        }

        $index = new ProjectIndex($definitions, [], [], [
            'app.main' => ['aliases' => ['c' => 'app.calc'], 'refers' => ['add' => 'app.calc', 'sub' => 'app.calc']],
        ]);

        self::assertSame('app\\calc/add', $resolver->resolve($index, 'app.main', 'c/add')?->fullName());
        self::assertSame('app\\calc/add', $resolver->resolve($index, 'app.main', 'add')?->fullName());
        self::assertNull($resolver->resolve($index, 'app.main', 'sub'), 'a referred name its namespace lacks');
    }

    public function test_it_falls_back_to_unqualified_lookup(): void
    {
        $resolver = new SymbolResolver();
        $index = $this->indexWith([$this->makeDefinition('user\\foo', 'unique-name')]);

        $def = $resolver->resolve($index, 'other', 'unique-name');

        self::assertNotNull($def);
    }

    public function test_it_returns_null_for_missing_symbol(): void
    {
        $resolver = new SymbolResolver();
        $index = $this->indexWith([]);

        self::assertNull($resolver->resolve($index, 'user', 'missing'));
    }

    /**
     * @param list<Definition> $definitions
     */
    private function indexWith(array $definitions): ProjectIndex
    {
        $map = [];
        foreach ($definitions as $def) {
            $map[$def->fullName()] = $def;
        }

        return new ProjectIndex($map);
    }

    private function makeDefinition(string $namespace, string $name): Definition
    {
        return new Definition(
            namespace: $namespace,
            name: $name,
            uri: 'x.phel',
            line: 1,
            col: 1,
            kind: Definition::KIND_DEFN,
            signature: [],
            docstring: '',
            private: false,
        );
    }
}
