<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\BindingStep;
use Phel\Api\Domain\BindingStepKind;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;

use function str_starts_with;

/**
 * The names of the locals that code at one place can use.
 *
 * @internal
 */
final class LocalNames
{
    /** @var array<string, true> */
    private array $names = [];

    private function __construct(
        private readonly SourcePoint $point,
        private readonly string $word,
    ) {}

    /**
     * @param mixed  $form the form around that place
     * @param string $word the name at that place, if there is one
     *
     * @return list<string>
     */
    public static function at(mixed $form, SourcePoint $point, string $word): array
    {
        $names = new self($point, $word);
        $names->read($form);

        return array_map(strval(...), array_keys($names->names));
    }

    /**
     * @return bool whether the place is in the form, so that nothing after it counts
     */
    private function read(mixed $form): bool
    {
        if ($form instanceof Symbol) {
            return $this->isHere($form);
        }

        $isMap = $form instanceof PersistentMapInterface;
        if (!$isMap
            && !$form instanceof PersistentListInterface
            && !$form instanceof PersistentVectorInterface
            && !$form instanceof PersistentHashSetInterface
        ) {
            return false;
        }

        if (!$this->point->isIn($form)) {
            return false;
        }

        $before = $this->names;
        $steps = $form instanceof PersistentListInterface ? BindingForms::stepsOf($form) : null;
        $isHere = $steps !== null ? $this->follow($steps) : $this->readParts($form, $isMap);
        if ($isHere || SourcePoint::hasPlace($form)) {
            return true;
        }

        $this->names = $before;

        return false;
    }

    /**
     * @param iterable<mixed, mixed> $form
     */
    private function readParts(iterable $form, bool $isMap): bool
    {
        foreach ($form as $key => $part) {
            if (($isMap && $this->read($key)) || $this->read($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<BindingStep> $steps
     */
    private function follow(array $steps): bool
    {
        // `letfn` has names that stand behind the place and count all the same.
        $behind = [];
        // What the last scope without a form of its own would offer, such as the
        // first branch of `if-let`, if the place turns out to be in no other part.
        $open = null;
        foreach ($steps as $step) {
            if ($step->kind === BindingStepKind::Binds && $step->form instanceof Symbol && $this->point->isBefore($step->form)) {
                $behind[] = $step->form;
                continue;
            }

            $before = $this->names;
            $isHere = match ($step->kind) {
                BindingStepKind::Reads => $this->read($step->form),
                BindingStepKind::Scope => $this->point->isIn($step->form) && $this->follow($step->steps),
                BindingStepKind::Binds => $this->bind($step->form),
            };

            if ($isHere) {
                foreach ($behind as $name) {
                    $this->add($name);
                }

                return true;
            }

            if ($step->kind === BindingStepKind::Scope && $this->names !== $before) {
                $open = $this->names;
                $this->names = $before;
            }
        }

        $this->names = $open ?? $this->names;

        return false;
    }

    /**
     * @return bool whether the place is on the name itself
     */
    private function bind(mixed $name): bool
    {
        if ($name instanceof Symbol && $this->isHere($name)) {
            return true;
        }

        $this->add($name);

        return false;
    }

    /**
     * A syntax quote adds symbols of its own, which have the place of the whole list.
     */
    private function isHere(Symbol $symbol): bool
    {
        return $symbol->getFullName() === $this->word && $this->point->isOn($symbol);
    }

    private function add(mixed $name): void
    {
        // The reader names the `%` of `#(...)` so.
        if ($name instanceof Symbol && !str_starts_with($name->getName(), '__phel_')) {
            $this->names[$name->getName()] = true;
        }
    }
}
