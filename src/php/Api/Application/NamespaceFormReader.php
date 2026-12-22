<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

use function array_values;
use function count;

/**
 * Reads the first form of a file, which names its namespace and what that
 * requires. It reads the form as it is written and evaluates nothing.
 *
 * @internal
 */
final readonly class NamespaceFormReader
{
    /**
     * The name in an `ns` or an `in-ns` form, null for any other one.
     */
    public function namespaceIn(mixed $form): ?Symbol
    {
        if (!$form instanceof PersistentListInterface || count($form) === 0) {
            return null;
        }

        $first = $form->get(0);
        if (!$first instanceof Symbol || ($first->getName() !== Symbol::NAME_NS && !$this->isPart($form))) {
            return null;
        }

        if (count($form) < 2) {
            return null;
        }

        $name = $form->get(1);
        if ($name instanceof PersistentListInterface && count($name) === 2) {
            // `(in-ns 'app.main)`
            $name = $name->get(1);
        }

        if (!$name instanceof Symbol) {
            return null;
        }

        return $name;
    }

    /**
     * A file that another one takes in with `(load ...)` starts with `in-ns`.
     */
    public function isPart(mixed $form): bool
    {
        if (!$form instanceof PersistentListInterface || count($form) === 0) {
            return false;
        }

        $first = $form->get(0);

        return $first instanceof Symbol && $first->getName() === Symbol::NAME_IN_NS;
    }

    /**
     * The `:as` aliases and `:refer`red names of an `ns` form's `:require`
     * clauses, in both the `(:require a.b :as b :refer [f])` and the
     * `(:require [a.b :as b :refer [f]])` spellings.
     *
     * @return array{aliases: array<string, string>, refers: array<string, string>}
     */
    public function requires(mixed $nsForm): array
    {
        $requires = ['aliases' => [], 'refers' => []];
        if (!$nsForm instanceof PersistentListInterface) {
            return $requires;
        }

        foreach ($nsForm as $clause) {
            if (!$clause instanceof PersistentListInterface || count($clause) === 0) {
                continue;
            }

            $head = $clause->get(0);
            if (!$head instanceof Keyword || $head->getName() !== 'require') {
                continue;
            }

            // An option keyword, or the value after one, extends the current
            // entry; any other item (a namespace symbol or a vector) starts one.
            $entry = [];
            $isHead = true;
            foreach ($clause as $item) {
                if ($isHead) {
                    $isHead = false;
                    continue;
                }

                if ($item instanceof Keyword || ($entry !== [] && $entry[count($entry) - 1] instanceof Keyword)) {
                    $entry[] = $item;
                    continue;
                }

                $requires = $this->addRequire($requires, $entry);
                $entry = $item instanceof PersistentVectorInterface ? $item->toArray() : [$item];
            }

            $requires = $this->addRequire($requires, $entry);
        }

        return $requires;
    }

    /**
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     * @param array<mixed>                                                         $entry    a namespace symbol, then keyword options
     *
     * @return array{aliases: array<string, string>, refers: array<string, string>}
     */
    private function addRequire(array $requires, array $entry): array
    {
        $entry = array_values($entry);
        $required = $entry[0] ?? null;
        if (!$required instanceof Symbol) {
            return $requires;
        }

        $namespace = $required->getFullName();
        $count = count($entry);
        for ($i = 1; $i + 1 < $count; $i += 2) {
            $option = $entry[$i];
            $value = $entry[$i + 1];
            if (!$option instanceof Keyword) {
                continue;
            }

            if ($option->getName() === 'as' && $value instanceof Symbol) {
                $requires['aliases'][$value->getFullName()] = $namespace;
            } elseif ($option->getName() === 'refer' && $value instanceof PersistentVectorInterface) {
                foreach ($value as $referred) {
                    if ($referred instanceof Symbol) {
                        $requires['refers'][$referred->getName()] = $namespace;
                    }
                }
            }
        }

        return $requires;
    }
}
