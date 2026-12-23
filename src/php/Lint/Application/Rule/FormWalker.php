<?php

declare(strict_types=1);

namespace Phel\Lint\Application\Rule;

use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\MetaInterface;

/**
 * Shared depth-first traversal for rules that need to visit every nested
 * form, regardless of collection type. Callers pass a visitor callable
 * and may short-circuit by returning false.
 *
 * @internal
 */
final class FormWalker
{
    /**
     * Visitor returns false to skip descending into the current form;
     * any other return value (including `null` / `void`) continues.
     *
     * @param callable(mixed):mixed $visit
     * @param bool                  $withMetadata also visits what `^{:check s/blank?} x` holds, but not a type such as `^string`
     */
    public static function walk(mixed $form, callable $visit, bool $withMetadata = false): void
    {
        $proceed = $visit($form);
        if ($proceed === false) {
            return;
        }

        $meta = $withMetadata && $form instanceof MetaInterface ? $form->getMeta() : null;
        if ($meta instanceof PersistentMapInterface) {
            self::walk($meta->remove(Keyword::create('tag')), $visit, $withMetadata);
        }

        if ($form instanceof PersistentListInterface || $form instanceof PersistentVectorInterface || $form instanceof PersistentHashSetInterface) {
            foreach ($form as $child) {
                self::walk($child, $visit, $withMetadata);
            }

            return;
        }

        if ($form instanceof PersistentMapInterface) {
            foreach ($form as $k => $v) {
                self::walk($k, $visit, $withMetadata);
                self::walk($v, $visit, $withMetadata);
            }
        }
    }
}
