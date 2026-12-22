<?php

declare(strict_types=1);

use Phel\Lang\AbstractFn;
use Phel\Lang\Atom;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Queue\PersistentQueue;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\DynamicScope;
use Phel\Lang\ForeignFn;
use Phel\Lang\Keyword;
use Phel\Lang\PhelVarStateRegistry;
use Phel\Lang\Registry;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use Phel\Phel as InternalPhel;
use Phel\Run\RunFacade;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceFiles;

/**
 * Public API for Phel.
 *
 * @mixin Registry
 */
final class Phel extends InternalPhel
{
    /**
     * Proxy undefined static method calls to
     * - {@see Registry} singleton.
     *
     * @param list<mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        $registry = Registry::getInstance();
        if (\is_callable([$registry, $name])) {
            return $registry->$name(...$arguments);
        }

        throw new BadMethodCallException(\sprintf('Method "%s" does not exist', $name));
    }

    /**
     * Get a reference to a stored definition. This is part of the Registry but has to be redefined
     * because it is returning the reference to the definition.
     *
     * @noinspection PhpUnused
     *
     * @see GlobalVarEmitter
     *
     * @psalm-suppress UnsupportedReferenceUsage
     *
     * @return mixed reference to the stored definition
     */
    public static function &getDefinitionReference(string $ns, string $name): mixed
    {
        $definition = &Registry::getInstance()->getDefinitionReference($ns, $name);

        return $definition;
    }

    /**
     * Look up a global definition, consulting the fiber-local dynamic scope
     * first for vars tagged `:dynamic`. This is the read path emitted by
     * {@see Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\GlobalVarEmitter}
     * for non-reference reads.
     */
    public static function getDefinition(string $ns, string $name): mixed
    {
        // Hot path: every resolved symbol hits this. The gate is keyed by
        // name, not a single process-wide boolean, so a run that binds one
        // dynamic var does not make every other global read pay the singleton
        // fetch and the `Fiber::getCurrent()` inside hasAnyBinding(). The map
        // is a process-global over-approximation of a fiber-local structure,
        // so it can only over-report; the full check behind it still decides
        // (#3179).
        if (DynamicScope::hasBoundName($ns, $name)) {
            $scope = DynamicScope::getInstance();
            if ($scope->hasAnyBinding() && $scope->hasBinding($ns, $name)) {
                return $scope->getBinding($ns, $name);
            }
        }

        return Registry::getInstance()->getDefinition($ns, $name);
    }

    /**
     * The value a build-mode call slot holds for a call site that dispatches
     * on a fixed arity: the definition itself when it is an `AbstractFn`, a
     * {@see ForeignFn} around anything else, so the site can call
     * `invokeArityN` without an `instanceof` guard (#3354). A missing
     * definition stays `null`, which leaves the slot's `??=` free to look it
     * up again on the next call. So does a var defined as `nil`: that is what
     * `(declare f)` stores, and wrapping it would pin a throwing adapter in the
     * slot for good, even after `f` is defined. Calling it fails with PHP's
     * own error on `null`.
     *
     * Emitted by `CallEmitter`; renaming it breaks compiled artifacts.
     */
    public static function fnSlot(string $ns, string $name): ?AbstractFn
    {
        $definition = self::getDefinition($ns, $name);
        if ($definition instanceof AbstractFn || $definition === null) {
            return $definition;
        }

        return new ForeignFn($definition);
    }

    /**
     * Whether `$namespace` has already been evaluated into the registry. One
     * whose file stopped with an error at a prompt has not.
     *
     * `$namespace` is the canonical Phel form (`my-app.lib`, or the legacy
     * `my-app\lib`); registry keys are the munged form (`my_app.lib`), so
     * comparing the two directly makes every kebab-case namespace look
     * unloaded and re-evaluates it on each require. Encoding both sides here
     * keeps that mismatch out of every call site.
     *
     * @see Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\NsEmitter
     */
    public static function isNamespaceLoaded(string $namespace): bool
    {
        return Registry::getInstance()->hasNamespace(new Munge()->encodeRegistryKey($namespace))
            && !NamespaceFiles::isIncomplete($namespace);
    }

