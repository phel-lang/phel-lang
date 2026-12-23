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
use function array_last;
use function count;
use function explode;
use function implode;
use function in_array;
use function ltrim;
use function mb_strlen;
use function preg_match_all;
use function preg_split;
use function str_ends_with;
use function str_replace;
use function strlen;
use function substr;
use function substr_count;

/**
 * The places in one file that name a definition, by its `namespace/name`. A
 * local is none: a rename that took `total` in `{:keys [total]}` along would
 * make the code read another key.
 *
 * What a name in some places means depends on other files: `Suit/hearts` is a
 * case of `Suit` when that is an enum, and `area` in `(extend-type :string Shape
 * (area [s] 1))` belongs to `Shape` when that is a protocol. Such a place is kept
 * with the type or the protocol, and {@see DefinitionTable} knows whether it is one.
 *
 * @phpstan-type Uses array{
 *     names: array<string, list<Location>>,
 *     types: array<string, list<Location>>,
 *     methods: array<string, array<string, list<Location>>>,
 * }
 *
 * @internal
 */
final class ReferenceCollector
{
    /** The part where the protocols and their methods start. */
    private const array IMPLEMENTATIONS = [
        'reify' => 1,
        'extend-type' => 2,
        'extend-protocol' => 1,
        'defrecord' => 3,
        'deftype' => 3,
        'defstruct' => 3,
        'defenum' => 2,
    ];

    private string $namespace = '';

    /** @var array{aliases: array<string, string>, refers: array<string, string>} */
    private array $requires = ['aliases' => [], 'refers' => []];

    /** @var array<string, string> the PHP class behind each name of a `:use` clause */
    private array $imports = [];

    /** @var array<string, list<Location>> */
    private array $names = [];

    /** @var array<string, list<Location>> by `app.shapes/Point`, or by `\app\shapes\Point` for a PHP class */
    private array $types = [];

    /** @var array<string, array<string, list<Location>>> by the protocol, as in `$types`, and by the method */
    private array $methods = [];

    /** @var array<string, true> */
    private readonly array $symbolKeys;

