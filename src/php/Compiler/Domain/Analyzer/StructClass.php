<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\Collections\Struct\AbstractPersistentStruct;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;

use function class_exists;
use function is_subclass_of;

/**
 * The name of a `defstruct`, `deftype` or `defrecord` in a class position.
 *
 * The name is defined as the type's constructor fn, so `(Point 1 2)` keeps
 * working. `new` and `php/instanceof` read it as the class instead, as
 * Clojure does: `(new Point 1 2)`, `(instance? Point p)`. The class exists
 * whenever the var resolves, because the same namespace load declares both.
 *
 * @internal
 */
final class StructClass
{
    public static function reread(?AbstractNode $resolved, NodeEnvironmentInterface $env): ?PhpClassNameNode
    {
        if (!$resolved instanceof GlobalVarNode) {
            return null;
        }

        $munge = new Munge();
        $class = $munge->encodePhpNs($resolved->getNamespace()) . '\\' . $munge->encode($resolved->getName()->getName());
        if (!class_exists($class, false) || !is_subclass_of($class, AbstractPersistentStruct::class)) {
            return null;
        }

        $name = Symbol::create('\\' . $class)->copyLocationFrom($resolved->getName());

        return new PhpClassNameNode($env, $name, $resolved->getStartSourceLocation());
    }
}
