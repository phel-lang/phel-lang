<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter\Cache\ConstantScope;
use Phel\Compiler\Domain\Emitter\OutputEmitter\DeferredDefinitionRegistrations;
use Phel\Compiler\Domain\Emitter\OutputEmitter\LiteralEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterFactory;
use Phel\Compiler\Domain\Emitter\OutputEmitter\OutputEmitterOptions;
use Phel\Compiler\Domain\Emitter\OutputEmitter\SourceMap\SourceMapState;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\MungeInterface;
use Phel\Shared\Printer\PrinterInterface;

use function array_pop;
use function count;
use function in_array;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @internal
 */
final class OutputEmitter implements OutputEmitterInterface
{
    private int $indentLevel = 0;

    private int $classScopeDepth = 0;

    // Tracks line-start for indentation independently of SourceMapState, so the
    // per-`emitStr` generated-column bookkeeping can be skipped when source maps
    // are off (the common REPL / `compile --emit-only` path).
    private bool $atLineStart = true;

    /**
     * The PHP namespace that this file has declared, null before it does. Only
     * the first `ns` or `in-ns` declares one: it has to be the first statement.
     */
    private ?string $phpNamespace = null;

    /** @var array<int, string> */
    private array $indentCache = [];

    /** @var list<ConstantScope> */
    private array $constantScopes = [];

    /** @var list<array<string, int>> */
    private array $uncapturedLocalsPerFrame = [];

    private readonly DeferredDefinitionRegistrations $deferredDefinitions;

    public function __construct(
        private readonly bool $enableSourceMaps,
        private readonly NodeEmitterFactory $nodeEmitterFactory,
        private readonly MungeInterface $munge,
        private readonly PrinterInterface $printer,
        private readonly SourceMapState $sourceMapState,
        private readonly OutputEmitterOptions $options,
    ) {
        $this->deferredDefinitions = new DeferredDefinitionRegistrations();
    }

    /**
     * Pushes a new constant-cache scope onto the stack.
     *
     * Scopes nest (fn bodies, let bindings, etc.); the innermost one is
     * consulted by {@see currentConstantScope()} to decide which constants
     * get a cached slot. Must be paired with a matching {@see popConstantScope()}.
     */
    public function pushConstantScope(ConstantScope $scope): void
    {
        $this->constantScopes[] = $scope;
    }

    public function popConstantScope(): void
    {
        array_pop($this->constantScopes);
    }

    public function currentConstantScope(): ?ConstantScope
    {
        return array_last($this->constantScopes);
    }

    /**
     * Enters a fn body. `$names` are the emitted names of enclosing locals
     * the fn does not capture: they are absent from its PHP frame, so a wrap
     * inside the body must not `use` them. Pair with {@see exitFnFrame()}.
     *
     * @param list<string> $names
     */
    public function enterFnFrame(array $names): void
    {
        $this->uncapturedLocalsPerFrame[] = array_flip($names);
    }

    public function exitFnFrame(): void
    {
        array_pop($this->uncapturedLocalsPerFrame);
    }

    /**
     * Marks the emitted names of `let` bindings that were dropped as unused:
     * no PHP variable holds them, so a wrap inside the `let` must not `use`
     * them. Pair with {@see exitElidedLocals()}.
     *
     * @param list<string> $names
     */
    public function enterElidedLocals(array $names): void
    {
        $this->uncapturedLocalsPerFrame[] = (array_last($this->uncapturedLocalsPerFrame) ?? []) + array_flip($names);
    }

    public function exitElidedLocals(): void
    {
        array_pop($this->uncapturedLocalsPerFrame);
    }

    /**
     * Opens a constant-cache wrap for `$node` and returns `true` when a
     * slot was reserved for it. Callers must pair a `true` return with a
     * matching {@see emitConstantSlotSuffix()} call after the inner
     * expression has been emitted; a `false` return is a no-op.
     */
    public function emitConstantSlotPrefix(AbstractNode $node, ?SourceLocation $loc = null): bool
    {
        $slot = $this->currentConstantScope()?->lookup($node);
        if ($slot === null) {
            return false;
        }

        $this->emitStr('($__phel_const_' . $slot . ' ??= ', $loc);
        return true;
    }

    public function emitConstantSlotSuffix(?SourceLocation $loc = null): void
    {
        $this->emitStr(')', $loc);
    }

    public function callSlotFor(AbstractNode $node): ?int
    {
        return $this->currentConstantScope()?->lookupCallSlot($node);
    }

    public function getOptions(): OutputEmitterOptions
    {
        return $this->options;
    }

