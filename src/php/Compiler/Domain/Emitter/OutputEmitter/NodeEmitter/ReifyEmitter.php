<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\ReifyNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\MetaInterface;
use Phel\Lang\SourceLocation;

use function assert;
use function implode;

/**
 * Emits a PHP anonymous class for reify* expressions.
 *
 * Generates: new class($captured...) implements \A { properties; constructor; methods; }
 * Each method has access to captured locals via $this->property.
 *
 * @internal
 */
final readonly class ReifyEmitter implements NodeEmitterInterface
{
    private const string META_PROPERTY = '__phelMeta';

    public function __construct(
        private OutputEmitterInterface $outputEmitter,
        private MethodEmitter $methodEmitter,
        private ClosureEmitterHelper $closureHelper,
    ) {}

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof ReifyNode);

        $uses = $node->getUses();
        $env = $node->getEnv();
        $loc = $node->getStartSourceLocation();

        $this->outputEmitter->emitContextPrefix($env, $loc);
        $this->outputEmitter->emitStr('new class(', $loc);

        $this->closureHelper->emitConstructorArguments($uses, $env, $loc);
        $this->outputEmitter->emitStr(')', $loc);
        $carriesMeta = $this->carriesMeta($node);
        $interfaceNames = $carriesMeta
            ? [...$node->getInterfaceNames(), '\\' . MetaInterface::class]
            : $node->getInterfaceNames();
        if ($interfaceNames !== []) {
            $this->outputEmitter->emitStr(' implements ' . implode(', ', $interfaceNames), $loc);
        }

        $this->outputEmitter->emitLine(' {', $loc);
        $this->outputEmitter->increaseIndentLevel();
        $this->outputEmitter->enterClassScope();

        if ($carriesMeta) {
            $this->outputEmitter->emitLine('private ?\\' . PersistentMapInterface::class . ' $' . self::META_PROPERTY . ' = null;', $loc);
        }

        $this->closureHelper->emitProperties($uses, $env, $loc);
        $this->closureHelper->emitConstructor($uses, $env, $loc);

        $this->emitMethods($node);

        if ($carriesMeta) {
            $this->emitMetaMethods($loc);
        }

        $this->outputEmitter->exitClassScope();
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitStr('}', $loc);
        $this->outputEmitter->emitContextSuffix($env, $loc);
    }

    /**
     * `meta` and `with-meta` work on a reify object, as in Clojure, unless
     * its own methods already take those names.
     */
    private function carriesMeta(ReifyNode $node): bool
    {
        foreach ($node->getMethods() as $method) {
            $name = $method->getName()->getName();
            if ($name === 'getMeta' || $name === 'withMeta') {
                return false;
            }
        }

        return true;
    }

    private function emitMetaMethods(?SourceLocation $loc): void
    {
        $mapType = '?\\' . PersistentMapInterface::class;
        $property = '$this->' . self::META_PROPERTY;

        $this->outputEmitter->emitLine();
        $this->outputEmitter->emitLine('public function getMeta(): ' . $mapType . ' {', $loc);
        $this->outputEmitter->increaseIndentLevel();
        $this->outputEmitter->emitLine('return ' . $property . ';', $loc);
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitLine('}', $loc);
        $this->outputEmitter->emitLine();
        $this->outputEmitter->emitLine("#[\\NoDiscard('the result is a new instance, the receiver is unchanged')]", $loc);
        $this->outputEmitter->emitLine('public function withMeta(' . $mapType . ' $meta): static {', $loc);
        $this->outputEmitter->increaseIndentLevel();
        $this->outputEmitter->emitLine('$copy = clone $this;', $loc);
        $this->outputEmitter->emitLine('$copy->' . self::META_PROPERTY . ' = $meta;', $loc);
        $this->outputEmitter->emitLine('return $copy;', $loc);
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitLine('}', $loc);
    }

    private function emitMethods(ReifyNode $node): void
    {
        $methods = $node->getMethods();
        foreach ($methods as $i => $method) {
            if ($i > 0 || $node->getUses() !== [] || $this->carriesMeta($node)) {
                $this->outputEmitter->emitLine();
            }

            $this->methodEmitter->emit($method->getName()->getName(), $method->getFnNode());
        }
    }
}