    /**
     * Returns true if the given var carries `^:dynamic` metadata. Honors
     * per-var meta overrides installed via `alter-meta!` / `reset-meta!`.
     */
    public static function isDynamicVar(string $ns, string $name): bool
    {
        return PhelVarStateRegistry::getInstance()->isDynamic($ns, $name);
    }

    /**
     * Runtime target for the `set-var` special form. Routes by whether a
     * `binding` / `with-redefs` macro is currently recording on the
     * current fiber:
     *
     *  - Recording in `binding` mode + `:dynamic` var → stage into the
     *    pending fiber frame.
     *  - Recording in `binding` mode + non-dynamic var → throw, pointing
     *    callers at `with-redefs` for tests.
     *  - Recording in `redefs` mode → record old value for restore, then
     *    mutate the registry. Allowed for any var.
     *  - Not recording → plain registry mutation, as `set-var` always did.
     */
    public static function setVar(string $ns, string $name, mixed $value): mixed
    {
        $registry = Registry::getInstance();
        $scope = DynamicScope::getInstance();

        if ($scope->isRecording()) {
            $mode = $scope->currentRecordingMode();

            if ($mode === DynamicScope::MODE_BINDING) {
                if (!self::isDynamicVar($ns, $name)) {
                    throw new InvalidArgumentException(\sprintf(
                        "Can't dynamically bind non-dynamic var: %s/%s. Tag the def with ^:dynamic, or use `with-redefs` to rebind for tests.",
                        $ns,
                        $name,
                    ));
                }

                $scope->recordDynamic($ns, $name, $value);
                return $value;
            }

            // MODE_REDEFS: capture previous value and fall through to mutate.
            $scope->recordRedef($ns, $name, $registry->getDefinition($ns, $name));
        }

        $registry->addDefinition($ns, $name, $value, $registry->getDefinitionMetaData($ns, $name));
        return $value;
    }

    /**
     * Mutate the topmost active dynamic frame slot for the named var.
     * Backing call for `var-set`. Throws when the var is not currently
     * bound on the calling fiber's stack.
     */
    public static function varSet(string $ns, string $name, mixed $value): mixed
    {
        $scope = DynamicScope::getInstance();
        if (!$scope->setBinding($ns, $name, $value)) {
            throw new InvalidArgumentException(\sprintf(
                "Can't change/establish root binding of %s/%s with var-set; no thread-local binding is active.",
                $ns,
                $name,
            ));
        }

        return $value;
    }

    /**
     * Open a pending fiber-local binding recording. The subsequent
     * `set-var` calls emitted by the `binding` macro feed into it, and
     * {@see self::commitAndRunBindingFrame()} consumes it. Use
     * {@see self::openRedefsFrame()} for `with-redefs`-style mutation.
     */
    public static function openBindingFrame(): void
    {
        DynamicScope::getInstance()->startRecording(DynamicScope::MODE_BINDING);
    }

    /**
     * Open a pending fiber-local recording in `with-redefs` mode: any
     * var (dynamic or not) may be re-bound, with the previous root
     * captured for restore on exit.
     */
    public static function openRedefsFrame(): void
    {
        DynamicScope::getInstance()->startRecording(DynamicScope::MODE_REDEFS);
    }

    /**
     * Clean up a binding recording that was never committed because a
     * value expression threw between `openBindingFrame` and
     * {@see self::commitAndRunBindingFrame()}. Safe to call as the
     * `finally` branch of a `binding` expansion even on the success
     * path: it no-ops when no pending recording remains on this fiber.
     */
    public static function abortBindingFrameIfOpen(): void
    {
        $scope = DynamicScope::getInstance();
        if (!$scope->isRecording()) {
            return;
        }

        $entry = $scope->popRecording();
        $registry = Registry::getInstance();
        foreach (array_reverse($entry['redefs']) as [$ns, $name, $prev]) {
            $registry->addDefinition($ns, $name, $prev, $registry->getDefinitionMetaData($ns, $name));
        }
    }

