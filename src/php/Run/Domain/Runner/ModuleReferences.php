<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Runner;

use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;

use function array_keys;
use function preg_match_all;

/**
 * The `phel.*` modules a source names outside its `ns` form. A qualified
 * reference such as `phel.json/encode` needs no `(:require ...)`, so the
 * declared dependencies alone miss it.
 *
 * Works on text, not on parsed forms: a name inside a macro template, a quoted
 * symbol or a comment counts too. One module too many costs a load, one too few
 * breaks a test.
 *
 * @internal
 */
final class ModuleReferences
{
    private const string NAME = '(?<![\w.\\\\-])(?:phel|clojure)[.\\\\][\w.\\\\-]*\w';

    /**
     * Any mention, for a project file: it can reach a module through a bare
     * name, as in `(find-ns 'phel.json)`.
     *
     * @return list<string>
     */
    public static function mentionedIn(string $source): array
    {
        return self::match('#' . self::NAME . '#u', $source);
    }

    /**
     * Qualified names only, for a library file: its comments and docstrings
     * name many modules it never calls.
     *
     * @return list<string>
     */
    public static function calledIn(string $source): array
    {
        return self::match('#' . self::NAME . '(?=/)#u', $source);
    }

    /**
     * @return list<string>
     */
    private static function match(string $pattern, string $source): array
    {
        if (preg_match_all($pattern, $source, $matches) === false) {
            return [];
        }

        $modules = [];
        foreach ($matches[0] as $name) {
            $modules[FrameworkNamespaces::clojureTarget($name) ?? Munge::canonicalNs($name)] = true;
        }

        return array_keys($modules);
    }
}
