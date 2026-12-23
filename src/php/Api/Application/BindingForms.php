<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\BindingStep;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Binding\IterationHead;

use function count;
use function in_array;

/**
 * Which forms of the language bind names, and what each of their parts sees.
 *
 * @internal
 */
final class BindingForms
{
    /**
     * The compiler finds them by their full name, so `(my/let ...)` is a call.
     * A macro behind an alias, such as `(t/are ...)`, is still that macro.
     */
    private const array SPECIAL_FORMS = ['let', 'loop', 'foreach', 'fn', 'catch', 'def', 'var', 'quote'];

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>|null null for a call: it binds nothing, and all its parts see the same names
     */
    public static function stepsOf(PersistentListInterface $form): ?array
    {
        $head = count($form) > 0 ? $form->get(0) : null;
        if (!$head instanceof Symbol
            || ($head->getNamespace() !== null && in_array($head->getName(), self::SPECIAL_FORMS, true))
        ) {
            return null;
        }

        return match ($head->getName()) {
            'let', 'loop', 'dotimes', 'with-open', 'when-let', 'when-some', 'when-first' => self::pairs($form),
            'binding', 'with-redefs' => self::globals($form),
            'if-let', 'if-some' => self::test($form),
            'for', 'dofor', 'doseq' => self::loop($form),
            'foreach' => self::entryLoop($form),
            'fn' => self::lambda($form, 1),
            'defn', 'defn-', 'defmacro', 'defmacro-', 'deftrace' => self::arities($form, 2),
            // Their name is that of a definition, whatever local has the same.
            'def', 'def-', 'defonce', 'defmulti' => self::reads($form, 2),
            'letfn' => self::localFunctions($form),
            'as->', 'catch' => self::valueThenName($form),
            '->', 'some->', 'doto' => self::threads($form, 1),
            'cond->' => self::threads($form, 2),
            'defmethod' => [...self::reads($form, 2, 3), ...self::lambda($form, 3)],
            'reify', 'extend-type', 'extend-protocol' => self::methods($form, 1),
            'defenum' => self::methods($form, 2),
            'defprotocol', 'definterface' => self::signatures($form),
            'defrecord', 'deftype', 'defstruct' => self::type($form),
            'are' => self::template($form),
            'match' => self::clauses($form),
            // Data, and the names of definitions.
            'quote', 'var', 'declare' => [],
            default => null,
        };
    }

