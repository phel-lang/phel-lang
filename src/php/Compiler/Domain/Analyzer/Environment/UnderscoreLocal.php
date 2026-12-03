<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

/**
 * A `_` binding gets a fresh local, so `(fn [_ _] ...)` and `(let [[_ _] v] ...)`
 * emit distinct PHP names. The fresh local is marked, and the environment
 * remembers the innermost `_` local, so a later `_` reads it as in Clojure.
 *
 * @internal
 */
final class UnderscoreLocal
{
    private const string MARK = 'phel/underscore-local';

    public static function isUnderscore(Symbol $symbol): bool
    {
        return $symbol->getNamespace() === null && $symbol->getName() === '_';
    }

    public static function freshFor(Symbol $binding): Symbol
    {
        return Symbol::gen()
            ->copyLocationFrom($binding)
            ->withMeta(Phel::map(Keyword::create(self::MARK), true));
    }

    /**
     * True for a local a read of `_` may refer to: a fresh `_` local, or a `_`
     * that `loop`, `foreach` or `catch` bound under its own name.
     */
    public static function isBinding(Symbol $local): bool
    {
        return self::isMarked($local) || self::isUnderscore($local);
    }

    private static function isMarked(Symbol $local): bool
    {
        $meta = $local->getMeta();

        return $meta instanceof PersistentMapInterface && $meta->find(Keyword::create(self::MARK)) === true;
    }
}
