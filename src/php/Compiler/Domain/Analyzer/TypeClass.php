<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\Collections\Struct\AbstractPersistentStruct;
use Phel\Lang\Registry;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;
use Throwable;

use function class_exists;
use function is_subclass_of;

/**
 * The name of a type in a class position.
 *
 * `defstruct`, `deftype`, `defrecord` and `defexception` define the name as a
 * constructor fn, so `(Point 1 2)` works. `new`, `instance?`, `catch`, a `:tag`
 * and the parent of an exception read it as the class instead, as Clojure does:
 * `(new Point 1 2)`, `(instance? Point p)`. The class exists whenever the var
 * resolves, because the same namespace load declares both.
 *
 * @internal
 */
final class TypeClass
{
    public static function reread(?AbstractNode $resolved, NodeEnvironmentInterface $env): ?PhpClassNameNode
    {
        if (!$resolved instanceof GlobalVarNode) {
            return null;
        }

        $class = self::classOf($resolved);

        return class_exists($class, false) && self::hasConstructorFn($class) ? self::node($class, $resolved, $env) : null;
    }

    /**
     * As {@see self::reread()}, also where no class exists: `phel lint` reads a
     * file without running it. A type is known there by the predicate that comes
     * with it, `Oops?` for `Oops`.
     */
    public static function rereadUnrun(?AbstractNode $resolved, NodeEnvironmentInterface $env, AnalyzerInterface $analyzer): ?PhpClassNameNode
    {
        if (!$resolved instanceof GlobalVarNode) {
            return null;
        }

        $name = $resolved->getName()->getName();
        $isLoaded = Registry::getInstance()->isDefined(new Munge()->encodeRegistryKey($resolved->getNamespace()), $name);
        $predicate = Symbol::createForNamespace($resolved->getNamespace(), $name . '?');

        return !$isLoaded && $analyzer->resolve($predicate, $env) instanceof GlobalVarNode
            ? self::node(self::classOf($resolved), $resolved, $env)
            : self::reread($resolved, $env);
    }

    private static function classOf(GlobalVarNode $var): string
    {
        $munge = new Munge();

        return $munge->encodePhpNs($var->getNamespace()) . '\\' . $munge->encode($var->getName()->getName());
    }

    private static function node(string $class, GlobalVarNode $var, NodeEnvironmentInterface $env): PhpClassNameNode
    {
        $name = Symbol::create('\\' . $class)->copyLocationFrom($var->getName());

        return new PhpClassNameNode($env, $name, $var->getStartSourceLocation());
    }

    /**
     * @param class-string $class
     */
    private static function hasConstructorFn(string $class): bool
    {
        return is_subclass_of($class, AbstractPersistentStruct::class) || is_subclass_of($class, Throwable::class);
    }
}
