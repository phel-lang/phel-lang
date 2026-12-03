<?php

declare(strict_types=1);

namespace Phel\Lang;

use InvalidArgumentException;

use function is_object;
use function method_exists;
use function sprintf;

/**
 * Compiled `deref` / `reset!` check that a receiver is a reference before
 * the direct method call, so a non-reference throws a Phel error instead of
 * PHP's `Error`. Compiled code tests `instanceof Atom` first and only calls
 * this for other receivers.
 *
 * Do NOT rename: `AtomMethodCallEmitter` bakes this FQN into generated PHP,
 * and cached `.phel` artifacts keep calling it by that name.
 */
final class ReferenceCheck
{
    private function __construct() {}

    public static function requireMethod(mixed $x, string $method, string $fnName): object
    {
        if (is_object($x) && method_exists($x, $method)) {
            return $x;
        }

        $type = PhelType::nameOf($x);

        throw new InvalidArgumentException(sprintf(
            '%s expects a reference type, got %s',
            $fnName,
            is_object($x) ? $type . ' ' . $x::class : $type,
        ));
    }
}
