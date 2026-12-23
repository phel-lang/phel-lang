<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

/**
 * `Object (toString [this] ...)` in a record or `reify`, the way of Clojure to
 * say how a value turns into a string. PHP has an interface for that.
 *
 * @internal
 */
final class ClojureObject
{
    public const string NAME = 'Object';

    public const string ADVICE = 'For the toString of Clojure, write \Stringable (__toString [this] ...)';
}
