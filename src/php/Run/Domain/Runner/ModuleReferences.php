<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Runner;

use Phel\Shared\FrameworkNamespaces;

use function array_keys;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_replace;

/**
 * The `phel.*` modules a source names outside its `ns` form. A qualified
 * reference such as `phel.json/encode` needs no `(:require ...)`, so the
 * declared dependencies alone miss it.
 *
 * Works on text, not on parsed forms: a name inside a macro template, a quoted
 * symbol or a comment counts too. One module too many costs a load, one too few
 * breaks a test. The patterns stay without `u`: every name is ASCII, and that
 * flag makes a file with one invalid byte match nothing.
 *
 * @internal
 */
final class ModuleReferences
{
    private const string NAME = '(?<![\w.\\\\-])(?:phel|clojure)[.\\\\][\w.\\\\-]*\w';

    private const string SYMBOL_CHARACTER = '[\w*+!?<>=$%&-]';

    /**
     * Any mention, for a project file: it can reach a module through a bare
     * name, as in `(find-ns 'phel.json)`.
     *
     * @return list<string>
     */
    public static function mentionedIn(string $source): array
    {
        return self::match('#' . self::NAME . '#', $source);
    }

    /**
     * Qualified names only, for a library file: its comments and docstrings
     * name many modules it never calls.
     *
     * @return list<string>
     */
    public static function calledIn(string $source): array
    {
        return self::match('#' . self::NAME . '(?=/)#', $source);
    }

    /**
     * Whether the source compiles code that nobody can read before the run, so
     * the modules it names stay unknown: a string, a form or a file that only
     * exists at run time, through Phel or through a facade of the PHP API.
     * Outside the scanned directories that includes the parts a file pulls in
     * with `load`.
     */
    public static function loadsUnseenCode(string $source, bool $isScanned): bool
    {
        $names = 'eval(?:-[\w-]+|File)?|compile|load-file|load-string|Phel(?:/|::)run'
            . '|(?:Compiler|Build|Run)Facade(?:Interface)?'
            . ($isScanned ? '' : '|load');

        return preg_match('#(?<!' . self::SYMBOL_CHARACTER . ')(?:' . $names . ')(?!' . self::SYMBOL_CHARACTER . ')#', $source) === 1;
    }

    /**
     * @return list<string>
     */
    private static function match(string $pattern, string $source): array
    {
        preg_match_all($pattern, $source, $matches);

        $modules = [];
        foreach ($matches[0] as $name) {
            // `"phel\\walk"` in a string, and `phel.http_client` as PHP spells it.
            $name = (string) preg_replace('#[.\\\\]+#', '.', $name);
            foreach ([$name, str_replace('_', '-', $name)] as $spelling) {
                $modules[FrameworkNamespaces::clojureTarget($spelling) ?? $spelling] = true;
            }
        }

        return array_keys($modules);
    }
}
