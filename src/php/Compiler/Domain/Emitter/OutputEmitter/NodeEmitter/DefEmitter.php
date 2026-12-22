<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\DefNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpStringEscape;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;

use function assert;

/**
 * @internal
 */
final class DefEmitter implements NodeEmitterInterface
{
    use WithOutputEmitterTrait;

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof DefNode);

        $env = $node->getEnv();
        $this->outputEmitter->emitContextPrefix($env, $node->getStartSourceLocation());

        $registryKey = $this->outputEmitter->mungeEncodeRegistryKey($node->getNamespace());
        $ns = '"' . PhpStringEscape::doubleQuoted($registryKey) . '"';
        $name = PhpStringEscape::doubleQuoted($node->getName()->getName());
        // As the first argument it is evaluated before the value, and valid
        // wherever the definition stands.
        $firstNs = $this->isDeclaredWhenItRuns($node, $registryKey)
            ? '\\' . GlobalEnvironmentSingleton::class . '::declare(' . $ns . ', "' . $name . '")'
            : $ns;

        $isWrapped = $node->isDefonce() && $env->isContext(NodeEnvironment::CONTEXT_EXPRESSION);
        if ($node->isDefonce()) {
            // One expression, because at a prompt it stands after `return`.
            // `isDefined`, unlike `hasDefinition`, tells a stored `null` from
            // a missing entry, so `(defonce x nil)` keeps its value, too.
            $this->outputEmitter->emitStr(($isWrapped ? '(' : '') . '\\Phel::isDefined(' . $firstNs . ', "' . $name . '") ? null : ');
            $firstNs = $ns;
        }

        $this->outputEmitter->emitLine('\\Phel::addDefinition(');
        $this->outputEmitter->increaseIndentLevel();
        $this->outputEmitter->emitLine($firstNs . ',');
        $this->outputEmitter->emitLine('"' . $name . '",');
        $this->outputEmitter->emitNode($node->getInit());
        if ($node->getMeta()->getKeyValues() !== []) {
            $this->outputEmitter->emitLine(',');
            // Deferred, not because the map is large but because there are so
            // many of them: loading a namespace builds one per definition, and
            // the readers (`phel doc`, `(meta …)`, the LSP, and the analyzer
            // asking about `:macro` or `:inline`) touch a small fraction of
            // them. `Registry::getDefinitionMetaData()` forces the closure on
            // first read and replaces it with the map.
            $this->outputEmitter->emitStr('static fn() => ', $node->getStartSourceLocation());
            $this->outputEmitter->emitNode($node->getMeta());
        }

        $this->outputEmitter->emitLine();
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitStr($isWrapped ? '))' : ')');
        if (!$env->isContext(NodeEnvironment::CONTEXT_EXPRESSION)) {
            $this->outputEmitter->emitLine(';');
        }
    }

    /**
     * Code from the cache was not analyzed in this process, so the analyzer has
     * to learn its definitions from it. The end of the file does that for those
     * at the top level. One that is nested may never run.
     */
    private function isDeclaredWhenItRuns(DefNode $node, string $registryKey): bool
    {
        return $this->outputEmitter->getOptions()->isCacheEmitMode()
            && !$this->outputEmitter->getDeferredDefinitions()->defer($node, $registryKey);
    }
}
