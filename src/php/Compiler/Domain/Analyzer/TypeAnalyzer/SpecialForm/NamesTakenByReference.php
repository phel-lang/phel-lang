<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\PhpReferenceParameters;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;

use function count;

/**
 * The names that a form hands to PHP by reference: `(php/ref out)`, or a bare
 * `out` where a PHP function takes a reference. PHP can put a value of another
 * type there, so the first value of such a name says nothing about its type.
 *
 * It reads the form before it is analysed, since the body reads the types.
 *
 * @internal
 */
final class NamesTakenByReference
{
    /**
     * @return array<string, true>
     */
    public static function in(mixed $form): array
    {
        $names = [];
        if ($form instanceof PersistentListInterface) {
            $head = $form->first();
            if ($head instanceof Symbol && $head->getNamespace() === 'php') {
                $names = self::argumentsOf($head->getName(), $form);
            }
        }

        if ($form instanceof PersistentListInterface || $form instanceof PersistentVectorInterface) {
            foreach ($form as $child) {
                $names += self::in($child);
            }
        } elseif ($form instanceof PersistentMapInterface) {
            foreach ($form as $key => $value) {
                $names += self::in($key) + self::in($value);
            }
        }

        return $names;
    }

    /**
     * @param PersistentListInterface<mixed> $call
     *
     * @return array<string, true>
     */
    private static function argumentsOf(string $function, PersistentListInterface $call): array
    {
        $names = [];
        for ($i = 1, $count = count($call); $i < $count; ++$i) {
            $argument = $call->get($i);
            if ($argument instanceof Symbol && ($function === 'ref' || PhpReferenceParameters::takes($function, $i - 1))) {
                $names[$argument->getName()] = true;
            }
        }

        return $names;
    }
}
