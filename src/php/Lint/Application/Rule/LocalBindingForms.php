<?php

declare(strict_types=1);

namespace Phel\Lint\Application\Rule;

/**
 * The forms that name locals, for the rules that look at those names. The head
 * of `for`, `doseq` and `foreach` is {@see \Phel\Shared\Binding\IterationHead}.
 *
 * @internal
 */
final class LocalBindingForms
{
    /** Their vector holds `name value` pairs. */
    public const array LET_FORMS = ['let', 'loop', 'if-let', 'when-let', 'if-some', 'when-some', 'when-first'];

    /** The fourth element, the else branch, does not see the name. */
    public const array WITH_ELSE = ['if-let', 'if-some'];

    /** Their vectors hold parameters. */
    public const array FN_FORMS = ['fn', 'defn', 'defn-', 'defmacro', 'defmacro-'];
}
