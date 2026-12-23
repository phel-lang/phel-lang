<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Api;

use Phel\Shared\Api\Definition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DefinitionTest extends TestCase
{
    public function test_it_builds_full_name_from_namespace_and_name(): void
    {
        $definition = $this->makeDefinition('user\\foo', 'bar');

        self::assertSame('user\\foo/bar', $definition->fullName());
    }

    public function test_it_serializes_to_array(): void
    {
        $definition = new Definition(
            namespace: 'user\\foo',
            name: 'bar',
            uri: 'foo.phel',
            line: 3,
            col: 5,
            kind: Definition::KIND_DEFN,
            signature: ['[x y]'],
            docstring: 'adds',
            private: false,
        );

        self::assertSame([
            'namespace' => 'user\\foo',
            'name' => 'bar',
            'uri' => 'foo.phel',
            'line' => 3,
            'col' => 5,
            'kind' => 'defn',
            'signature' => ['[x y]'],
            'docstring' => 'adds',
            'private' => false,
            'deprecated' => '',
            'derivedFrom' => '',
            'owner' => '',
        ], $definition->toArray());
    }

    public function test_it_serializes_the_deprecation_reason(): void
    {
        $definition = new Definition(
            namespace: 'phel\\core',
            name: 'set-meta!',
            uri: 'core.phel',
            line: 1,
            col: 1,
            kind: Definition::KIND_DEF,
            signature: [],
            docstring: '',
            private: false,
            deprecated: '0.32.0',
        );

        self::assertTrue($definition->isDeprecated());
        self::assertSame('0.32.0', $definition->toArray()['deprecated']);
    }

    public function test_a_definition_without_the_metadata_is_not_deprecated(): void
    {
        self::assertFalse($this->makeDefinition('user', 'bar')->isDeprecated());
    }

    #[DataProvider('provideDerivedNames')]
    public function test_a_derived_name_follows_the_written_one(string $name, string $writtenName, string $newWrittenName, string $newName): void
    {
        $definition = new Definition('app.main', $name, 'main.phel', 1, 1, Definition::KIND_DEFN, [], '', false, derivedFrom: $writtenName);

        self::assertSame($writtenName, $definition->writtenName());
        self::assertSame($newName, $definition->nameAfter($newWrittenName));
        self::assertSame($newWrittenName, $definition->writtenNameFor($newName));
        self::assertNull($definition->writtenNameFor($newWrittenName));
        self::assertNull($definition->writtenNameFor($definition->nameAfter('')));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideDerivedNames(): iterable
    {
        yield 'constructor' => ['->Point', 'Point', 'Dot', '->Dot'];
        yield 'constructor from a map' => ['map->Point', 'Point', 'Dot', 'map->Dot'];
        yield 'predicate' => ['Point?', 'Point', 'Dot', 'Dot?'];
        yield 'a record with the name map' => ['map->map', 'map', 'pam', 'map->pam'];
        yield 'letters of two bytes' => ['->Größe', 'Größe', 'Maß', '->Maß'];
    }

    public function test_a_written_name_can_be_any_other(): void
    {
        $definition = $this->makeDefinition('app.main', 'total');

        self::assertSame(['total', 'sum', 'sum'], [$definition->writtenName(), $definition->nameAfter('sum'), $definition->writtenNameFor('sum')]);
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
