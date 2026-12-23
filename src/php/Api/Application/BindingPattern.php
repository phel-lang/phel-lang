<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\BindingStep;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

use function in_array;

/**
 * What stands in the place of a name: a plain one, or a vector or a map that
 * takes a value apart. The order of the steps is that of `VectorBindingDeconstructor`
 * and `MapBindingDeconstructor`, because a default in `:or` sees the names before it.
 *
 * @internal
 */
final class BindingPattern
{
    private const array LOOKUPS = ['keys', 'strs', 'syms'];

    /**
     * @return list<BindingStep>
     */
    public static function steps(mixed $pattern): array
    {
        if ($pattern instanceof Symbol) {
            return $pattern->getName() === '&' ? [] : [BindingStep::binds($pattern)];
        }

        if ($pattern instanceof PersistentMapInterface) {
            return self::mapSteps($pattern);
        }

        $steps = [];
        if ($pattern instanceof PersistentVectorInterface) {
            foreach ($pattern as $part) {
                $steps = [...$steps, ...self::steps($part)];
            }
        }

        return $steps;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $pattern
     *
     * @return list<BindingStep>
     */
    private static function mapSteps(PersistentMapInterface $pattern): array
    {
        $whole = [];
        $lookups = [];
        $pairs = [];
        $defaults = [];
        foreach ($pattern as $key => $value) {
            $directive = $key instanceof Keyword ? $key->getName() : '';
            if ($directive === 'as') {
                $whole = [[$value, null]];
            } elseif ($directive === 'or') {
                $defaults = $value instanceof PersistentMapInterface ? self::defaultsOf($value) : [];
            } elseif (in_array($directive, self::LOOKUPS, true)) {
                foreach (self::lookedUp($value) as $name) {
                    $lookups[] = [$name, null];
                }
            } else {
                // `{name :key}` as in Clojure, or `{:key name}`.
                $pairs[] = self::canBind($key) && !self::canBind($value) ? [$key, $value] : [$value, $key];
            }
        }

        $steps = [];
        foreach ([...$whole, ...$lookups, ...$pairs] as [$part, $lookupKey]) {
            $default = $part instanceof Symbol ? $defaults[$part->getName()] ?? null : null;
            $steps = [
                ...$steps,
                BindingStep::reads($lookupKey),
                ...$default === null ? [] : [BindingStep::reads($default[1])],
                ...self::steps($part),
            ];
        }

        // The names in `:or` itself.
        foreach ($defaults as [$name]) {
            $steps[] = BindingStep::reads($name);
        }

        return $steps;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $or
     *
     * @return array<string, array{Symbol, mixed}>
     */
    private static function defaultsOf(PersistentMapInterface $or): array
    {
        $defaults = [];
        foreach ($or as $name => $default) {
            if ($name instanceof Symbol) {
                $defaults[$name->getName()] = [$name, $default];
            }
        }

        return $defaults;
    }

    /**
     * @return list<Symbol>
     */
    private static function lookedUp(mixed $entries): array
    {
        if (!$entries instanceof PersistentVectorInterface) {
            return [];
        }

        $names = [];
        foreach ($entries as $entry) {
            if ($entry instanceof Symbol) {
                $names[] = $entry;
            } elseif ($entry instanceof Keyword) {
                // A keyword does not know its place.
                $names[] = Symbol::create($entry->getName())->copyLocationFrom($entries);
            }
        }

        return $names;
    }

    private static function canBind(mixed $form): bool
    {
        return $form instanceof Symbol
            || $form instanceof PersistentVectorInterface
            || $form instanceof PersistentMapInterface;
    }
}
