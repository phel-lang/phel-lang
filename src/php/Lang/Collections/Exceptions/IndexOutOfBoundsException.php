<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\Exceptions;

use OutOfBoundsException;

/**
 * Extends SPL's `OutOfBoundsException` so that an index error is catchable the
 * same way however the call was compiled.
 *
 * `phel.core/nth` throws `\OutOfBoundsException` from its own body, but a `nth`
 * on a statically typed collection is lowered to `->get()`, which throws this.
 * Both spellings are the same error. With `Exception` as the only common
 * ancestor, `(try ... (catch \OutOfBoundsException e ...))` would catch one
 * and not the other depending on whether the binding carries a tag.
 */
final class IndexOutOfBoundsException extends OutOfBoundsException {}
