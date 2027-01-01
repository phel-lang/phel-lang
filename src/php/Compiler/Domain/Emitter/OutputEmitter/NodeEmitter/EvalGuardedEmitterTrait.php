<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Closure;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpStringEscape;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;

use function ob_get_clean;
use function ob_start;
use function sprintf;
use function var_export;

/**
 * Shared decision for emitters that generate a top-level PHP type declaration
 * (`defstruct`, `defexception`, `defenum`, `definterface`). The declaration
 * must be lifted into an `eval()` when it would otherwise land somewhere PHP
 * forbids: inside a function wrapper in statement mode (namespace not
 * allowed), inside another class's method body, e.g. used inside a
 * `deftest` body, or in the PHP namespace of another Phel namespace, after an
 * `in-ns` in the middle of a file.
 *
 * Using emitters must expose the `$outputEmitter` property (as every node
 * emitter already does).
 *
 * @property-read OutputEmitterInterface $outputEmitter
 *
 * @internal
 */
trait EvalGuardedEmitterTrait
{
    private function shouldEmitViaEval(string $namespace): bool
    {
        if ($this->outputEmitter->getOptions()->isStatementEmitMode()) {
            return true;
        }

        return $this->outputEmitter->isInsideClassScope()
            || $this->outputEmitter->isInsideOtherPhpNamespace($namespace);
    }

    /**
     * Emits `$emitBody` inside an `if (!<exists>('<fqcn>'))` guard: inline when
     * the file already declared the namespace, otherwise captured and
     * handed to `eval()` together with its own `namespace` statement.
     *
     * @param Closure():void $emitBody
     */
    private function emitGuardedTypeDeclaration(
        string $namespace,
        string $name,
        string $existsFunction,
        ?SourceLocation $sourceLocation,
        Closure $emitBody,
    ): void {
        $ns = $this->outputEmitter->mungeEncodePhpNs($namespace);
        $fqcn = $ns . '\\' . $this->outputEmitter->mungeEncode($name);
        $guard = 'if (!' . $existsFunction . "('" . $fqcn . "')) {";

        if (!$this->shouldEmitViaEval($namespace)) {
            $this->outputEmitter->emitLine($guard, $sourceLocation);
            $emitBody();
            $this->outputEmitter->emitLine('}', $sourceLocation);

            return;
        }

        ob_start();
        $emitBody();
        $body = (string) ob_get_clean();

        $this->outputEmitter->emitLine($guard, $sourceLocation);
        $this->outputEmitter->increaseIndentLevel();
        $this->outputEmitter->emitLine(
            'eval(' . var_export('namespace ' . $ns . ";\n" . $body, true) . ');',
            $sourceLocation,
        );
        // The `namespace` line inside the string is a line of the file, too.
        $this->outputEmitter->getSourceMapState()->incGeneratedLines();
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitLine('}', $sourceLocation);
    }

    /**
     * A cached file declares the type without the analyzer, which would not
     * know the name when it compiles a file that uses it.
     */
    private function emitTypeRegistration(string $namespace, string $name): void
    {
        if (!$this->outputEmitter->getOptions()->isCacheEmitMode()) {
            return;
        }

        $this->outputEmitter->emitLine(sprintf(
            '\\%s::getInstance()->addInterface("%s", \\%s::create("%s"));',
            GlobalEnvironmentSingleton::class,
            PhpStringEscape::doubleQuoted($namespace),
            Symbol::class,
            PhpStringEscape::doubleQuoted($name),
        ));
    }
}
