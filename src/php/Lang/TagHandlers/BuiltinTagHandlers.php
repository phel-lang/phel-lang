<?php

declare(strict_types=1);

namespace Phel\Lang\TagHandlers;

use Phel\Lang\TagRegistry;

/**
 * Registers Phel's built-in tagged-literal handlers with the global
 * `TagRegistry`. Safe to call multiple times: a tag that already has a
 * handler keeps it, so `register-tag` and EDN `:readers` can override
 * `#inst` and `#uuid`.
 */
final class BuiltinTagHandlers
{
    /**
     * The identifiers of tags that resolve to node-structure-aware
     * handlers implemented directly in the reader instead of a
     * registry callable (e.g. `#php` which dispatches on the token type
     * of its following form).
     *
     * @var list<string>
     */
    public const array RESERVED = ['php'];

    public static function registerAll(TagRegistry $registry): void
    {
        if (!$registry->has('inst')) {
            $registry->register('inst', new InstTagHandler());
        }

        if (!$registry->has('regex')) {
            $registry->register('regex', new RegexTagHandler());
        }

        if (!$registry->has('uuid')) {
            $registry->register('uuid', new UUIDTagHandler());
        }
    }
}
