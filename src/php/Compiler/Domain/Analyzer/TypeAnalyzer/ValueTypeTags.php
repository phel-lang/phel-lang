<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer;

use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;

use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * The type tag of a value that is known at compile time, for a binding and for
 * a return type alike.
 *
 * A class is rooted, with a leading backslash. A generated file declares its
 * own `namespace`, and an unrooted `Phel\Lang\...` in a return type resolves
 * against it: PHP then raises
 * `Return value must be of type <ns>\Phel\Lang\...`. Same reason
 * {@see \Phel\Shared\TagResolver::rootClassReferences()} roots a dotted tag;
 * these carry no dot, so they must arrive rooted.
 *
 * @internal
 */
final class ValueTypeTags
{
    public const string VECTOR = '\\' . PersistentVectorInterface::class;

    public const string MAP = '\\' . PersistentMapInterface::class;

    public const string SET = '\\' . PersistentHashSetInterface::class;

    private const string LIST = '\\' . PersistentListInterface::class;

    /**
     * `phel.core` constructors whose result type is fixed by the callee alone.
     * `ConstructorSpecialization` lowers on the same names: each has exactly
     * one meaning, so the type is provable without looking at the arguments.
     * `queue` is absent: it has no interface, only a concrete
     * `Phel\Lang\Collections\Queue\PersistentQueue`, and the collection
     * specialisations dispatch on the interfaces.
     *
     * @var array<string, string>
     */
    private const array CORE_CONSTRUCTORS = [
        'vector' => self::VECTOR,
        'list' => self::LIST,
        'hash-map' => self::MAP,
        'array-map' => self::MAP,
    ];

    public static function ofCoreConstructor(string $name): ?string
    {
        return self::CORE_CONSTRUCTORS[$name] ?? null;
    }

    public static function ofLiteral(mixed $value): ?string
    {
        return match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_bool($value) => 'bool',
            is_string($value) => 'string',
            // A collection literal arrives here already built: the constant
            // folder hoists `[1 2 3]` to a `\Phel::vector(...)` evaluated once.
            // So its interface is read off the value, not inferred.
            $value instanceof PersistentVectorInterface => self::VECTOR,
            $value instanceof PersistentMapInterface => self::MAP,
            $value instanceof PersistentHashSetInterface => self::SET,
            $value instanceof PersistentListInterface => self::LIST,
            default => null,
        };
    }
}
