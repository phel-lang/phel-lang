<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\Cache\BodyConstantScanner;
use Phel\Compiler\Domain\Emitter\OutputEmitter\Cache\ConstantScope;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Lang\Symbol;
use Phel\Shared\BuildConstants;
use Phel\Shared\CompilerConstants;
use Phel\Shared\TagResolver;

use function count;
use function implode;

/**
 * @internal
 */
final readonly class MethodEmitter
{
    public function __construct(
        private OutputEmitterInterface $outputEmitter,
        private ClosureEmitterHelper $closureHelper,
        private BodyConstantScanner $constantScanner = new BodyConstantScanner(),
    ) {}

    /**
     * @param string|null $fallbackReturnType declared when the fn carries no
     *                                        return type of its own, for a
     *                                        method overriding a typed parent
     * @param bool        $readsStructFields  the captured locals are the struct's
     *                                        fields, read from properties named
     *                                        as the fields, not as their locals
     */
    public function emit(string $methodName, FnNode $node, ?string $fallbackReturnType = null, bool $readsStructFields = false): void
    {
        $returnType = $this->returnTypeSuffix($node);
        if ($returnType === '' && $fallbackReturnType !== null) {
            $returnType = ': ' . $fallbackReturnType;
        }

        $this->emitMethodBegin($methodName, $node);
        $this->emitMethodParameterList($node);
        $this->outputEmitter->emitLine(')' . $returnType . ' {', $node->getStartSourceLocation());
        $this->outputEmitter->increaseIndentLevel();
        $this->emitMethodParametersExtraction($node, $readsStructFields);
        $this->emitSelfNameBinding($node);
        $this->emitMethodVariadicParameters($node);
        $this->emitBodyWithConstantScope($node);
        $this->emitMethodEnd($node);
    }

    /**
     * Returns `: <type>` when the fn carries an explicit return type tag,
     * otherwise an empty string. Used to splice the return-type declaration
     * into a PHP signature between the closing paren and the opening brace.
     */
    public function returnTypeSuffix(FnNode $node): string
    {
        $type = $node->getReturnType();
        return $type === null ? '' : ': ' . $type;
    }

    /**
     * Whether the fn's PHP signature can override an `AbstractFn::invokeArityN`
     * slot (`mixed $a1, ...): mixed`) as it is: no param type, no by-ref
     * param, and a return type covariant with `mixed`. PHP rejects a narrower
     * param type or a reference param on an override, and `void` is not a
     * subtype of `mixed`.
     */
    public function hasArityMethodCompatibleSignature(FnNode $node): bool
    {
        if ($node->getReturnType() === 'void') {
            return false;
        }

        foreach ($node->getParams() as $param) {
            $meta = $param->getMeta();
            if ($this->extractTypeTag($meta) !== null || $this->isByRef($meta)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Emits just the parameter list (without surrounding parens or braces).
     * Used by FnAsClassEmitter for both class and closure emission paths.
     */
    public function emitParameters(FnNode $node): void
    {
        $paramsCount = count($node->getParams());

        foreach ($node->getParams() as $i => $symbol) {
            $isVariadicTail = $i === $paramsCount - 1 && $node->isVariadic();
            $meta = $symbol->getMeta();
            $tag = $this->extractTypeTag($meta);
            if ($tag !== null) {
                $this->outputEmitter->emitStr($tag . ' ', $node->getStartSourceLocation());
            }

            if ($isVariadicTail) {
                $this->outputEmitter->emitPhpVariable($symbol, $loc = null, $asReference = false, $isVariadic = true);
            } else {
                $isReference = $this->isByRef($meta);
                $this->outputEmitter->emitPhpVariable($symbol, $loc = null, $isReference);
            }

            if ($i < $paramsCount - 1) {
                $this->outputEmitter->emitStr(', ', $node->getStartSourceLocation());
            }
        }
    }

    /**
     * Emits the function body: variadic wrapping, recur loop, and the body node.
     * Used by FnAsClassEmitter for the closure emission path.
     */
    public function emitBody(FnNode $node): void
    {
        if ($node->isMultiArityChild()) {
            $this->emitSelfNameBinding($node);
        }

        $this->emitMethodVariadicParameters($node);
        $this->emitBodyWithConstantScope($node);
    }

    /**
     * Wraps {@see emitMethodBody()} with a {@see ConstantScope} so the
     * emitters for {@see VectorNode}, {@see MapNode}, and {@see SetNode}
     * can hoist pure literals to per-fn `static` variables, and the
     * {@see CallEmitter} can hoist global-fn call-site lookups to per-fn
     * `static $__phel_call_N` slots when build mode is active.
     */
    private function emitBodyWithConstantScope(FnNode $node): void
    {
        $scope = new ConstantScope();
        $this->constantScanner->scan($node->getBody(), $scope, $this->shouldCacheCallSites());
        $this->outputEmitter->pushConstantScope($scope);
        $this->outputEmitter->enterFnFrame($this->uncapturedLocalNames($node));

        try {
            $this->emitConstantStatics($scope, $node);
            $this->emitMethodBody($node);
        } finally {
            $this->outputEmitter->exitFnFrame();
            $this->outputEmitter->popConstantScope();
        }
    }

    /**
     * Emitted names of the enclosing locals this fn left out of its captures.
     * Its parameters and self name are not among them, since they shadow
     * those locals inside the body.
     *
     * @return list<string>
     */
    private function uncapturedLocalNames(FnNode $node): array
    {
        $env = $node->getEnv();
        $kept = [];
        foreach ([...$node->getUses(), ...$node->getParams()] as $symbol) {
            $kept[$symbol->getName()] = true;
        }

        $name = $node->getName();
        if ($name instanceof Symbol) {
            $kept[$name->getName()] = true;
        }

        $names = [];
        foreach ($env->getLocals() as $local) {
            if (isset($kept[$local->getName()])) {
                continue;
            }

            $emitName = ($env->getShadowed($local) ?? $local)->getName();
            if (!isset($kept[$emitName])) {
                $names[] = $emitName;
            }
        }

        return $names;
    }

    /**
     * Read the flags straight from the registry to avoid a hard compile-time
     * dependency from the emitter onto `BuildFacade`.
     *
     * Caching call-site resolutions is only safe when redefinitions are not
     * expected, which is the contract of build mode.
     *
     * `*loading-dependencies*` is the one place that contract does not hold
     * while build mode is set. An `ns` form turns build mode on to load the
     * files its requires resolve to, so the required file can skip its
     * non-build side effects, but that is an ordinary runtime load: the
     * program goes on to run, and `with-redefs` is entitled to be seen. Pinning
     * there produced an artifact that ignored every later redefinition, and
     * wrote it to the ordinary cache for the next process to reuse (#3015).
     */
    private function shouldCacheCallSites(): bool
    {
        $registry = Registry::getInstance();

        if ($registry->getDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::LOADING_DEPENDENCIES,
        ) === true) {
            return false;
        }

        return $registry->getDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
        ) === true;
    }

    private function emitConstantStatics(ConstantScope $scope, FnNode $node): void
    {
        $parts = [];

        for ($i = 0, $n = $scope->count(); $i < $n; ++$i) {
            $parts[] = '$__phel_const_' . $i;
        }

        for ($i = 0, $n = $scope->callSlotCount(); $i < $n; ++$i) {
            $parts[] = '$__phel_call_' . $i;
        }

        if ($parts === []) {
            return;
        }

        $this->outputEmitter->emitLine(
            'static ' . implode(', ', $parts) . ';',
            $node->getStartSourceLocation(),
        );
    }

    /**
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    private function extractTypeTag(?PersistentMapInterface $meta): ?string
    {
        return TagResolver::fromMeta($meta);
    }

    /**
     * `^:by-ref` compiles the param to PHP `&$param` so mutations via
     * `php/aset`, `php/array_push`, etc. propagate back to the caller's
     * binding. Surfaces the `(php/array)` mutation pattern at the Phel
     * level without forcing buffer-return-rebind dances.
     *
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     */
    private function isByRef(?PersistentMapInterface $meta): bool
    {
        if (!$meta instanceof PersistentMapInterface) {
            return false;
        }

        return $meta->find(Keyword::create('by-ref')) === true;
    }

    /**
     * For named fns compiled as invokable classes, bind the fn's own name to
     * `$this` at the top of the method body so self-recursive references
     * resolve to the class instance (which is callable via __invoke).
     */
    private function emitSelfNameBinding(FnNode $node): void
    {
        $name = $node->getName();
        if (!$name instanceof Symbol) {
            return;
        }

        $varName = $this->outputEmitter->mungeEncode($name->getName());

        $this->outputEmitter->emitLine(
            '$' . $varName . ' = $this;',
            $node->getStartSourceLocation(),
        );
    }

    private function emitMethodBegin(string $methodName, FnNode $node): void
    {
        $this->outputEmitter->emitStr('public function ' . $this->outputEmitter->mungeEncode($methodName) . '(', $node->getStartSourceLocation());
    }

    private function emitMethodParameterList(FnNode $node): void
    {
        $this->emitParameters($node);
    }

    private function emitMethodParametersExtraction(FnNode $node, bool $readsStructFields): void
    {
        foreach ($node->getUses() as $use) {
            $varName = $this->munge($this->closureHelper->normalizeUse($use, $node->getEnv()));
            $propertyName = $readsStructFields ? $this->munge($use) : $varName;

            $this->outputEmitter->emitLine(
                '$' . $varName . ' = $this->' . $propertyName . ';',
                $node->getStartSourceLocation(),
            );
        }
    }

    private function emitMethodVariadicParameters(FnNode $node): void
    {
        if ($node->isVariadic()) {
            $p = $node->getParams()[count($node->getParams()) - 1];
            $varName = $this->munge($p);

            $this->outputEmitter->emitLine(
                '$' . $varName . ' = \Phel::vector($' . $varName . ');',
                $node->getStartSourceLocation(),
            );
        }
    }

    private function munge(Symbol $symbol): string
    {
        return $this->outputEmitter->mungeEncode($symbol->getName());
    }

    private function emitMethodBody(FnNode $node): void
    {
        if ($node->getRecurs()) {
            $this->outputEmitter->emitLine('while (true) {', $node->getStartSourceLocation());
            $this->outputEmitter->increaseIndentLevel();
        }

        $this->outputEmitter->emitNode($node->getBody());

        if ($node->getRecurs()) {
            $this->outputEmitter->emitLine('break;', $node->getStartSourceLocation());
            $this->outputEmitter->decreaseIndentLevel();
            $this->outputEmitter->emitStr('}', $node->getStartSourceLocation());
        }
    }

    private function emitMethodEnd(FnNode $node): void
    {
        $this->outputEmitter->decreaseIndentLevel();
        $this->outputEmitter->emitLine();
        $this->outputEmitter->emitLine('}', $node->getStartSourceLocation());
    }
}
