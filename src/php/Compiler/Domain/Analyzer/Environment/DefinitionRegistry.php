<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\DuplicateDefinitionException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\BuildConstants;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;

use function array_key_exists;
use function array_key_last;
use function array_pop;

/**
 * @phpstan-type DefinitionAnalysisSnapshot array{
 *     definitionLocations: array<string, array<string, SourceLocation>>,
 *     compileTimeMeta: array<string, array<string, PersistentMapInterface<mixed, mixed>>>,
 *     defFnNodes: array<string, array<string, FnNodeInterface>>,
 *     analysisOnlyDefinitions: array<string, array<string, int>>,
 * }
 *
 * @internal
 */
final class DefinitionRegistry
{
    /** @var array<string, array<string, bool>> */
    private array $definitions = [];

    /**
     * Where each definition was first seen, so a redefinition can name the
     * site it collides with. Kept beside `definitions` rather than inside it:
     * a symbol reaching `def` without a location still has to register.
     *
     * @var array<string, array<string, SourceLocation>>
     */
    private array $definitionLocations = [];

    /**
     * Compile-time metadata stash for definitions analyzed in the
     * current session. Lets `getDefinition` return a richer map than
     * the runtime registry can offer for forms that have not yet been
     * evaluated (e.g. a `defn` followed by a call to it in the same
     * file under compile-only flows).
     *
     * @var array<string, array<string, PersistentMapInterface<mixed, mixed>>>
     */
    private array $compileTimeMeta = [];

    /**
     * The analysed functions a later call can inline, keyed by
     * `(namespace, name)`: single-arity (`FnNode`) and multi-arity
     * (`MultiFnNode`) alike. The call inliner reads the body from here
     * without analysing the source form again. `InlinableFunctions` keeps
     * nothing else: a tree is large, and this lives as long as the process.
     *
     * @var array<string, array<string, FnNodeInterface>>
     */
    private array $defFnNodes = [];

    /**
     * Names each open compile defined that had no runtime value yet, innermost
     * last: a `ns` form compiles the files it requires while its own compile
     * is still open. A name an earlier load already set is left out, so a
     * `declare` reading back that value stays redefinable.
     *
     * @var array<int, array<string, array<string, true>>>
     */
    private array $compileUnits = [];

    /**
     * Names an analysis pass defined that had no definition before it, with
     * the pass. The pass never evaluates them, so the next pass over the same
     * namespace drops the macros among them that nothing evaluated since: a
     * long-lived process (LSP, api-daemon) would otherwise keep expanding a
     * `defmacro` the source no longer has. Another namespace still sees them
     * until then, and other names stay, because a file pulled in by `load`
     * and linted on its own resolves the `defn`s of the file that loads it.
     *
     * @var array<string, array<string, int>>
     */
    private array $analysisOnlyDefinitions = [];

