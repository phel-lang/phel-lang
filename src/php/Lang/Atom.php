<?php

declare(strict_types=1);

namespace Phel\Lang;

use InvalidArgumentException;
use Phel\Lang\Collections\Map\PersistentMapInterface;

use function is_callable;

/**
 * @template T
 *
 * @extends AbstractType<T>
 */
final class Atom extends AbstractType
{
    use MetaTrait;

    /**
     * Keyed by the Phel value passed to `add-watch`, so `:a/w` and `:b/w`
     * stay distinct. Null until the first watch is added.
     *
     * @var PersistentMapInterface<mixed, mixed>|null
     */
    private ?PersistentMapInterface $watches = null;

    /** @var (callable(T): mixed)|null */
    private $validator;

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     * @param T                                         $value
     */
    public function __construct(
        ?PersistentMapInterface $meta,
        private mixed $value,
    ) {
        $this->meta = $meta;
    }

    /**
     * @param T $value
     *
     * @return T
     */
    public function set(mixed $value): mixed
    {
        if ($this->validator !== null) {
            $this->validate($value);
        }

        $oldValue = $this->value;
        $this->value = $value;

        if ($this->watches instanceof PersistentMapInterface) {
            $this->notifyWatches($this->watches, $oldValue, $value);
        }

        return $this->value;
    }

    /**
     * @return T
     */
    public function deref()
    {
        return $this->value;
    }

    /**
     * @param callable(PersistentMapInterface<mixed, mixed>|null, mixed...): (PersistentMapInterface<mixed, mixed>|null) $f
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function alterMeta(callable $f, mixed ...$args): ?PersistentMapInterface
    {
        $this->meta = $f($this->meta, ...$args);

        return $this->meta;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function resetMeta(?PersistentMapInterface $meta): ?PersistentMapInterface
    {
        return $this->meta = $meta;
    }

    /**
     * @param callable(mixed, self<T>, T, T): void $fn called after every successful
     *                                                 {@see self::set()} with the watch key,
     *                                                 this atom, the old and the new value
     */
    public function addWatch(mixed $key, callable $fn): void
    {
        $watches = $this->watches ?? TypeFactory::getInstance()->persistentMapFromKVs();
        $this->watches = $watches->put($key, $fn);
    }

    public function removeWatch(mixed $key): void
    {
        if (!$this->watches instanceof PersistentMapInterface) {
            return;
        }

        $watches = $this->watches->remove($key);
        $this->watches = $watches->count() === 0 ? null : $watches;
    }

    /**
     * @param (callable(T): mixed)|null $fn the return value is checked for Phel truthiness,
     *                                      so any value is accepted
     */
    public function setValidator(?callable $fn): void
    {
        if ($fn !== null) {
            $this->validate($this->value, $fn);
        }

        $this->validator = $fn;
    }

    /**
     * @return (callable(T): mixed)|null
     */
    public function getValidator(): ?callable
    {
        return $this->validator;
    }

    /**
     * Atoms compare by identity (`===`), never by their dereferenced value.
     * This keeps watch callbacks and validators bound to the container itself,
     * so two distinct atoms holding equal values are still considered different.
     */
    public function equals(mixed $other): bool
    {
        return $this === $other;
    }

    public function hash(): int
    {
        return spl_object_id($this);
    }

    /**
     * @param T                         $value
     * @param (callable(T): mixed)|null $validator
     */
    private function validate(mixed $value, ?callable $validator = null): void
    {
        $fn = $validator ?? $this->validator;
        if ($fn !== null && !Truthy::isTruthy($fn($value))) {
            // Bounded on purpose: the rejected value can be an arbitrarily
            // deep or infinite structure, so only inherently small values are
            // printed and everything else degrades to its type name.
            throw new InvalidArgumentException(
                'Atom validator rejected the value: ' . TypeStringifier::describe($value),
            );
        }
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $watches  values are the callables `addWatch()` stored
     * @param T                                    $oldValue
     * @param T                                    $newValue
     */
    private function notifyWatches(PersistentMapInterface $watches, mixed $oldValue, mixed $newValue): void
    {
        foreach ($watches as $key => $callback) {
            if (is_callable($callback)) {
                $callback($key, $this, $oldValue, $newValue);
            }
        }
    }
}
