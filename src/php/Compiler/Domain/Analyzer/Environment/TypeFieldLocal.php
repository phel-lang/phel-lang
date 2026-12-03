<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

/**
 * A `deftype` method binds each field it uses as a local and marks the binding
 * symbol with `:phel/field-of`, naming the receiver. Only the PHP name the
 * binding gets carries the mark on (`:phel/field-local-of`), so a read of a
 * mutable field goes to the object and sees a `set!` made earlier in the same
 * method, while any nested binding of the same name, a `fn` parameter
 * included, stays a plain local.
 *
 * @internal
 */
final class TypeFieldLocal
{
    private const string FIELD_OF = 'field-of';

    private const string MUTABLE = 'field-mutable';

    private const string LOCAL_OF = 'field-local-of';

    private const string LOCAL_MUTABLE = 'field-local-mutable';

    public static function isMutableDeclaration(Symbol $field): bool
    {
        $meta = $field->getMeta();

        return self::findPlain($meta, 'volatile-mutable') === true
            || self::findPlain($meta, 'unsynchronized-mutable') === true;
    }

    public static function carry(Symbol $binding, Symbol $shadow): Symbol
    {
        $meta = $binding->getMeta();
        $owner = self::find($meta, self::FIELD_OF);
        if (!$owner instanceof Symbol) {
            return $shadow;
        }

        $fieldOf = Keyword::create(self::LOCAL_OF, 'phel');
        $mutable = Keyword::create(self::LOCAL_MUTABLE, 'phel');
        $shadowMeta = $shadow->getMeta() ?? Phel::map();

        return $shadow->withMeta(
            $shadowMeta
                ->put($fieldOf, $owner)
                ->put($mutable, self::find($meta, self::MUTABLE) === true),
        );
    }

    /**
     * The receiver whose field `$local` reads through, or null when `$local`
     * is not a mutable field.
     */
    public static function mutableOwner(Symbol $local): ?Symbol
    {
        $meta = $local->getMeta();
        $owner = self::find($meta, self::LOCAL_OF);

        return $owner instanceof Symbol && self::find($meta, self::LOCAL_MUTABLE) === true ? $owner : null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    private static function find(?PersistentMapInterface $meta, string $name): mixed
    {
        return $meta instanceof PersistentMapInterface ? $meta->find(Keyword::create($name, 'phel')) : null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    private static function findPlain(?PersistentMapInterface $meta, string $name): mixed
    {
        return $meta instanceof PersistentMapInterface ? $meta->find(Keyword::create($name)) : null;
    }
}