    public function getDeferredDefinitions(): DeferredDefinitionRegistrations
    {
        return $this->deferredDefinitions;
    }

    public function resetIndentLevel(): void
    {
        $this->indentLevel = 0;
        $this->atLineStart = true;
    }

    public function resetPhpNamespaceDeclaration(): void
    {
        $this->phpNamespace = null;
    }

    /**
     * Emits the file's PHP `namespace` declaration, at most once.
     *
     * Both `ns` and `in-ns` need it: FILE and CACHE mode emit struct, interface,
     * enum and exception classes inline, relying on the file being namespaced.
     * Without it a class is declared globally while call sites reference the
     * qualified name.
     *
     * Only the first caller wins. A file may open with `ns` and later switch the
     * analyzer namespace with `in-ns`; a second `namespace` statement there would
     * be a PHP fatal, since it must be the very first statement in the file.
     */
    public function declarePhpNamespaceOnce(string $namespace, ?SourceLocation $sl = null): void
    {
        if ($this->phpNamespace !== null) {
            return;
        }

        if (!$this->options->isFileEmitMode() && !$this->options->isCacheEmitMode()) {
            return;
        }

        $phpNamespace = $this->mungeEncodePhpNs($namespace);
        $this->phpNamespace = $phpNamespace;

        $this->emitStr('namespace ', $sl);
        $this->emitStr($phpNamespace, $sl);
        $this->emitLine(';', $sl);
    }

    public function isInsideOtherPhpNamespace(string $namespace): bool
    {
        return $this->phpNamespace !== null && $this->phpNamespace !== $this->mungeEncodePhpNs($namespace);
    }

    public function resetSourceMapState(): void
    {
        $this->sourceMapState->reset();
    }

    public function getSourceMapState(): SourceMapState
    {
        return $this->sourceMapState;
    }

    public function emitNode(AbstractNode $node): void
    {
        $nodeEmitter = $this->nodeEmitterFactory->createNodeEmitter($this, $node::class);
        $nodeEmitter->emit($node);
    }

    public function captureNodeAsExpression(AbstractNode $node): string
    {
        ob_start();
        try {
            $this->emitNode($node);
        } finally {
            $buf = (string) ob_get_clean();
        }

        // The node's baked-in env may be RETURN (so it emits `return …;`), but
        // the caller splices the chunk into a surrounding expression position
        // (ternary arm, `if (…)` test, native-op fragment), where a `return`
        // prefix or trailing `;` would be invalid PHP. Strip both so the
        // chunk renders as a bare expression. `emitContextPrefix` only ever
        // emits the literal `return ` (single trailing space), so a
        // `str_starts_with` + `substr` is byte-equivalent to the previous
        // `/^return\s+/` regex while avoiding a per-call regex compile.
        if (str_starts_with($buf, 'return ')) {
            $buf = substr($buf, 7);
        }

        $buf = rtrim($buf);
        if ($buf !== '' && str_ends_with($buf, ';')) {
            return substr($buf, 0, -1);
        }

        return $buf;
    }

    public function emitLine(string $str = '', ?SourceLocation $sl = null): void
    {
        if ($str !== '') {
            $this->emitStr($str, $sl);
        }

        if ($this->enableSourceMaps) {
            $this->sourceMapState->incGeneratedLines();
            $this->sourceMapState->setGeneratedColumns(0);
        }

        $this->atLineStart = true;
        echo PHP_EOL;
    }

    public function emitStr(string $str, ?SourceLocation $sl = null): void
    {
        if ($this->atLineStart) {
            $indent = $this->indentLevel * 2;
            if ($this->enableSourceMaps) {
                $this->sourceMapState->incGeneratedColumns($indent);
            }

            echo $this->indentCache[$this->indentLevel] ??= str_repeat(' ', $indent);
            $this->atLineStart = false;
        }

        if (!$this->enableSourceMaps) {
            echo $str;
            return;
        }

        if ($sl instanceof SourceLocation) {
            $this->sourceMapState->addMapping([
                'source' => $sl->getFile(),
                'original' => [
                    'line' => $sl->getLine() - 1,
                    'column' => $sl->getColumn(),
                ],
                'generated' => [
                    'line' => $this->sourceMapState->getGeneratedLines(),
                    'column' => $this->sourceMapState->getGeneratedColumns(),
                ],
            ]);
        }

        $this->sourceMapState->incGeneratedColumns(strlen($str));

        echo $str;
    }

    /**
     * @param list<AbstractNode> $nodes
     */
    public function emitArgList(array $nodes, ?SourceLocation $sepLoc, string $sep = ', '): void
    {
        $nodesCount = count($nodes);
        foreach ($nodes as $i => $arg) {
            $this->emitNode($arg);

            if ($i < $nodesCount - 1) {
                $this->emitStr($sep, $sepLoc);
            }
        }
    }