    /**
     * Close the pending binding recording, push its dynamic values as
     * a fiber-local frame, run `$body`, then always pop the frame and
     * undo any with-redefs mutations (even on exception).
     *
     * @param Closure(): mixed $body
     */
    public static function commitAndRunBindingFrame(Closure $body): mixed
    {
        $scope = DynamicScope::getInstance();
        $entry = $scope->popRecording();
        $dynamic = $entry['dynamic'];
        $redefs = $entry['redefs'];

        try {
            return $dynamic === []
                ? $body()
                : $scope->withFrame($dynamic, $body);
        } finally {
            $registry = Registry::getInstance();
            foreach (array_reverse($redefs) as [$ns, $name, $prev]) {
                $registry->addDefinition($ns, $name, $prev, $registry->getDefinitionMetaData($ns, $name));
            }
        }
    }

    /**
     * Snapshot the current fiber's dynamic bindings for conveyance into
     * a new fiber (`future`/`async`/`future-fiber`).
     *
     * @return array<string, mixed>
     */
    public static function snapshotDynamicBindings(): array
    {
        return DynamicScope::getInstance()->snapshot();
    }

    /**
     * Install a snapshotted frame while executing `$body`. Used by the
     * fiber entry point of conveyed futures.
     *
     * @param array<string, mixed> $frame
     * @param Closure(): mixed     $body
     */
    public static function withDynamicBindings(array $frame, Closure $body): mixed
    {
        return DynamicScope::getInstance()->withFrame($frame, $body);
    }

    /**
     * Runtime target for the `(break)` special form: enters the interactive
     * breakpoint sub-REPL with the captured locals in scope, blocking until
     * the user resumes execution.
     *
     * @param PersistentMapInterface<mixed, mixed> $locals
     */
    public static function breakpoint(PersistentMapInterface $locals): mixed
    {
        new RunFacade()->breakpoint($locals);

        return null;
    }

    /**
     * Create a persistent vector from an array of values.
     *
     * @param list<mixed>|null $values
     *
     * @return PersistentVectorInterface<mixed>
     */
    public static function vector(?array $values = []): PersistentVectorInterface
    {
        return TypeFactory::getInstance()->persistentVectorFromArray($values ?? []);
    }

    /**
     * Create a persistent list from an array of values.
     *
     * @param array<int, mixed>|null $values
     *
     * @return PersistentListInterface<mixed>
     */
    public static function list(?array $values = []): PersistentListInterface
    {
        return TypeFactory::getInstance()->persistentListFromArray($values ?? []);
    }

    /**
     * Create a non-list persistent list, used as the seq view over
     * non-list collections (vector, set, sorted map/set, php array).
     * The resulting value satisfies `seq?` but not `list?`.
     *
     * @param list<mixed>|null $values
     *
     * @return PersistentListInterface<mixed>
     */
    public static function seqList(?array $values = []): PersistentListInterface
    {
        return TypeFactory::getInstance()->persistentSeqListFromArray($values ?? []);
    }