    public function __construct(private readonly string $source, private readonly string $uri)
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
     * must rewrite `add` in `(:require app.calc :refer [add])`. So is a class in
     * a `:use` clause, which can be the one of a record.
     */
    public function collectReferred(mixed $form): void
    {
        if (!$form instanceof PersistentListInterface && !$form instanceof PersistentVectorInterface) {
            return;
        }

        $head = $form instanceof PersistentListInterface && count($form) > 0 ? $form->get(0) : null;
        if ($form instanceof PersistentListInterface && $head instanceof Keyword && $head->getName() === 'use') {
            $this->collectImports($form);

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
     * @return Uses
     */
    public function uses(): array
    {
        $this->collectTypesInStrings();

        return ['names' => $this->names, 'types' => $this->types, 'methods' => $this->methods];
    }

    private function collectFrom(mixed $form, LocalScopes $locals): void
    {
        $this->collectType(MetadataForm::typeOf($form));
        $metadata = MetadataForm::of($form);
        if ($metadata instanceof PersistentMapInterface) {
            $this->collectFrom($metadata, $locals);
        }

        if ($form instanceof Symbol) {
            if (!$locals->bindingOf($form) instanceof Symbol) {
                $this->add($form);
            }

            return;
        }

        if ($form instanceof PersistentListInterface && $this->isSymbolKey($form)) {
            return;
        }

        $head = $form instanceof PersistentListInterface && count($form) > 0 ? $form->get(0) : null;
        if ($form instanceof PersistentListInterface && $head instanceof Symbol && $head->getFullName() === 'use') {
            $this->collectImports($form);

            return;
        }

        $start = $head instanceof Symbol ? self::IMPLEMENTATIONS[$head->getName()] ?? null : null;
        if ($form instanceof PersistentListInterface && $start !== null) {
            $this->collectImplementations($form, $start, $locals);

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

    /**
     * `^Point p`, `^?Point p` and `^{:tag [Point Countable]} p`.
     */
    private function collectType(mixed $tag): void
    {
        if ($tag instanceof PersistentListInterface || $tag instanceof PersistentVectorInterface) {
            foreach ($tag as $part) {
                $this->collectType($part);
            }
        } elseif ($tag instanceof Symbol) {
            $this->addType($tag, ltrim($tag->getName(), '?'));
        }
    }

    /**
     * `^"?Point" p` and `^{:tag "Point|null"} p`. The reader gives a string no
     * place, so the text is searched for them.
     */
    private function collectTypesInStrings(): void
    {
        preg_match_all('/(?:\^|:tag\s+)"\K[^"]+/', $this->source, $tags, PREG_OFFSET_CAPTURE);
        foreach ($tags[0] as [$tag, $tagOffset]) {
            preg_match_all('/[^|&?()\s]+/', $tag, $types, PREG_OFFSET_CAPTURE);
            foreach ($types[0] as [$type, $offset]) {
                $before = substr($this->source, 0, $tagOffset + $offset + strlen($type));
                $line = 1 + substr_count($before, "\n");
                $endCol = 1 + mb_strlen(array_last(explode("\n", $before)));
                $name = $this->shortName($type);
                $this->types[$this->typeKeyOf(null, str_replace('\\\\', '\\', $type))][] = new Location($this->uri, $line, $endCol - mb_strlen($name), $line, $endCol);
            }
        }
    }

    /**
     * `(:use app.shapes.Point DateTime :as Date)`
     *
     * @param PersistentListInterface<mixed> $clause
     */
    private function collectImports(PersistentListInterface $clause): void
    {
        $size = count($clause);
        for ($i = 1; $i < $size; ++$i) {
            $class = $clause->get($i);
            if (!$class instanceof Symbol) {
                continue;
            }

            $option = $i + 1 < $size ? $clause->get($i + 1) : null;
            $alias = $option instanceof Keyword && $i + 2 < $size ? $clause->get($i + 2) : null;
            $key = $this->classKey($class->getFullName());
            $this->imports[$alias instanceof Symbol ? $alias->getName() : $this->shortName($key)] = $key;
            $this->addType($class, $key);
            $i += $option instanceof Keyword ? 2 : 0;
        }
    }

    /**
     * `(extend-type :string shapes/Shape (area [this] ...))`: the name `area` is
     * the one in the namespace of `Shape`, when that is a protocol.
     *
     * @param PersistentListInterface<mixed> $form
     */
    private function collectImplementations(PersistentListInterface $form, int $start, LocalScopes $locals): void
    {
        $protocol = null;
        $head = $form->get(0);
        $isOneProtocol = $head instanceof Symbol && $head->getName() === 'extend-protocol';
        foreach ($form as $i => $part) {
            $method = $i >= $start && $part instanceof PersistentListInterface && count($part) > 0 ? $part->get(0) : null;
            if ($part instanceof PersistentListInterface && $method instanceof Symbol) {
                $place = $this->placeOf($method, $method->getName());
                if ($protocol !== null && $place instanceof Location) {
                    $this->methods[$protocol][$method->getName()][] = $place;
                }

                foreach ($part as $child) {
                    if ($child !== $method) {
                        $this->collectFrom($child, $locals);
                    }
                }

                continue;
            }

            $this->collectFrom($part, $locals);
            if ($i >= $start && (!$isOneProtocol || $i === $start)) {
                $protocol = $part instanceof Symbol ? $this->typeKeyOf($part->getNamespace(), $part->getName()) : null;
            }
        }
    }

    private function add(Symbol $symbol): void
    {
        $name = $symbol->getName();
        // `&` and `.` are marks in a parameter list, `/` divides.
        if (in_array($name, ['', '&', '.'], true) || $symbol->getFullName() === '/') {
            return;
        }

        if (str_ends_with($name, '.')) {
            // `(Point. 1 2)`
            $this->addType($symbol, substr($name, 0, -1), 1);

            return;
        }

        $namespace = $symbol->getNamespace();
        if ($namespace === null && isset($this->imports[$name])) {
            $this->addType($symbol, $name);

            return;
        }

        $place = $this->placeOf($symbol, $name);
        if ($place instanceof Location) {
            $this->names[$this->keyOf($namespace, $name)][] = $place;
        }

        if ($namespace !== null && !isset($this->requires['aliases'][$namespace])) {
            // `Suit/hearts`
            $this->addType(Symbol::create($namespace)->copyLocationFrom($symbol), $namespace, 1 + mb_strlen($name));
        }
    }

    /**
     * @param int $behind the number of characters between the name and the end of the symbol
     */
    private function addType(Symbol $symbol, string $name, int $behind = 0): void
    {
        $place = $this->placeOf($symbol, $this->shortName($name), $behind);
        if ($name !== '' && $place instanceof Location) {
            $this->types[$this->typeKeyOf($symbol->getNamespace(), $name)][] = $place;
        }
    }

    /**
     * The span of the name alone, `add` in `calc/add`, so a rename that rewrites
     * it keeps the alias or namespace in front.
     */
    private function placeOf(Symbol $symbol, string $name, int $behind = 0): ?Location
    {
        $start = $symbol->getStartLocation();
        if (!$start instanceof SourceLocation) {
            return null;
        }

        $end = $symbol->getEndLocation();
        $endCol = 1 - $behind + ($end instanceof SourceLocation && $end->getLine() === $start->getLine()
            ? $end->getColumn()
            : $start->getColumn() + mb_strlen($symbol->getFullName()));

        return new Location($this->uri, $start->getLine(), $endCol - mb_strlen($name), $start->getLine(), $endCol);
    }

    /**
     * `app.shapes/Point`, or `\app\shapes\Point` when the file names the PHP class.
     */
    private function typeKeyOf(?string $namespace, string $name): string
    {
        if ($namespace !== null) {
            return $this->keyOf($namespace, $name);
        }

        return $this->imports[$name] ?? ($this->shortName($name) === $name ? $this->keyOf(null, $name) : $this->classKey($name));
    }

    private function classKey(string $class): string
    {
        return '\\' . ltrim(str_replace('.', '\\', $class), '\\');
    }

    /**
     * `Point` of `app.shapes.Point`.
     */
    private function shortName(string $class): string
    {
        return array_last(explode('\\', str_replace('.', '\\', $class)));
    }

    /**
     * An alias stands for its namespace and a `:refer`red name belongs to the
     * one it comes from. Any other name is taken for one of this file.
     */
    private function keyOf(?string $namespace, string $name): string
    {
        $namespace = $namespace === null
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