    public function emitContextPrefix(NodeEnvironmentInterface $env, ?SourceLocation $sl = null): void
    {
        if ($env->isContext(NodeEnvironment::CONTEXT_RETURN)) {
            $this->emitStr('return ', $sl);
        }
    }

    public function emitContextSuffix(NodeEnvironmentInterface $env, ?SourceLocation $sl = null): void
    {
        if (!$env->isContext(NodeEnvironment::CONTEXT_EXPRESSION)) {
            $this->emitStr(';', $sl);
        }
    }

    /**
     * @param list<string> $byRefLocalNames local names to capture by reference
     */
    public function emitFnWrapPrefix(NodeEnvironmentInterface $env, ?SourceLocation $sl = null, array $byRefLocalNames = []): void
    {
        $this->emitStr('(function()', $sl);
        $this->emitUseClauseForWrap($env, $sl, $byRefLocalNames);
        $this->emitLine(' {', $sl);
        $this->increaseIndentLevel();
    }

    public function emitPhpVariable(
        Symbol $symbol,
        ?SourceLocation $loc = null,
        bool $asReference = false,
        bool $isVariadic = false,
    ): void {
        $loc ??= $symbol->getStartLocation();

        $refPrefix = $asReference ? '&' : '';
        $variadicPrefix = $isVariadic ? '...' : '';
        $this->emitStr($variadicPrefix . $refPrefix . '$' . $this->mungeEncode($symbol->getName()), $loc);
    }

    public function mungeEncode(string $str): string
    {
        return $this->munge->encode($str);
    }

    public function mungeEncodePhpNs(string $str): string
    {
        return $this->munge->encodePhpNs($str);
    }

    public function mungeEncodeRegistryKey(string $str): string
    {
        return $this->munge->encodeRegistryKey($str);
    }

    public function emitFnWrapSuffix(?SourceLocation $sl = null): void
    {
        $this->decreaseIndentLevel();
        $this->emitLine();
        $this->emitStr('})()', $sl);
    }

    public function emitLiteral(mixed $value): void
    {
        new LiteralEmitter($this, $this->printer)->emitLiteral($value);
    }

    public function increaseIndentLevel(): void
    {
        ++$this->indentLevel;
    }

    public function decreaseIndentLevel(): void
    {
        --$this->indentLevel;
    }

    public function enterClassScope(): void
    {
        ++$this->classScopeDepth;
    }

    public function exitClassScope(): void
    {
        --$this->classScopeDepth;
    }

    public function isInsideClassScope(): bool
    {
        return $this->classScopeDepth > 0;
    }

    /**
     * @param list<string> $byRefLocalNames local names to capture by reference
     */
    private function emitUseClauseForWrap(NodeEnvironmentInterface $env, ?SourceLocation $sl, array $byRefLocalNames = []): void
    {
        $uncaptured = array_last($this->uncapturedLocalsPerFrame) ?? [];
        $locals = [];
        foreach ($env->getLocals() as $local) {
            $emitName = ($env->getShadowed($local) ?? $local)->getName();
            if (!isset($uncaptured[$emitName])) {
                $locals[] = $local;
            }
        }

        $scope = $this->currentConstantScope();
        $constantSlots = $scope?->count() ?? 0;
        $callSlots = $scope?->callSlotCount() ?? 0;

        if ($locals === [] && $constantSlots === 0 && $callSlots === 0) {
            return;
        }

        $this->emitStr(' use(', $sl);

        $first = true;
        foreach ($locals as $local) {
            $first = $this->emitUseSeparator($first, $sl);
            $shadowed = $env->getShadowed($local);
            $emitSymbol = $shadowed instanceof Symbol ? $shadowed : $local;
            $byReference = in_array($emitSymbol->getName(), $byRefLocalNames, true);
            $this->emitPhpVariable($emitSymbol, $sl, $byReference);
        }

        for ($i = 0; $i < $constantSlots; ++$i) {
            $first = $this->emitUseSeparator($first, $sl);
            $this->emitStr('&$__phel_const_' . $i, $sl);
        }

        for ($i = 0; $i < $callSlots; ++$i) {
            $first = $this->emitUseSeparator($first, $sl);
            $this->emitStr('&$__phel_call_' . $i, $sl);
        }

        $this->emitStr(')', $sl);
    }

    private function emitUseSeparator(bool $first, ?SourceLocation $sl): bool
    {
        if (!$first) {
            $this->emitStr(',', $sl);
        }

        return false;
    }
}
