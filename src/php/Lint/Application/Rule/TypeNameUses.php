<?php

declare(strict_types=1);

namespace Phel\Lint\Application\Rule;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\MetaInterface;
use Phel\Lang\Symbol;

use function array_any;
use function array_filter;
use function array_keys;
use function array_values;
use function ltrim;
use function str_contains;
use function str_replace;
use function str_starts_with;

/**
 * Where a file names a type of another namespace as a PHP class: `^shapes/Point`,
 * `^Point` with `:refer`, `app.shapes.Point` and `(:use app.shapes.Point)`. The
 * class is only there when the namespace is required.
 *
 * @internal
 */
final readonly class TypeNameUses
{
    /**
     * @param array<string, true> $aliases in front of a tag
     * @param array<string, true> $names   of tags without an alias
     * @param array<string, true> $classes with dots and underscores
     */
    private function __construct(
        private array $aliases,
        private array $names,
        private array $classes,
    ) {}

    /**
     * @param list<mixed>                    $forms
     * @param PersistentListInterface<mixed> $nsForm
     */
    public static function in(array $forms, PersistentListInterface $nsForm): self
    {
        $aliases = [];
        $names = [];
        $classes = [];
        $visit = static function (mixed $form) use (&$aliases, &$names, &$classes): void {
            if ($form instanceof Symbol && $form->getNamespace() === null && str_contains($form->getName(), '.')) {
                $classes[self::spelled($form->getName())] = true;
            }

            foreach (self::tagsOf($form) as $tag) {
                $name = ltrim($tag->getName(), '?');
                $namespace = $tag->getNamespace();
                if ($namespace !== null) {
                    $aliases[ltrim($namespace, '?')] = true;
                } elseif (str_contains($name, '.')) {
                    $classes[self::spelled($name)] = true;
                } else {
                    $names[$name] = true;
                }
            }
        };

        foreach ($forms as $form) {
            if ($form !== $nsForm) {
                FormWalker::walk($form, $visit, withMetadata: true);
            }
        }

        foreach (NsClauseIterator::clauses($nsForm, 'use') as $clause) {
            foreach ($clause as $part) {
                if ($part instanceof Symbol) {
                    $classes[self::spelled($part->getName())] = true;
                }
            }
        }

        return new self($aliases, $names, $classes);
    }

    /**
     * @param list<string> $refers
     */
    public function need(string $namespace, string $alias, array $refers): bool
    {
        $prefix = self::spelled($namespace) . '.';

        return isset($this->aliases[$alias])
            || isset($this->aliases[$namespace])
            || array_any($refers, fn(string $name): bool => isset($this->names[$name]))
            || array_any(array_keys($this->classes), static fn(string $class): bool => str_starts_with($class, $prefix));
    }

    /**
     * @return list<Symbol>
     */
    private static function tagsOf(mixed $form): array
    {
        $meta = $form instanceof MetaInterface ? $form->getMeta() : null;
        $tag = $meta instanceof PersistentMapInterface ? $meta->find(Keyword::create('tag')) : null;
        $members = $tag instanceof PersistentListInterface || $tag instanceof PersistentVectorInterface ? $tag->toArray() : [$tag];

        return array_values(array_filter($members, static fn(mixed $member): bool => $member instanceof Symbol));
    }

    private static function spelled(string $class): string
    {
        return ltrim(str_replace(['\\', '-'], ['.', '_'], $class), '.');
    }
}
