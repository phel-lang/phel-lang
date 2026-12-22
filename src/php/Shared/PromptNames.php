<?php

declare(strict_types=1);

namespace Phel\Shared;

use Phel\Lang\Registry;

use function in_array;

/**
 * What a prompt offers in each namespace: a name that nothing there has, and
 * nothing in `phel.core`. The `phel.repl` import of
 * `resources/repl/startup.phel` is the same list for `user`.
 *
 * It is a list, and not all that `phel.repl` has, because a mistyped name must
 * not reach the functions there that call a service.
 *
 * @internal
 */
final class PromptNames
{
    public const string LIBRARY = 'phel.repl';

    public const string ALIAS = 'repl';

    private const array NAMES = [
        'apropos',
        'dir',
        'doc',
        'eval-capturing',
        'eval-str',
        'find-doc',
        'load-file',
        'macroexpand',
        'macroexpand-1',
        'ns-list',
        'print-colorful',
        'println-colorful',
        'require',
        'search-doc',
        'source',
        'symbol-info',
        'test-ns',
        'use',
    ];

    /**
     * @return list<string> none outside a prompt
     */
    public static function all(): array
    {
        return self::isAtPrompt() ? self::NAMES : [];
    }

    public static function has(string $name): bool
    {
        return in_array($name, self::NAMES, true) && self::isAtPrompt();
    }

    public static function isAtPrompt(): bool
    {
        return Registry::getInstance()->getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::REPL_MODE) === true;
    }
}
