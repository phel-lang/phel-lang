<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Struct;

use Error;
use InvalidArgumentException;
use NoDiscard;
use Override;
use Phel\Lang\Collections\Exceptions\MethodNotSupportedException;
use Phel\Lang\Collections\Map\AbstractPersistentMap;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\ValueIdentity;
use Phel\Lang\Keyword;
use Phel\Lang\NamedInterface;
use Phel\Lang\TypeFactory;
use Phel\Shared\Munge;
use Phel\Shared\MungeInterface;

use Traversable;

use function count;
use function in_array;
use function is_string;
use function sprintf;

/**
 * @template TValue
 *
 * @extends AbstractPersistentMap<Keyword, TValue>
 */
abstract class AbstractPersistentStruct extends AbstractPersistentMap
{
    /** @var list<string> */
    protected const array ALLOWED_KEYS = [];

    /**
     * The fields marked `^:volatile-mutable` or `^:unsynchronized-mutable`,
     * which `setMutableField` may write.
     */
    protected const array MUTABLE_KEYS = [];

    /**
     * The private properties declared below. From this class `$this->{$name}` reaches
     * them, not a field of the same name, so such a field is read and written
     * through the subclass instead.
     */
    private const array PRIVATE_PROPERTIES = ['keyEncoder' => true];

    /**
     * Never read. Kept, holding one shared encoder, so a serialized struct
     * keeps the shape earlier versions write and read: an older payload loads
     * without a dynamic property, and an older runtime can load a newer one.
     */
    private MungeInterface $keyEncoder;

    public function __construct()
    {
        parent::__construct(
            TypeFactory::getInstance()->getHasher(),
            TypeFactory::getInstance()->getEqualizer(),
            null,
        );
        $this->keyEncoder = $this->sharedEncoder();
    }

    /**
     * Reads a field from outside the class, as `(.-x p)` does. The fields
     * stay protected, so PHP still refuses to write them. Left without a
     * return type so a struct's own `__get` can still override it.
     *
     * @return mixed
     */
    public function __get(string $name)
    {
        if ($this->isField($name)) {
            return isset(self::PRIVATE_PROPERTIES[$name]) ? $this->readShadowed($name) : $this->{$name};
        }

        throw new Error(sprintf('Undefined property: %s::$%s', static::class, $name));
    }

