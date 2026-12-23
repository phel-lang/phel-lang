<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\MetaInterface;

/**
 * `^{:check s/blank?} x` holds code that is evaluated, `^string x` names a type.
 *
 * @internal
 */
final class MetadataForm
{
    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public static function of(mixed $form): ?PersistentMapInterface
    {
        $meta = $form instanceof MetaInterface ? $form->getMeta() : null;

        return $meta instanceof PersistentMapInterface ? $meta->remove(Keyword::create('tag')) : null;
    }

    /**
     * `Point` of `^Point p`, null for a form without a type.
     */
    public static function typeOf(mixed $form): mixed
    {
        $meta = $form instanceof MetaInterface ? $form->getMeta() : null;

        return $meta instanceof PersistentMapInterface ? $meta->find(Keyword::create('tag')) : null;
    }
}
