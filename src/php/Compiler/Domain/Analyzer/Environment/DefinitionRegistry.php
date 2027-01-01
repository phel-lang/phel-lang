<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\DuplicateDefinitionException;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Equalizer;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\BuildConstants;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;

use function array_all;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_pop;

/**
 * @phpstan-type CompileTimeMeta array{meta: PersistentMapInterface<mixed, mixed>, unit: int|null}
 * @phpstan-type DefinitionAnalysisSnapshot array{
 *     definitionLocations: array<string, array<string, SourceLocation>>,
 *     compileTimeMeta: array<string, array<string, CompileTimeMeta>>,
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
     * file under compile-only flows), with the compile unit it is from.
     *
     * @var array<string, array<string, CompileTimeMeta>>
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
     * `declare` reading back that value stays redefinable. The key is the
     * number of the compile.
     *
     * @var array<int, array<string, array<string, true>>>
     */
    private array $compileUnits = [];

    private int $compileUnitCount = 0;

    /** @var list<array<string, true>> the namespaces each open compile has used a definition of, innermost last */
    private array $uses = [];

    /** @var list<array<string, array<string, true>>> the types each open unit declares, by namespace */
    private array $types = [];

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
        $key = $name->getName();
        $unit = array_key_last($this->compileUnits);
        $other = $this->compileTimeMeta[$namespace][$key] ?? null;
        if ($unit !== null && $other !== null && $other['unit'] === $unit) {
            $meta = $this->withoutContradictions($meta, $other['meta']);
        }

        $this->compileTimeMeta[$namespace][$key] = ['meta' => $meta, 'unit' => $unit];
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
     * The metadata of the definition that ran wins: it belongs to the branch
     * that ran, and an `:inline` in it is a function, not a form. An analysis
     * pass runs nothing, so there the source can have newer parameter types.
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    public function getDefinition(string $namespace, Symbol $name, bool $isAnalysisMode = false): ?PersistentMapInterface
    {
        if (!$this->hasDefinition($namespace, $name)) {
            return null;
        }

        $key = $name->getName();
        $ran = Phel::getDefinitionMetaData($this->mungeEncodeNs($namespace), $key);
        $analyzed = $this->compileTimeMeta[$namespace][$key]['meta'] ?? null;
        if (!$ran instanceof PersistentMapInterface) {
            return $analyzed ?? Phel::map();
        }

        if (!$isAnalysisMode || !$analyzed instanceof PersistentMapInterface) {
            return $ran;
        }

        $paramTags = Keyword::create('param-tags');

        return $analyzed->contains($paramTags)
            ? $ran->put($paramTags, $analyzed->find($paramTags))
            : $ran->remove($paramTags);
    }

    public function enterCompileUnit(): void
    {
        $this->compileUnits[++$this->compileUnitCount] = [];
        $this->uses[] = [];
        $this->types[] = [];
    }

    /**
     * @return array{uses: list<string>, types: array<string, list<string>>} the namespaces whose definitions the unit has used, and the types it declares by namespace
     */
    public function leaveCompileUnit(): array
    {
        array_pop($this->compileUnits);

        return [
            'uses' => array_keys(array_pop($this->uses) ?? []),
            'types' => array_map(array_keys(...), array_pop($this->types) ?? []),
        ];
    }

    public function noteUse(string $namespace): void
    {
        $unit = array_key_last($this->uses);
        if ($unit !== null) {
            $this->uses[$unit][$namespace] = true;
        }
    }

    public function noteType(string $namespace, string $name): void
    {
        $unit = array_key_last($this->types);
        if ($unit !== null) {
            $this->types[$unit][$namespace][$name] = true;
        }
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

            $meta = $this->compileTimeMeta[$namespace][$name]['meta'] ?? null;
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

    /**
     * A name that one source defines twice, in both branches of a condition,
     * can become either function. While none ran, a call is checked only
     * against what both have in common.
     *
     * @param PersistentMapInterface<mixed, mixed> $meta
     * @param PersistentMapInterface<mixed, mixed> $other
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function withoutContradictions(PersistentMapInterface $meta, PersistentMapInterface $other): PersistentMapInterface
    {
        if (!$other->contains(Keyword::create('arglists'))) {
            return $meta;
        }

        $equalizer = new Equalizer();
        $arity = ['min-arity', 'max-arity', 'is-variadic'];
        foreach ([$arity, [Keyword::create('tag')], [Keyword::create('param-tags')]] as $facts) {
            if (array_all($facts, static fn(mixed $fact): bool => $equalizer->equals($meta->find($fact), $other->find($fact)))) {
                continue;
            }

            foreach ($facts as $fact) {
                $meta = $meta->remove($fact);
            }
        }

        return $meta;
    }

    private function initializeNamespace(string $namespace): void
    {
        if (!array_key_exists($namespace, $this->definitions)) {
            $this->definitions[$namespace] = [];
        }
    }

    private function shouldThrowOnDuplicateDefinition(string $namespace, Symbol $name, bool $isAnalysisMode): bool
    {
        // The prompts and `phel eval` set `*interactive-mode*`: to define a name
        // again is normal there (#2896).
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
}