    /**
     * `(let [name value ...] body ...)`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function pairs(PersistentListInterface $form): array
    {
        $bindings = self::vectorAt($form, 1);
        if (!$bindings instanceof PersistentVectorInterface) {
            return self::reads($form, 1);
        }

        return [...self::pairsOf($bindings), ...self::reads($form, 2)];
    }

    /**
     * `(binding [name value ...] body ...)`: the names are those of definitions.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function globals(PersistentListInterface $form): array
    {
        $bindings = self::vectorAt($form, 1);
        $steps = [];
        for ($i = 1; $bindings instanceof PersistentVectorInterface && $i < count($bindings); $i += 2) {
            $steps[] = BindingStep::reads($bindings->get($i));
        }

        return [...$steps, ...self::reads($form, 2)];
    }

    /**
     * `(if-let [name test] then else)`: `else` does not see the name.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function test(PersistentListInterface $form): array
    {
        $bindings = self::vectorAt($form, 1);
        if (!$bindings instanceof PersistentVectorInterface) {
            return self::reads($form, 1);
        }

        return [
            BindingStep::scope(null, [...self::pairsOf($bindings), ...self::reads($form, 2, 3)]),
            ...self::reads($form, 3),
        ];
    }

    /**
     * `(for [name coll name :in coll :let [name value] :when test :reduce [name start]] body ...)`.
     * The start of `:reduce` does not see the names of the head, and only the
     * body sees the name of `:reduce`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function loop(PersistentListInterface $form): array
    {
        $head = self::vectorAt($form, 1);
        if (!$head instanceof PersistentVectorInterface) {
            return self::reads($form, 1);
        }

        $before = [];
        $steps = [];
        $after = [];
        $size = count($head);
        for ($i = 0; $i < $size; $i += $width) {
            $width = IterationHead::forStep($head, $i);
            $first = $head->get($i);
            $last = $i + $width <= $size ? $head->get($i + $width - 1) : null;
            $modifier = $first instanceof Keyword ? $first->getName() : null;
            if ($modifier === null) {
                $steps = [...$steps, BindingStep::reads($last), ...BindingPattern::steps($first)];
            } elseif ($modifier === 'let' && $last instanceof PersistentVectorInterface) {
                $steps = [...$steps, ...self::pairsOf($last)];
            } elseif ($modifier === 'reduce' && $last instanceof PersistentVectorInterface && count($last) === 2) {
                $before[] = BindingStep::reads($last->get(1));
                $after = [...$after, ...BindingPattern::steps($last->get(0))];
            } else {
                $steps[] = BindingStep::reads($last);
            }
        }

        return [...$before, ...$steps, ...$after, ...self::reads($form, 2)];
    }

    /**
     * `(foreach [value coll] body ...)` and `(foreach [key value coll] body ...)`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function entryLoop(PersistentListInterface $form): array
    {
        $head = self::vectorAt($form, 1);
        if (!$head instanceof PersistentVectorInterface || count($head) === 0) {
            return self::reads($form, 1);
        }

        $last = count($head) - 1;
        $steps = [BindingStep::reads($head->get($last))];
        for ($i = 0; $i < $last; ++$i) {
            $steps = [...$steps, ...BindingPattern::steps($head->get($i))];
        }

        return [...$steps, ...self::reads($form, 2)];
    }

    /**
     * `(fn name? [params] body ...)`, or with several arities.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function lambda(PersistentListInterface $form, int $from): array
    {
        $name = $from < count($form) ? $form->get($from) : null;
        if (!$name instanceof Symbol) {
            return self::arities($form, $from);
        }

        return [...BindingPattern::steps($name), ...self::arities($form, $from + 1)];
    }

    /**
     * What follows the name of a function: maybe a docstring and a map, then
     * `[params] body ...` or a list like that for each arity.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function arities(PersistentListInterface $form, int $from): array
    {
        $steps = [];
        $size = count($form);
        for ($i = $from; $i < $size; ++$i) {
            $part = $form->get($i);
            if ($part instanceof PersistentVectorInterface) {
                return [...$steps, ...self::parameters($part), ...self::reads($form, $i + 1)];
            }

            $steps[] = $part instanceof PersistentListInterface && self::vectorAt($part, 0) instanceof PersistentVectorInterface
                ? BindingStep::scope($part, self::arities($part, 0))
                : BindingStep::reads($part);
        }

        return $steps;
    }

    /**
     * `(letfn [(name [params] body ...) ...] body ...)`: each function sees all the names.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function localFunctions(PersistentListInterface $form): array
    {
        $functions = self::vectorAt($form, 1);
        if (!$functions instanceof PersistentVectorInterface) {
            return self::reads($form, 1);
        }

        $names = [];
        $bodies = [];
        foreach ($functions as $function) {
            if ($function instanceof PersistentListInterface && count($function) > 0) {
                $names = [...$names, ...BindingPattern::steps($function->get(0))];
                $bodies[] = BindingStep::scope($function, self::arities($function, 1));
            }
        }

        return [...$names, ...$bodies, ...self::reads($form, 2)];
    }

    /**
     * `(as-> value name form ...)` and `(catch Type name body ...)`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function valueThenName(PersistentListInterface $form): array
    {
        if (count($form) < 3) {
            return self::reads($form, 1);
        }

        return [BindingStep::reads($form->get(1)), ...BindingPattern::steps($form->get(2)), ...self::reads($form, 3)];
    }

    /**
     * `(-> value form ...)`, or `(cond-> value test form ...)` with a width of 2.
     * An `as->` in there gets its value from outside: `(-> 1 (as-> x (inc x)))`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function threads(PersistentListInterface $form, int $width): array
    {
        $steps = self::reads($form, 1, 2);
        $size = count($form);
        for ($i = 2; $i < $size; ++$i) {
            $part = $form->get($i);
            $isThreaded = ($i - 1) % $width === 0;
            $head = $isThreaded && $part instanceof PersistentListInterface && count($part) > 1 ? $part->get(0) : null;
            $steps[] = $part instanceof PersistentListInterface && $head instanceof Symbol && $head->getName() === 'as->'
                ? BindingStep::scope($part, [...BindingPattern::steps($part->get(1)), ...self::reads($part, 2)])
                : BindingStep::reads($part);
        }

        return $steps;
    }

    /**
     * `Protocol (method [this] body ...) ...`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function methods(PersistentListInterface $form, int $from): array
    {
        $steps = [];
        $size = count($form);
        for ($i = $from; $i < $size; ++$i) {
            $part = $form->get($i);
            $steps[] = $part instanceof PersistentListInterface
                ? BindingStep::scope($part, self::arities($part, 1))
                : BindingStep::reads($part);
        }

        return $steps;
    }

    /**
     * `(defprotocol Name (method [this] [this other]) ...)`: only names.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function signatures(PersistentListInterface $form): array
    {
        $steps = [];
        foreach ($form as $signature) {
            foreach ($signature instanceof PersistentListInterface ? $signature : [] as $part) {
                if ($part instanceof PersistentVectorInterface) {
                    $steps[] = BindingStep::scope($part, self::parameters($part));
                }
            }
        }

        return $steps;
    }

    /**
     * `(defrecord Name [field ...] Protocol (method [this] body ...))`: the
     * methods see the fields.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function type(PersistentListInterface $form): array
    {
        $fields = self::vectorAt($form, 2);
        if (!$fields instanceof PersistentVectorInterface) {
            return self::reads($form, 2);
        }

        return [...self::parameters($fields), ...self::methods($form, 3)];
    }

    /**
     * `(are [name ...] assertion value ...)`.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function template(PersistentListInterface $form): array
    {
        $names = self::vectorAt($form, 1);
        if (!$names instanceof PersistentVectorInterface) {
            return self::reads($form, 1);
        }

        return [
            BindingStep::scope(null, [...self::parameters($names), ...self::reads($form, 2, 3)]),
            ...self::reads($form, 3),
        ];
    }

    /**
     * `(match [value ...] [pattern ...] result ... :else result)`. Projects have
     * functions of that name: a clause has one pattern for each value.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>|null
     */
    private static function clauses(PersistentListInterface $form): ?array
    {
        $values = self::vectorAt($form, 1);
        if (!$values instanceof PersistentVectorInterface) {
            return null;
        }

        $steps = [BindingStep::reads($values)];
        $size = count($form);
        for ($i = 2; $i < $size; $i += 2) {
            $pattern = $form->get($i);
            $names = $pattern instanceof PersistentVectorInterface && count($pattern) === count($values)
                ? self::matched($pattern)
                : [BindingStep::reads($pattern)];
            $steps[] = BindingStep::scope(null, [...$names, ...self::reads($form, $i + 1, $i + 2)]);
        }

        return $steps;
    }

