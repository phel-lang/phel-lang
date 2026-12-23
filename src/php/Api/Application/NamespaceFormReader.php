<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;

use function array_any;
use function array_last;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_string;

/**
 * Reads the first form of a file, which names its namespace and what that
 * requires. It reads the form as it is written and evaluates nothing.
 *
 * @phpstan-import-type Requires from SymbolExtractor
 *
 * @internal
 */
final readonly class NamespaceFormReader
{
    private const array CLAUSES = ['require', 'use', 'refer-clojure', 'require-file'];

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
     * Whether an `ns` form holds what the compiler does not take or passes over:
     * with a bracket at the wrong place it takes in the code behind it, or an
     * alias stands outside of its clause.
     */
    public function hasStrayParts(mixed $nsForm): bool
    {
        $clauses = $nsForm instanceof PersistentListInterface ? array_slice($nsForm->toArray(), 2) : [];
        if (is_string($clauses[0] ?? null)) {
            array_shift($clauses);
        }

        if (($clauses[0] ?? null) instanceof PersistentMapInterface) {
            array_shift($clauses);
        }

        return array_any(
            $clauses,
            fn(mixed $clause): bool => !$clause instanceof PersistentListInterface
                || $this->clauseName($clause) === null
                || array_any($clause->toArray(), fn(mixed $part): bool => $this->clauseName($part) !== null),
        );
    }

    /**
     * `(:require app.calc)` behind the `ns` form, which ends too early.
     */
    public function isLostClause(mixed $form): bool
    {
        return in_array($this->clauseName($form), self::CLAUSES, true);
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
     * The aliases and `:refer`red names of an `ns` form's `:require` clauses, in
     * both the `(:require a.b :as b :refer [f])` and the
     * `(:require [a.b :as b :refer [f]])` spellings, and the PHP classes of its
     * `:use` clauses. Without `:as` the last part of the name is the alias.
     *
     * @return Requires
     */
    public function requires(mixed $nsForm): array
    {
        $requires = ['aliases' => [], 'refers' => [], 'imports' => []];
        if (!$nsForm instanceof PersistentListInterface) {
            return $requires;
        }

        foreach ($nsForm as $clause) {
            if (!$clause instanceof PersistentListInterface || count($clause) === 0) {
                continue;
            }

            $clauseName = $this->clauseName($clause);
            foreach ($clauseName === 'use' ? ImportedClass::in($clause) : [] as $import) {
                $requires['imports'][$import->name()] = $import->className();
            }

            if ($clauseName !== 'require') {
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
     * `require` for `(:require app.calc)`.
     */
    private function clauseName(mixed $form): ?string
    {
        $head = $form instanceof PersistentListInterface && count($form) > 0 ? $form->get(0) : null;

        return $head instanceof Keyword ? $head->getName() : null;
    }

    /**
     * @param Requires     $requires
     * @param array<mixed> $entry    a namespace symbol, then keyword options
     *
     * @return Requires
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
        $hasAlias = false;
        for ($i = 1; $i + 1 < $count; $i += 2) {
            $option = $entry[$i];
            $value = $entry[$i + 1];
            if (!$option instanceof Keyword) {
                continue;
            }

            if ($option->getName() === 'as' && $value instanceof Symbol) {
                $requires['aliases'][$value->getFullName()] = $namespace;
                $hasAlias = true;
            } elseif ($option->getName() === 'refer' && $value instanceof PersistentVectorInterface) {
                foreach ($value as $referred) {
                    if ($referred instanceof Symbol) {
                        $requires['refers'][$referred->getName()] = $namespace;
                    }
                }
            }
        }

        if (!$hasAlias) {
            $requires['aliases'][array_last(explode('.', Munge::canonicalNs($namespace)))] = $namespace;
        }

        return $requires;
    }
}
