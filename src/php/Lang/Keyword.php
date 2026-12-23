<?php

declare(strict_types=1);

namespace Phel\Lang;

use ArrayAccess;
use InvalidArgumentException;
use Override;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;

use function is_string;
use function sprintf;
use function strcmp;

/**
 * @extends AbstractType<string>
 */
final class Keyword extends AbstractType implements IdenticalInterface, FnInterface, NamedInterface
{
    /**
     * Whether `unserialize` or `clone` made a second object of a keyword. Generated
     * code compares a keyword with `===`, and asks {@see self::equals()} only then.
     *
     * @internal
     */
    public static bool $hasCopies = false;
    /**
     * Keyed by namespace then name, so (ns nil, name "a/b") and (ns "a",
     * name "b") never share a slot. Keywords without a namespace live in
     * their own pool, since any string, NUL included, is a valid namespace.
     *
     * @var array<string, array<string, self>>
     */
    private static array $internPool = [];

    /** @var array<string, self> */
    private static array $noNamespacePool = [];

    private readonly int $hash;

    private function __construct(
        private readonly ?string $namespace,
        private readonly string $name,
    ) {
        $this->hash = self::hashOf($namespace, $name);
    }

    /**
     * Keyword-as-accessor. `nil` target returns the default (matches
     * `(:k nil)` returning nil) instead of raising `TypeError`.
     */
    public function __invoke(
        mixed $obj,
        mixed $default = null,
    ): mixed {
        if ($obj instanceof ArrayAccess) {
            if ($obj instanceof ContainsInterface) {
                return $obj->contains($this) ? $obj[$this] : $default;
            }

            return $obj[$this] ?? $default;
        }

        if ($obj instanceof PersistentHashSetInterface) {
            return $obj->contains($this) ? $this : $default;
        }

        return $default;
    }

    #[Override]
    public function __toString(): string
    {
        return ':' . $this->getFullName();
    }

    /**
     * A keyword out of a session or a cache is a new object. It is the interned
     * one when nobody used the keyword before.
     *
     * @internal
     *
     * @param array<string, mixed> $data the properties, as PHP names private ones
     */
    public function __unserialize(array $data): void
    {
        $property = "\0" . self::class . "\0";
        $namespace = $data[$property . 'namespace'] ?? null;
        $name = $data[$property . 'name'] ?? null;
        $this->namespace = is_string($namespace) ? $namespace : null;
        $this->name = is_string($name) ? $name : '';
        $this->hash = self::hashOf($this->namespace, $this->name);

        $interned = $this->namespace === null
            ? self::$noNamespacePool[$this->name] ??= $this
            : self::$internPool[$this->namespace][$this->name] ??= $this;
        self::$hasCopies = self::$hasCopies || $interned !== $this;
    }

    /**
     * @internal
     */
    public function __clone(): void
    {
        self::$hasCopies = true;
    }

    /**
     * When no namespace is given, the name is split on the first `/` exactly
     * like {@see Symbol::create}, so `(keyword "a/b/c")` yields namespace `a`
     * and name `b/c` (Clojure-aligned). An explicit namespace keeps the name
     * verbatim.
     */
    public static function create(string $name, ?string $namespace = null): self
    {
        if ($namespace === null) {
            $pos = strpos($name, '/');

            if ($pos !== false && $name !== '/') {
                return self::intern(substr($name, 0, $pos), substr($name, $pos + 1));
            }
        }

        return self::intern($namespace, $name);
    }

    /**
     * Verbatim constructor mirroring {@see Symbol::createForNamespace}: the
     * name is never split, so `createForNamespace(null, 'a/b')` is an
     * unqualified keyword named `a/b`.
     */
    public static function createForNamespace(?string $namespace, string $name): self
    {
        return self::intern($namespace, $name);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getNamespace(): ?string
    {
        return $this->namespace;
    }

    public function getFullName(): string
    {
        if ($this->namespace !== null) {
            return $this->namespace . '/' . $this->name;
        }

        return $this->name;
    }

    /**
     * The order of `compare` and of sorted collections: a keyword without a
     * namespace first, then by namespace, then by name, each by bytes as
     * `strcmp` reads them, never as numbers.
     */
    public function compareTo(self $other): int
    {
        if ($this === $other) {
            return 0;
        }

        if ($this->namespace !== $other->namespace) {
            if ($this->namespace === null) {
                return -1;
            }

            if ($other->namespace === null) {
                return 1;
            }

            return strcmp($this->namespace, $other->namespace) <=> 0;
        }

        return strcmp($this->name, $other->name) <=> 0;
    }

    public function hash(): int
    {
        return $this->hash;
    }

    public function equals(mixed $other): bool
    {
        // Value-based, not identity: keywords are interned so value-equal
        // keywords are normally the same instance, but `unserialize` rebuilds a
        // Keyword outside the intern pool (the read-result cache serializes live
        // keyword-keyed maps). A deserialized `:macro` key must still compare
        // equal to a freshly-created `Keyword::create("macro")`, or map lookups
        // against cached forms silently miss. Mirrors `Symbol::equals`.
        return $this === $other
            || ($other instanceof self
                && $this->name === $other->name
                && $this->namespace === $other->namespace);
    }

    public function identical(mixed $other): bool
    {
        return $this === $other;
    }

    /**
     * Keywords carry no metadata, as in Clojure: they are interned, so a copy
     * with metadata would stop being identical to the keyword it names.
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getMeta(): ?PersistentMapInterface
    {
        return null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @throws InvalidArgumentException always
     */
    public function withMeta(?PersistentMapInterface $meta): never
    {
        throw new InvalidArgumentException(sprintf('Keyword %s cannot carry metadata', $this->__toString()));
    }

    /**
     * Interned keywords are shared instances — source location is
     * per-occurrence, not per-keyword, so mutation must be suppressed.
     */
    #[Override]
    public function setStartLocation(?SourceLocation $startLocation): static
    {
        return $this;
    }

    #[Override]
    public function setEndLocation(?SourceLocation $endLocation): static
    {
        return $this;
    }

    private static function hashOf(?string $namespace, string $name): int
    {
        return $namespace !== null
            ? crc32(':' . $namespace . '/' . $name)
            : crc32(':' . $name);
    }

    private static function intern(?string $namespace, string $name): self
    {
        if ($namespace === null) {
            return self::$noNamespacePool[$name] ??= new self(null, $name);
        }

        return self::$internPool[$namespace][$name] ??= new self($namespace, $name);
    }
}
