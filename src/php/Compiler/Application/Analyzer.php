<?php

declare(strict_types=1);

namespace Phel\Compiler\Application;

use Closure;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzeLiteral;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzePersistentList;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzePersistentMap;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzePersistentSet;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzePersistentVector;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzeSymbol;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Lang\UUID;
use Phel\Shared\Exceptions\ErrorCode;

use function array_key_last;
use function array_last;
use function array_pop;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;

/**
 * @internal
 */
final class Analyzer implements AnalyzerInterface
{
    private const int MAX_MACRO_EXPANSION_DEPTH = 1000;

    private int $macroExpansionDepth = 0;

    private ?TypeInterface $macroExpansionForm = null;

    private ?AnalyzeLiteral $literalAnalyzer = null;

    private ?AnalyzePersistentList $listAnalyzer = null;

    private ?AnalyzeSymbol $symbolAnalyzer = null;

    private ?AnalyzePersistentVector $vectorAnalyzer = null;

    private ?AnalyzePersistentSet $setAnalyzer = null;

    private ?AnalyzePersistentMap $mapAnalyzer = null;

    private int $optimizationLevel = 0;

    /** @var list<array{form: mixed, env: NodeEnvironmentInterface, compileForm: Closure(mixed): void}> */
    private array $topLevelForms = [];

    public function __construct(
        private readonly GlobalEnvironmentInterface $globalEnvironment,
        private readonly bool $assertsEnabled = true,
    ) {}

    public function setOptimizationLevel(int $level): void
    {
        // Special-form handlers read the level live via
        // $this->analyzer->getOptimizationLevel(), so no cached handler holds a
        // stale level. The list-analyzer reset is kept as a cheap defensive
        // guard in case a future handler ever captures the level at construction.
        $this->optimizationLevel = max(0, $level);
        $this->listAnalyzer = null;
    }

    public function getOptimizationLevel(): int
    {
        return $this->optimizationLevel;
    }

    public function resolve(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        return $this->globalEnvironment->resolve($name, $env);
    }

    public function getNamespace(): string
    {
        return $this->globalEnvironment->getNs();
    }

    public function setNamespace(string $ns): void
    {
        $this->globalEnvironment->setNs($ns);
    }

    public function rejectNamespace(): void
    {
        $this->globalEnvironment->rejectNamespace();
    }

    public function addUseAlias(string $ns, Symbol $alias, Symbol $nsSymbol): void
    {
        $this->globalEnvironment->addUseAlias($ns, $alias, $nsSymbol);
    }

    public function addRequireAlias(string $ns, Symbol $alias, Symbol $nsSymbol): void
    {
        $this->globalEnvironment->addRequireAlias($ns, $alias, $nsSymbol);
    }

    /**
     * @param list<Symbol> $referSymbols
     */
    public function addRefers(string $ns, array $referSymbols, Symbol $nsSymbol): void
    {
        foreach ($referSymbols as $referFnName) {
            $this->globalEnvironment->addRefer($ns, $referFnName, $nsSymbol);
        }
    }

    public function setCoreRestriction(string $ns, ?array $restriction): void
    {
        $this->globalEnvironment->setCoreRestriction($ns, $restriction);
    }

    public function getRefers(string $ns): array
    {
        return $this->globalEnvironment->getRefers($ns);
    }

    public function getUseAliases(string $ns): array
    {
        return $this->globalEnvironment->getUseAliases($ns);
    }

    public function addDefinition(string $ns, Symbol $symbol, bool $allowRedefinition = false): void
    {
        $this->globalEnvironment->addDefinition($ns, $symbol, $allowRedefinition);
    }

    public function enterCompileUnit(): void
    {
        $this->globalEnvironment->enterCompileUnit();
    }