    /**
     * Create a persistent map from key-value pairs.
     *
     * @param mixed ...$kvs
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    public static function map(...$kvs): PersistentMapInterface
    {
        $typeFactory = TypeFactory::getInstance();
        if (\count($kvs) === 1) {
            $firstArgument = $kvs[0] ?? null;

            if (\is_array($firstArgument)) {
                return $typeFactory->persistentMapFromArray(array_values($firstArgument));
            }

            if ($firstArgument === null) {
                return $typeFactory->persistentMapFromArray([]);
            }
        }

        return $typeFactory->persistentMapFromArray(array_values($kvs));
    }

    /**
     * Source-location three-tuple used by `defn` / `def` to tag generated
     * metadata. Centralised here so the compiler emits a single helper
     * call per location, rather than three keyword interns plus a map
     * allocation, on every `addDefinition` site. The keyword keys live in
     * `static` slots so they intern once per process and are reused by
     * every location map.
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    public static function location(string $file, int $line, int $column): PersistentMapInterface
    {
        static $kwFile, $kwLine, $kwColumn;
        $kwFile ??= self::keyword('file');
        $kwLine ??= self::keyword('line');
        $kwColumn ??= self::keyword('column');

        return self::map($kwFile, $file, $kwLine, $line, $kwColumn, $column);
    }

    /**
     * Wrap the `:start-location`/`:end-location` pair a `def` / `defn`
     * synthesises into its metadata map. Lets the compiler emit one helper call
     * instead of the expanded `Phel::map(Keyword::create("start-location"), ...)`
     * per definition — value-equal map at runtime, far less generated PHP
     * across def-heavy namespaces. The keyword keys intern once per process via
     * the `static` slots, as in {@see self::location()}.
     *
     * `$extraKeyValues` carries any remaining metadata a definition declares
     * (`:doc`, `:private`, `:tag`, …) as flat key/value pairs. Map value and
     * hash are key-order independent, so folding the location keys ahead of the
     * extras yields a runtime map value-equal to the expanded literal (equal
     * keys/values, equal hash). Only iteration/print order shifts (locations
     * enumerate first) — immaterial, as Phel maps are unordered and every
     * metadata consumer reads by key, never by order.
     *
     * @param PersistentMapInterface<mixed, mixed> $startLocation
     * @param PersistentMapInterface<mixed, mixed> $endLocation
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    public static function locationMeta(
        PersistentMapInterface $startLocation,
        PersistentMapInterface $endLocation,
        mixed ...$extraKeyValues,
    ): PersistentMapInterface {
        static $kwStart, $kwEnd;
        $kwStart ??= self::keyword('start-location');
        $kwEnd ??= self::keyword('end-location');

        return self::map($kwStart, $startLocation, $kwEnd, $endLocation, ...$extraKeyValues);
    }

    /**
     * Create a persistent hash set from an array of values.
     *
     * @param list<mixed>|null $values
     *
     * @return PersistentHashSetInterface<mixed>
     */
    public static function set(?array $values = []): PersistentHashSetInterface
    {
        return TypeFactory::getInstance()->persistentHashSetFromArray($values ?? []);
    }

    /**
     * Create a persistent FIFO queue from an array of values.
     *
     * @param list<mixed>|null $values
     */
    public static function queue(?array $values = []): PersistentQueue
    {
        return TypeFactory::getInstance()->persistentQueueFromArray($values ?? []);
    }

    /**
     * Create a persistent sorted map from key-value pairs.
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    public static function sortedMap(mixed ...$kvs): PersistentMapInterface
    {
        $typeFactory = TypeFactory::getInstance();
        if (\count($kvs) === 1 && \is_array($kvs[0])) {
            return $typeFactory->persistentSortedMapFromArray(array_values($kvs[0]));
        }

        return $typeFactory->persistentSortedMapFromArray(array_values($kvs));
    }

    /**
     * Create a persistent sorted map with a custom comparator.
     *
     * @param callable(mixed, mixed): (bool|int) $comparator spaceship- or predicate-style
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    public static function sortedMapBy(callable $comparator, mixed ...$kvs): PersistentMapInterface
    {
        $typeFactory = TypeFactory::getInstance();
        if (\count($kvs) === 1 && \is_array($kvs[0])) {
            return $typeFactory->persistentSortedMapFromArray(array_values($kvs[0]), $comparator);
        }

        return $typeFactory->persistentSortedMapFromArray(array_values($kvs), $comparator);
    }

    /**
     * Create a persistent sorted set from an array of values.
     *
     * @param list<mixed>|null $values
     *
     * @return PersistentHashSetInterface<mixed>
     */
    public static function sortedSet(?array $values = []): PersistentHashSetInterface
    {
        return TypeFactory::getInstance()->persistentSortedSetFromArray($values ?? []);
    }

    /**
     * Create a persistent sorted set with a custom comparator.
     *
     * @param callable(mixed, mixed): (bool|int) $comparator spaceship- or predicate-style
     * @param list<mixed>|null                   $values
     *
     * @return PersistentHashSetInterface<mixed>
     */
    public static function sortedSetBy(callable $comparator, ?array $values = []): PersistentHashSetInterface
    {
        return TypeFactory::getInstance()->persistentSortedSetFromArray($values ?? [], $comparator);
    }

    /**
     * @template T
     *
     * @param T                                         $value The initial value of the atom
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     *
     * @return Atom<T>
     */
    public static function atom($value, ?PersistentMapInterface $meta = null): Atom
    {
        return new Atom($meta, $value);
    }

    public static function symbol(string $name): Symbol
    {
        return Symbol::create($name);
    }

    public static function keyword(string $name, ?string $namespace = null): Keyword
    {
        return Keyword::create($name, $namespace);
    }
}