    public function addDefinition(string $namespace, Symbol $name, bool $allowRedefinition, bool $isAnalysisMode, int $analysisPass): void
    {
        $this->initializeNamespace($namespace);

        if ($this->shouldThrowOnDuplicateDefinition($namespace, $name, $isAnalysisMode)) {
            if ($allowRedefinition) {
                // `defonce` semantics: keep the existing binding,
                // do not overwrite, do not raise.
                return;
            }

            throw DuplicateDefinitionException::forSymbol(
                $namespace,
                $name,
                $this->definitionLocations[$namespace][$name->getName()] ?? null,
            );
        }

        if ($isAnalysisMode && !isset($this->definitions[$namespace][$name->getName()])) {
            $this->analysisOnlyDefinitions[$namespace][$name->getName()] = $analysisPass;
        }

        $this->definitions[$namespace][$name->getName()] = true;

        $innermost = array_key_last($this->compileUnits);
        if ($innermost !== null && !Phel::hasDefinition($namespace, $name->getName())) {
            $this->compileUnits[$innermost][$namespace][$name->getName()] = true;
        }

        $startLocation = $name->getStartLocation();
        if ($startLocation instanceof SourceLocation) {
            $this->definitionLocations[$namespace][$name->getName()] = $startLocation;
        }
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    public function setCompileTimeMeta(string $namespace, Symbol $name, PersistentMapInterface $meta): void
    {
        $this->compileTimeMeta[$namespace][$name->getName()] = $meta;
    }

    public function setDefFnNode(string $namespace, Symbol $name, ?FnNodeInterface $node): void
    {
        if ($node instanceof FnNodeInterface) {
            $this->defFnNodes[$namespace][$name->getName()] = $node;

            return;
        }

        unset($this->defFnNodes[$namespace][$name->getName()]);
    }

    public function getDefFnNode(string $namespace, Symbol $name): ?FnNodeInterface
    {
        return $this->defFnNodes[$namespace][$name->getName()] ?? null;
    }

    /**
     * Registers the top-level definitions of a compiled-code cache file once
     * it has run. A name already registered is left alone, so loading the
     * file again raises no duplicate-definition error.
     *
     * @param array<string, list<string>> $namesByNamespace
     */
    public function addCompiledDefinitions(array $namesByNamespace): void
    {
        foreach ($namesByNamespace as $namespace => $names) {
            foreach ($names as $name) {
                $this->definitions[$namespace][$name] ??= true;
            }
        }
    }

    public function hasDefinition(string $namespace, Symbol $name): bool
    {
        return (
            isset($this->definitions[$namespace][$name->getName()])
            || Phel::isDefined(
                $this->mungeEncodeNs($namespace),
                $name->getName(),
            )
        );
    }

    /**
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $namespace, Symbol $name): ?PersistentMapInterface
    {
        if (!$this->hasDefinition($namespace, $name)) {
            return null;
        }

        $key = $name->getName();
        $registryMeta = Phel::getDefinitionMetaData($this->mungeEncodeNs($namespace), $key);
        $compileMeta = $this->compileTimeMeta[$namespace][$key] ?? null;

        if ($registryMeta instanceof PersistentMapInterface) {
            // Runtime meta wins because forms like `:inline` carry an
            // evaluated callable that the analyzer-time map only has
            // as a source-form `(fn ...)` list. The compile-time-only
            // `:param-tags` channel is folded back in so the static
            // type checker has its inputs even after the def has been
            // evaluated into the registry.
            if ($compileMeta instanceof PersistentMapInterface) {
                return $this->mergeCompileTimeChannels($registryMeta, $compileMeta);
            }

            return $registryMeta;
        }

        if ($compileMeta instanceof PersistentMapInterface) {
            return $compileMeta;
        }

        return Phel::map();
    }

    public function enterCompileUnit(): void
    {
        $this->compileUnits[] = [];
    }

    public function leaveCompileUnit(): void
    {
        array_pop($this->compileUnits);
    }

    /**
     * Names another namespace makes available to a qualified reference: its
     * definitions, minus the private ones.
     *
     * @return list<string>
     */
    public function getPublicDefinitionNames(string $namespace): array
    {
        $names = [
            ...array_keys($this->definitions[$namespace] ?? []),
            ...array_keys(Phel::getDefinitionInNamespace($this->mungeEncodeNs($namespace))),
        ];

        $public = [];
        foreach ($names as $name) {
            $meta = $this->getDefinition($namespace, Symbol::create((string) $name));
            if ($meta instanceof PersistentMapInterface && $meta[Keyword::create('private')] === true) {
                continue;
            }

            $public[(string) $name] = true;
        }

        return array_keys($public);
    }

    public function forgetMacrosOfEarlierPasses(string $namespace, int $analysisPass): void
    {
        foreach ($this->analysisOnlyDefinitions[$namespace] ?? [] as $name => $pass) {
            if ($pass === $analysisPass) {
                continue;
            }

            unset($this->analysisOnlyDefinitions[$namespace][$name]);

            $meta = $this->compileTimeMeta[$namespace][$name] ?? null;
            $isMacro = $meta instanceof PersistentMapInterface && $meta->find(Keyword::create('macro')) === true;
            if (!$isMacro || Phel::hasDefinition($this->mungeEncodeNs($namespace), $name)) {
                continue;
            }

            unset(
                $this->definitions[$namespace][$name],
                $this->definitionLocations[$namespace][$name],
                $this->compileTimeMeta[$namespace][$name],
                $this->defFnNodes[$namespace][$name],
            );
        }
    }

    public function forget(string $namespace): void
    {
        unset(
            $this->definitions[$namespace],
            $this->definitionLocations[$namespace],
            $this->compileTimeMeta[$namespace],
            $this->defFnNodes[$namespace],
            $this->analysisOnlyDefinitions[$namespace],
        );
    }

    /**
     * @return array<string, bool>
     */
    public function definitionsIn(string $namespace): array
    {
        return $this->definitions[$namespace] ?? [];
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public function snapshot(): array
    {
        return $this->definitions;
    }

    /**
     * @param array<string, array<string, bool>> $definitions
     */
    public function restore(array $definitions): void
    {
        $this->definitions = $definitions;
    }

    /**
     * @return DefinitionAnalysisSnapshot
     */
    public function snapshotForAnalysis(): array
    {
        return [
            'definitionLocations' => $this->definitionLocations,
            'compileTimeMeta' => $this->compileTimeMeta,
            'defFnNodes' => $this->defFnNodes,
            'analysisOnlyDefinitions' => $this->analysisOnlyDefinitions,
        ];
    }

    /**
     * @param DefinitionAnalysisSnapshot $snapshot
     */
    public function restoreAnalysisSnapshot(array $snapshot): void
    {
        $this->definitionLocations = $snapshot['definitionLocations'];
        $this->compileTimeMeta = $snapshot['compileTimeMeta'];
        $this->defFnNodes = $snapshot['defFnNodes'];
        $this->analysisOnlyDefinitions = $snapshot['analysisOnlyDefinitions'];
    }

    private function initializeNamespace(string $namespace): void
    {
        if (!array_key_exists($namespace, $this->definitions)) {
            $this->definitions[$namespace] = [];
        }
    }

    private function shouldThrowOnDuplicateDefinition(string $namespace, Symbol $name, bool $isAnalysisMode): bool
    {
        // The gate used to be `*repl-mode*`, which only `phel repl` sets, so
        // `phel eval` and the nREPL server raised on a re-definition the same
        // prompt accepts (#2896). `*interactive-mode*` is what all three set.
        if ($isAnalysisMode
            || Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE)
            || $namespace === CompilerConstants::PHEL_CORE_NAMESPACE
        ) {
            return false;
        }

        $symbolName = $name->getName();

        if (!isset($this->definitions[$namespace][$symbolName])) {
            return false;
        }

        if (Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, BuildConstants::BUILD_MODE)) {
            $innermost = array_key_last($this->compileUnits);
            if ($innermost === null || !isset($this->compileUnits[$innermost][$namespace][$symbolName])) {
                return false;
            }
        }

        return Phel::hasDefinition($namespace, $symbolName);
    }

    private function mungeEncodeNs(string $ns): string
    {
        return str_replace(['\\', '-'], ['.', '_'], $ns);
    }

    /**
     * Folds the compile-time-only `:param-tags` static-checker channel
     * into the registry meta read at call sites, leaving every other
     * key on the registry side untouched.
     *
     * @param PersistentMapInterface<mixed, mixed> $registryMeta
     * @param PersistentMapInterface<mixed, mixed> $compileMeta
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function mergeCompileTimeChannels(
        PersistentMapInterface $registryMeta,
        PersistentMapInterface $compileMeta,
    ): PersistentMapInterface {
        $key = Keyword::create('param-tags');
        $value = $compileMeta->find($key);
        if ($value !== null) {
            return $registryMeta->put($key, $value);
        }

        return $registryMeta;
    }
}
