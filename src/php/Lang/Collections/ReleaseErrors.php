<?php

declare(strict_types=1);

namespace Phel\Lang\Collections;

use Error;
use Exception;
use ReflectionProperty;
use Throwable;

use function spl_object_id;

/**
 * Collects the errors that element destructors throw while a long collection
 * is released in a loop, so the loop goes on and no error is lost.
 *
 * @internal
 */
final class ReleaseErrors
{
    /**
     * Returns `$first` with the links of `$later`'s chain that it does not hold
     * yet appended to the end of its `previous` chain, so no error is lost and
     * the chain never loops. `$later`'s chain is cut where it meets `$first`'s.
     * `previous` is private, hence the reflection.
     */
    public static function chain(Throwable $first, Throwable $later): Throwable
    {
        $seen = [];
        $last = $first;
        for ($link = $first; $link instanceof Throwable; $link = $link->getPrevious()) {
            $seen[spl_object_id($link)] = true;
            $last = $link;
        }

        $tail = null;
        for ($link = $later; $link instanceof Throwable && !isset($seen[spl_object_id($link)]); $link = $link->getPrevious()) {
            $tail = $link;
        }

        if (!$tail instanceof Throwable) {
            return $first;
        }

        if ($tail->getPrevious() instanceof Throwable) {
            self::setPrevious($tail, null);
        }

        self::setPrevious($last, $later);

        return $first;
    }

    private static function setPrevious(Throwable $throwable, ?Throwable $previous): void
    {
        new ReflectionProperty($throwable instanceof Exception ? Exception::class : Error::class, 'previous')->setValue($throwable, $previous);
    }
}
