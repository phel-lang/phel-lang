<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;
use WeakMap;

use function is_iterable;
use function is_object;

/**
 * Names a form passes to `php/ref`, read from the unanalyzed source so a
 * `let` can see them before its body is analyzed. A `php/ref` that only a
 * macro expansion introduces is not seen.
 *
 * @internal
 */
final class PhpRefNames
{
    /**
     * Nested `let`s rescan their body forms, so each form is walked once.
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    private static ?WeakMap $memo = null;

    /**
     * @return array<string, true>
     */
    public static function in(mixed $form): array
    {
        if (!is_object($form) || !is_iterable($form)) {
            return [];
        }

        $memo = self::$memo ??= new WeakMap();
        $known = $memo[$form] ?? null;
        if ($known !== null) {
            return $known;
        }

        $names = self::refTarget($form) ?? [];
        if ($names === []) {
            foreach ($form as $key => $value) {
                $names += self::in($key) + self::in($value);
            }
        }

        $memo[$form] = $names;

        return $names;
    }

    /**
     * @return array<string, true>|null
     */
    private static function refTarget(object $form): ?array
    {
        if (!$form instanceof PersistentListInterface || $form->count() !== 2) {
            return null;
        }

        $head = $form->get(0);
        $target = $form->get(1);

        return $head instanceof Symbol && $head->getFullName() === Symbol::NAME_PHP_REF && $target instanceof Symbol
            ? [$target->getName() => true]
            : null;
    }
}