    /**
     * @return bool
     */
    public function __isset(string $name)
    {
        return $this->isField($name)
            && (isset(self::PRIVATE_PROPERTIES[$name]) ? $this->readShadowed($name) : $this->{$name}) !== null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function withMeta(?PersistentMapInterface $meta): static
    {
        $newInstance = clone $this;
        $newInstance->meta = $meta;
        return $newInstance;
    }

    public function contains($key): bool
    {
        $key = $this->normalizeOffset($key);

        return $key instanceof Keyword && in_array($key->getName(), static::ALLOWED_KEYS, true);
    }

    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function put($key, $value): PersistentMapInterface
    {
        $stringKey = $this->validateKey($key);

        if (isset(self::PRIVATE_PROPERTIES[$stringKey])) {
            if (ValueIdentity::isSame($this->readShadowed($stringKey), $value)) {
                return $this;
            }

            $newInstance = clone $this;
            $newInstance->writeShadowed($stringKey, $value);
            $newInstance->forgetHash();
            return $newInstance;
        }

        if (ValueIdentity::isSame($this->{$stringKey}, $value)) {
            return $this;
        }

        $newInstance = clone $this;
        $newInstance->{$stringKey} = $value;
        $newInstance->forgetHash();
        return $newInstance;
    }

    #[NoDiscard('the result is a new instance, the receiver is unchanged')]
    public function remove($key): PersistentMapInterface
    {
        if (!$this->contains($key)) {
            return $this;
        }

        /** @var PersistentMapInterface<Keyword, TValue> $result */
        $result = $this->toPersistentMapWithout($key);
        return $result;
    }

    public function count(): int
    {
        return count(static::ALLOWED_KEYS);
    }

    public function find($key)
    {
        $key = $this->normalizeOffset($key);
        if (!$key instanceof Keyword) {
            return null;
        }

        $stringKey = $this->validateKey($key);
        return isset(self::PRIVATE_PROPERTIES[$stringKey]) ? $this->readShadowed($stringKey) : $this->{$stringKey};
    }

    /**
     * Accepts a PHP-idiomatic string offset (`$s['x']`) in addition to a
     * keyword, so array access works from plain PHP. Keyword access is
     * unchanged.
     *
     * @param Keyword|string $offset
     */
    #[Override]
    public function offsetGet(mixed $offset): mixed
    {
        $key = $this->normalizeOffset($offset);

        return $key instanceof Keyword ? $this->find($key) : null;
    }

    /**
     * @param Keyword|string $offset
     */
    #[Override]
    public function offsetExists(mixed $offset): bool
    {
        $key = $this->normalizeOffset($offset);

        return $key instanceof Keyword && $this->contains($key);
    }

    public function getIterator(): Traversable
    {
        foreach ($this->encodedFields() as $field => $property) {
            yield Keyword::create((string) $field) => isset(self::PRIVATE_PROPERTIES[$property]) ? $this->readShadowed($property) : $this->{$property};
        }
    }

    public function asTransient(): never
    {
        throw new MethodNotSupportedException("Structs don't support transients");
    }

    #[Override]
    public function equals(mixed $other): bool
    {
        if (!$other instanceof static) {
            return false;
        }

        return parent::equals($other);
    }

    /**
     * Writes a field marked mutable in place, as `set!` does inside a
     * `deftype` method, and returns the value. Every other field stays
     * immutable. Do NOT rename: compiled `deftype` methods call it.
     */
    public function setMutableField(string $field, mixed $value): mixed
    {
        if (!in_array($field, static::MUTABLE_KEYS, true)) {
            throw new InvalidArgumentException(sprintf('Field %s of %s is not mutable', $field, static::class));
        }

        $property = $this->encodedFields()[$field] ?? $this->sharedEncoder()->encode($field);
        if (isset(self::PRIVATE_PROPERTIES[$property])) {
            $this->writeShadowed($property, $value);
        } else {
            $this->{$property} = $value;
        }

        $this->forgetHash();

        return $value;
    }

    /**
     * @return list<Keyword>
     */
    public function getAllowedKeys(): array
    {
        return array_map(
            static fn(string $k): Keyword => Keyword::create($k),
            static::ALLOWED_KEYS,
        );
    }

    protected function validateKey(Keyword $key): string
    {
        $property = $this->encodedFields()[$key->getName()] ?? null;
        if ($property !== null) {
            return $property;
        }

        $structName = static::class;
        throw new InvalidArgumentException(sprintf("This key '%s' is not allowed for struct %s", (string) $key, $structName));
    }

    private function isField(string $propertyName): bool
    {
        /** @var array<class-string, array<array-key, array-key>> $fieldsByProperty */
        static $fieldsByProperty = [];

        return isset(($fieldsByProperty[static::class] ??= array_flip($this->encodedFields()))[$propertyName]);
    }

    private function readShadowed(string $property): mixed
    {
        return (fn(): mixed => $this->{$property})->call($this);
    }

    private function writeShadowed(string $property, mixed $value): void
    {
        (function () use ($property, $value): void {
            $this->{$property} = $value;
        })->call($this);
    }

    private function sharedEncoder(): Munge
    {
        /** @var Munge|null $encoder */
        static $encoder = null;

        return $encoder ??= new Munge();
    }

    /**
     * PHP turns a numeric field name such as `-1` into an int key.
     *
     * @return array<array-key, string> field name => encoded property name
     */
    private function encodedFields(): array
    {
        /** @var array<class-string, array<array-key, string>> $tables */
        static $tables = [];

        if (!isset($tables[static::class])) {
            $munge = $this->sharedEncoder();
            $table = [];
            foreach (static::ALLOWED_KEYS as $field) {
                $table[$field] = $munge->encode($field);
            }

            $tables[static::class] = $table;
        }

        return $tables[static::class];
    }

    /**
     * Coerces an offset to the keyword used as the struct key: a keyword passes
     * through, a string or any named value (e.g. a symbol) maps by name —
     * consistent with `find`/`contains`, which already match by name. Any other
     * key type yields null so the lookup misses instead of raising a TypeError.
     */
    private function normalizeOffset(mixed $offset): ?Keyword
    {
        if ($offset instanceof Keyword) {
            return $offset;
        }

        if (is_string($offset)) {
            return Keyword::create($offset);
        }

        if ($offset instanceof NamedInterface) {
            return Keyword::create($offset->getName());
        }

        return null;
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function toPersistentMapWithout(Keyword $key): PersistentMapInterface
    {
        $kvs = [];
        foreach (static::ALLOWED_KEYS as $allowedKey) {
            $entryKey = Keyword::create($allowedKey);
            if ($this->equalizer->equals($entryKey, $key)) {
                continue;
            }

            $kvs[] = $entryKey;
            $property = $this->encodedFields()[$allowedKey];
            $kvs[] = isset(self::PRIVATE_PROPERTIES[$property]) ? $this->readShadowed($property) : $this->{$property};
        }

        return TypeFactory::getInstance()->persistentMapFromArray($kvs)->withMeta($this->meta);
    }
}