    public function leaveCompileUnit(): array
    {
        return $this->globalEnvironment->leaveCompileUnit();
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    public function setCompileTimeMeta(string $ns, Symbol $symbol, PersistentMapInterface $meta): void
    {
        $this->globalEnvironment->setCompileTimeMeta($ns, $symbol, $meta);
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $ns, Symbol $symbol): ?PersistentMapInterface
    {
        return $this->globalEnvironment->getDefinition($ns, $symbol);
    }

    public function setDefFnNode(string $ns, Symbol $symbol, ?FnNodeInterface $node): void
    {
        $this->globalEnvironment->setDefFnNode($ns, $symbol, $node);
    }

    public function getDefFnNode(string $ns, Symbol $symbol): ?FnNodeInterface
    {
        return $this->globalEnvironment->getDefFnNode($ns, $symbol);
    }

    public function addInterface(string $ns, Symbol $name): void
    {
        $this->globalEnvironment->addInterface($ns, $name);
    }

    public function addPhpClass(string $ns, Symbol $name): void
    {
        $this->globalEnvironment->addPhpClass($ns, $name);
    }

    public function clearPhpClasses(string $ns): void
    {
        $this->globalEnvironment->clearPhpClasses($ns);
    }

    public function getPhpClasses(string $ns): array
    {
        return $this->globalEnvironment->getPhpClasses($ns);
    }

    /**
     * @param list<string> $methodNames
     */
    public function setInterfaceMethods(string $ns, Symbol $name, array $methodNames): void
    {
        $this->globalEnvironment->setInterfaceMethods($ns, $name, $methodNames);
    }

    /**
     * @return list<string>|null
     */
    public function getInterfaceMethods(string $ns, Symbol $name): ?array
    {
        return $this->globalEnvironment->getInterfaceMethods($ns, $name);
    }

    public function getInterfaces(string $ns): array
    {
        return $this->globalEnvironment->getInterfaces($ns);
    }

    public function hasDefinition(string $ns, Symbol $name): bool
    {
        return $this->globalEnvironment->hasDefinition($ns, $name);
    }

    public function getAvailableSymbols(): array
    {
        return $this->globalEnvironment->getAllDefinitions();
    }

    public function resolveRequireAlias(string $alias): ?string
    {
        return $this->globalEnvironment->resolveAlias($alias);
    }

    public function getPublicDefinitionNames(string $ns): array
    {
        return $this->globalEnvironment->getPublicDefinitionNames($ns);
    }

    /**
     * @throws AnalyzerException
     */
    public function analyzeMacro(
        mixed $x,
        NodeEnvironmentInterface $env,
    ): AbstractNode {
        if ($this->macroExpansionDepth >= self::MAX_MACRO_EXPANSION_DEPTH) {
            throw AnalyzerException::withLocation(
                'Maximum macro expansion depth of ' . self::MAX_MACRO_EXPANSION_DEPTH . ' exceeded',
                $this->macroExpansionForm ?? Symbol::create('macro'),
                errorCode: ErrorCode::MACRO_EXPANSION_ERROR,
            );
        }

        if ($this->macroExpansionDepth === 0) {
            $this->macroExpansionForm = $x instanceof TypeInterface ? $x : null;
        }

        ++$this->macroExpansionDepth;
        $this->globalEnvironment->addLevelToAllowPrivateAccess();
        try {
            return $this->analyze($x, $env);
        } finally {
            $this->globalEnvironment->removeLevelToAllowPrivateAccess();
            if (--$this->macroExpansionDepth === 0) {
                $this->macroExpansionForm = null;
            }
        }
    }

    /**
     * @throws AnalyzerException
     */
    public function analyzeTopLevel(mixed $x, NodeEnvironmentInterface $env, Closure $compileForm): AbstractNode
    {
        $this->topLevelForms[] = ['form' => $x, 'env' => $env, 'compileForm' => $compileForm];
        try {
            return $this->analyze($x, $env);
        } finally {
            array_pop($this->topLevelForms);
        }
    }

    public function topLevelFormCompiler(mixed $form, NodeEnvironmentInterface $env): ?Closure
    {
        $current = array_last($this->topLevelForms);

        return $current !== null && $current['form'] === $form && $current['env'] === $env
            ? $current['compileForm']
            : null;
    }

    public function expandedTopLevelForm(mixed $form, mixed $expansion): void
    {
        $last = array_key_last($this->topLevelForms);
        if ($last !== null && $this->topLevelForms[$last]['form'] === $form) {
            $this->topLevelForms[$last]['form'] = $expansion;
        }
    }

    public function outsideMacroExpansion(Closure $fn): mixed
    {
        $depth = $this->macroExpansionDepth;
        if ($depth === 0) {
            return $fn();
        }

        $form = $this->macroExpansionForm;
        $this->macroExpansionDepth = 0;
        $this->macroExpansionForm = null;
        for ($i = 0; $i < $depth; ++$i) {
            $this->globalEnvironment->removeLevelToAllowPrivateAccess();
        }

        try {
            return $fn();
        } finally {
            for ($i = 0; $i < $depth; ++$i) {
                $this->globalEnvironment->addLevelToAllowPrivateAccess();
            }

            $this->macroExpansionDepth = $depth;
            $this->macroExpansionForm = $form;
        }
    }

    public function analyze(
        mixed $x,
        NodeEnvironmentInterface $env,
    ): AbstractNode {
        if ($this->isLiteral($x)) {
            $this->literalAnalyzer ??= new AnalyzeLiteral();
            return $this->literalAnalyzer->analyze($x, $env);
        }

        if ($x instanceof Symbol) {
            $this->symbolAnalyzer ??= new AnalyzeSymbol($this);
            return $this->symbolAnalyzer->analyze($x, $env);
        }

        if ($x instanceof PersistentListInterface) {
            $this->listAnalyzer ??= new AnalyzePersistentList($this, $this->assertsEnabled);
            return $this->listAnalyzer->analyze($x, $env);
        }

        if ($x instanceof PersistentVectorInterface) {
            $this->vectorAnalyzer ??= new AnalyzePersistentVector($this);
            return $this->vectorAnalyzer->analyze($x, $env);
        }

        if ($x instanceof PersistentHashSetInterface) {
            $this->setAnalyzer ??= new AnalyzePersistentSet($this);
            return $this->setAnalyzer->analyze($x, $env);
        }

        if ($x instanceof PersistentMapInterface) {
            $this->mapAnalyzer ??= new AnalyzePersistentMap($this);
            return $this->mapAnalyzer->analyze($x, $env);
        }

        // Tagged literals may read as arbitrary PHP objects (e.g. `#inst`
        // yields `DateTimeImmutable`). Any object that is not one of the
        // persistent types above is treated as an opaque literal value.
        if (is_object($x) && !$x instanceof TypeInterface) {
            $this->literalAnalyzer ??= new AnalyzeLiteral();
            return $this->literalAnalyzer->analyze($x, $env);
        }

        throw new AnalyzerException('Unhandled type: ' . var_export($x, true));
    }

    private function isLiteral(mixed $x): bool
    {
        return is_string($x)
            || is_float($x)
            || is_int($x)
            || is_bool($x)
            || $x === null
            || $x instanceof Keyword
            || $x instanceof Ratio
            || $x instanceof BigInt
            || $x instanceof BigDecimal
            || $x instanceof UUID
            || is_array($x);
    }
}
