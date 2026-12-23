<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Api\Location;

use function array_fill_keys;
use function count;
use function implode;
use function in_array;
use function mb_strlen;
use function preg_match_all;
use function preg_split;

/**
 * The places in one file that name a definition, by its `namespace/name`. A
 * local is none: a rename that took `total` in `{:keys [total]}` along would
 * make the code read another key.
 *
 * @internal
 */
final class ReferenceCollector
{
    private string $namespace = '';

    /** @var array{aliases: array<string, string>, refers: array<string, string>} */
    private array $requires = ['aliases' => [], 'refers' => []];

    /** @var array<string, list<Location>> */
    private array $references = [];

    /** @var array<string, true> */
    private readonly array $symbolKeys;

    public function __construct(string $source, private readonly string $uri)
    {
        preg_match_all('/:syms\s*\[([^\]]*)\]/', $source, $matches);
        $names = preg_split('/[\s,]+/', implode(' ', $matches[1]), -1, PREG_SPLIT_NO_EMPTY);
        $this->symbolKeys = array_fill_keys($names === false ? [] : $names, true);
    }

    /**
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     */
    public function enterNamespace(string $namespace, array $requires): void
    {
        $this->namespace = $namespace;
        $this->requires = $requires;
    }

    /**
     * The names in an `ns` form's `:refer` vectors are uses too: a rename
     * must rewrite `add` in `(:require app.calc :refer [add])`.
     */
    public function collectReferred(mixed $form): void
    {
        if (!$form instanceof PersistentListInterface && !$form instanceof PersistentVectorInterface) {
            return;
        }

        $previous = null;
        foreach ($form as $item) {
            if ($previous instanceof Keyword && $previous->getName() === 'refer' && $item instanceof PersistentVectorInterface) {
                $this->collectFrom($item, LocalScopes::of([]));
            } else {
                $this->collectReferred($item);
            }

            $previous = $item;
        }
    }

    public function collect(mixed $form): void
    {
        $this->collectFrom($form, LocalScopes::of([$form]));
    }

    /**
     * @return array<string, list<Location>>
     */
    public function references(): array
    {
        return $this->references;
    }

    private function collectFrom(mixed $form, LocalScopes $locals): void
    {
        if ($form instanceof Symbol) {
            if (!$locals->bindingOf($form) instanceof Symbol) {
                $this->add($form);
            }

            return;
        }

        if ($form instanceof PersistentListInterface && $this->isSymbolKey($form)) {
            return;
        }

        if ($form instanceof PersistentListInterface
            || $form instanceof PersistentVectorInterface
            || $form instanceof PersistentHashSetInterface
        ) {
            foreach ($form as $child) {
                $this->collectFrom($child, $locals);
            }

            return;
        }

        if ($form instanceof PersistentMapInterface) {
            foreach ($form as $key => $value) {
                $this->collectFrom($key, $locals);
                $this->collectFrom($value, $locals);
            }
        }
    }

    private function add(Symbol $symbol): void
    {
        $name = $symbol->getName();
        $start = $symbol->getStartLocation();
        // `&` and `.` are marks in a parameter list, `/` divides.
        if (in_array($name, ['', '&', '.'], true) || $symbol->getFullName() === '/' || !$start instanceof SourceLocation) {
            return;
        }

        // The span is the name, `add` in `calc/add` too, so a rename
        // that rewrites it keeps the alias or namespace in front.
        $end = $symbol->getEndLocation();
        $endCol = 1 + ($end instanceof SourceLocation && $end->getLine() === $start->getLine()
            ? $end->getColumn()
            : $start->getColumn() + mb_strlen($symbol->getFullName()));
        $this->references[$this->keyOf($symbol)][] = new Location(
            uri: $this->uri,
            line: $start->getLine(),
            col: $endCol - mb_strlen($name),
            endLine: $start->getLine(),
            endCol: $endCol,
        );
    }

    /**
     * An alias stands for its namespace and a `:refer`red name belongs to the
     * one it comes from. Any other name is taken for one of this file.
     */
    private function keyOf(Symbol $symbol): string
    {
        $name = $symbol->getName();
        $namespace = $symbol->getNamespace() ?? '';
        $namespace = $namespace === ''
            ? $this->requires['refers'][$name] ?? $this->namespace
            : $this->requires['aliases'][$namespace] ?? $namespace;

        return $namespace === '' ? $name : $namespace . '/' . $name;
    }

    /**
     * `'total` in a file that reads it with `{:syms [total]}`. Any other quoted
     * name can be code that a macro builds. A syntax quote reads as a `quote`
     * as well, one that starts where its symbol does.
     *
     * @param PersistentListInterface<mixed> $form
     */
    private function isSymbolKey(PersistentListInterface $form): bool
    {
        if ($this->symbolKeys === [] || count($form) !== 2) {
            return false;
        }

        $head = $form->get(0);
        $quoted = $form->get(1);

        return $head instanceof Symbol
            && $head->getFullName() === Symbol::NAME_QUOTE
            && $quoted instanceof Symbol
            && isset($this->symbolKeys[$quoted->getFullName()])
            && $quoted->getStartLocation()?->getColumn() !== $form->getStartLocation()?->getColumn();
    }
}
