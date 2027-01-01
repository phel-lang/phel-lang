<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

use Closure;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Facade\CompilerFacadeInterface;

/**
 * @phpstan-import-type CoreRestriction from CompilerFacadeInterface
 *
 * @internal
 */
interface AnalyzerInterface
{
    /**
     * @throws AnalyzerException
     */
    public function analyze(mixed $x, NodeEnvironmentInterface $env): AbstractNode;

    public function analyzeMacro(mixed $x, NodeEnvironmentInterface $env): AbstractNode;

    /**
     * Analyzes a top-level form, as Clojure does: each form of a `do` it is
     * or macroexpands to, but the last, goes to `$compileForm`, which compiles
     * and evaluates it before the next is analyzed. So `(do (defmacro m [] 1)
     * (m))` works. The node of the last form is returned.
     *
     * @param Closure(mixed): void $compileForm
     */
    public function analyzeTopLevel(mixed $x, NodeEnvironmentInterface $env, Closure $compileForm): AbstractNode;

    /**
     * The `$compileForm` of {@see analyzeTopLevel()} when `$form` is that
     * top-level form, or what it macroexpanded to, otherwise null. A `do`
     * nested in an `if` or a `let` is not top-level.
     *
     * @return (Closure(mixed): void)|null
     */
    public function topLevelFormCompiler(mixed $form, NodeEnvironmentInterface $env): ?Closure;

    /**
     * Records that `$form` macroexpanded to `$expansion`, which is the
     * top-level form from now on when `$form` was.
     */
    public function expandedTopLevelForm(mixed $form, mixed $expansion): void;

    /**
     * Runs `$fn` as code outside any macro expansion: a top-level form that a
     * macro expanded is evaluated this way, so what it compiles at run time
     * gets no private access from the expansion.
     *
     * @template T
     *
     * @param Closure(): T $fn
     *
     * @return T
     */
    public function outsideMacroExpansion(Closure $fn): mixed;

    public function resolve(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode;

    public function getNamespace(): string;

    public function setNamespace(string $ns): void;

    public function rejectNamespace(): void;

    public function addUseAlias(string $ns, Symbol $alias, Symbol $nsSymbol): void;

    public function addRequireAlias(string $ns, Symbol $alias, Symbol $nsSymbol): void;

    /**
     * @param list<Symbol> $referSymbols
     */
    public function addRefers(string $ns, array $referSymbols, Symbol $nsSymbol): void;

    /**
     * Applies or, with null, lifts the `(:refer-clojure ...)` filter of `$ns`.
     *
     * @param CoreRestriction|null $restriction
     */
    public function setCoreRestriction(string $ns, ?array $restriction): void;

    /**
     * The refer table of `$ns`, keyed by the referred name.
     *
     * @return array<string, Symbol>
     */
    public function getRefers(string $ns): array;

    /**
     * The `:use` table of `$ns`, keyed by the imported short name.
     *
     * @return array<string, Symbol>
     */
    public function getUseAliases(string $ns): array;

    public function addDefinition(string $ns, Symbol $symbol, bool $allowRedefinition = false): void;

    public function enterCompileUnit(): void;

    /**
     * @return array{uses: list<string>, types: array<string, list<string>>} the namespaces whose definitions the unit has used, and the types it declares by namespace
     */
    public function leaveCompileUnit(): array;

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    public function setCompileTimeMeta(string $ns, Symbol $symbol, PersistentMapInterface $meta): void;

    /**
     * The metadata of a definition, null when there is none of that name.
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $ns, Symbol $symbol): ?PersistentMapInterface;

    /**
     * @param FnNodeInterface|null $node null when no call can inline the definition
     */
    public function setDefFnNode(string $ns, Symbol $symbol, ?FnNodeInterface $node): void;

    public function getDefFnNode(string $ns, Symbol $symbol): ?FnNodeInterface;

    public function setOptimizationLevel(int $level): void;

    public function getOptimizationLevel(): int;

    public function addInterface(string $ns, Symbol $name): void;

    public function addPhpClass(string $ns, Symbol $name): void;

    public function clearPhpClasses(string $ns): void;

    /**
     * @return list<Symbol>
     */
    public function getPhpClasses(string $ns): array;

    /**
     * Record the method names declared by a `definterface`, so an inline
     * implementation can be validated without the generated PHP interface
     * having been evaluated (compile-only flows never evaluate).
     *
     * @param list<string> $methodNames
     */
    public function setInterfaceMethods(string $ns, Symbol $name, array $methodNames): void;

    /**
     * @return list<string>|null null when the interface was never analyzed here
     */
    public function getInterfaceMethods(string $ns, Symbol $name): ?array;

    /**
     * The interfaces and enums `$ns` declares, by name.
     *
     * @return array<string, Symbol>
     */
    public function getInterfaces(string $ns): array;

    public function hasDefinition(string $ns, Symbol $name): bool;

    /**
     * Returns all available symbol names that can be resolved in the current namespace.
     *
     * @return array<string> List of available symbol names
     */
    public function getAvailableSymbols(): array;

    /**
     * The namespace a `:require ... :as` alias of the current namespace names.
     */
    public function resolveRequireAlias(string $alias): ?string;

    /**
     * @return list<string>
     */
    public function getPublicDefinitionNames(string $ns): array;
}