    /**
     * A pattern of `match`: a name, `[a & more]`, `{:key a}`, `(a :guard test)`
     * or `(a :as name)`. `_` and `(:or 1 2)` bind nothing.
     *
     * @return list<BindingStep>
     */
    private static function matched(mixed $pattern): array
    {
        if ($pattern instanceof Symbol) {
            return $pattern->getName() === '_' ? [] : BindingPattern::steps($pattern);
        }

        if ($pattern instanceof PersistentListInterface) {
            $extra = count($pattern) === 3 ? $pattern->get(1) : null;
            $isGuard = $extra instanceof Keyword && $extra->getName() === 'guard';

            return $extra === null || $pattern->get(0) instanceof Keyword ? [] : [
                ...$isGuard ? [BindingStep::reads($pattern->get(2))] : BindingPattern::steps($pattern->get(2)),
                ...self::matched($pattern->get(0)),
            ];
        }

        $steps = [];
        if ($pattern instanceof PersistentVectorInterface || $pattern instanceof PersistentMapInterface) {
            foreach ($pattern as $part) {
                $steps = [...$steps, ...self::matched($part)];
            }
        }

        return $steps;
    }

    /**
     * @param PersistentVectorInterface<mixed> $bindings
     *
     * @return list<BindingStep>
     */
    private static function pairsOf(PersistentVectorInterface $bindings): array
    {
        $steps = [];
        $size = count($bindings);
        for ($i = 0; $i + 1 < $size; $i += 2) {
            $steps = [...$steps, BindingStep::reads($bindings->get($i + 1)), ...BindingPattern::steps($bindings->get($i))];
        }

        return $steps;
    }

    /**
     * A function has its plain parameters before it takes the others apart.
     *
     * @param PersistentVectorInterface<mixed> $names
     *
     * @return list<BindingStep>
     */
    private static function parameters(PersistentVectorInterface $names): array
    {
        $plain = [];
        $patterns = [];
        foreach ($names as $name) {
            if ($name instanceof Symbol) {
                $plain = [...$plain, ...BindingPattern::steps($name)];
            } else {
                $patterns = [...$patterns, ...BindingPattern::steps($name)];
            }
        }

        return [...$plain, ...$patterns];
    }

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<BindingStep>
     */
    private static function reads(PersistentListInterface $form, int $from, ?int $to = null): array
    {
        $steps = [];
        $end = min($to ?? count($form), count($form));
        for ($i = $from; $i < $end; ++$i) {
            $steps[] = BindingStep::reads($form->get($i));
        }

        return $steps;
    }

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return PersistentVectorInterface<mixed>|null
     */
    private static function vectorAt(PersistentListInterface $form, int $index): ?PersistentVectorInterface
    {
        $part = $index < count($form) ? $form->get($index) : null;

        return $part instanceof PersistentVectorInterface ? $part : null;
    }
}
