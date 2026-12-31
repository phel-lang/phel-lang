<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\DefNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Analyzer\BundledNamespace;
use Phel\Compiler\Domain\Analyzer\Environment\ClassShadowWarner;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\ReferShadowWarner;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Munge;

use function array_all;
use function array_map;
use function array_pop;
use function assert;
use function count;
use function is_object;
use function is_scalar;
use function is_string;
use function max;
use function sprintf;

/**
 * (def name value).
 *
 * Defines a global variable in the current namespace.
 *
 * @internal
 */
final readonly class DefSymbol implements SpecialFormAnalyzerInterface
{
    /** @var array<int, true> */
    private const array POSSIBLE_TUPLE_SIZES = [2 => true, 3 => true, 4 => true];

    /** Number of implicit parameters (`&form` and `&env`) injected into macro fns. */
    private const int MACRO_IMPLICIT_PARAMS = 2;

    /**
     * `defonce`: `false` for the plain `def` special form (always
     * overwrite the existing binding), `true` for `defonce*` (only
     * initialise when the binding is absent — used by REPL workflows to
     * keep stateful objects alive across file reloads).
     */
    public function __construct(
        private AnalyzerInterface $analyzer,
        private bool $defonce = false,
    ) {}

    /**
     * @param PersistentListInterface<mixed> $list
     *
     * @throws AbstractLocatedException
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): DefNode
    {
        $this->verifySizeOfTuple($list);

        $nameSymbol = $list->get(1);
        if (!($nameSymbol instanceof Symbol)) {
            throw AnalyzerException::wrongArgumentType("First argument of 'def", 'Symbol', $nameSymbol, $list);
        }

        $namespace = $this->analyzer->getNamespace();
        $this->assertDefinedInCurrentNamespace($nameSymbol, $namespace);

        ReferShadowWarner::getInstance()->maybeWarn(
            $namespace,
            $nameSymbol,
            $this->analyzer->getRefers($namespace),
        );

        ClassShadowWarner::getInstance()->maybeWarn($namespace, $nameSymbol);

        $this->analyzer->addDefinition($namespace, $nameSymbol, $this->defonce);
        // No later call may get the body this definition replaces, nor may one
        // in its own body. `InlinableFunctions` keeps the new one once it ran.
        $this->analyzer->setDefFnNode($namespace, $nameSymbol, null);

        [$metaMap, $init] = $this->createMetaMapAndInit($list);
        // Stored as the rooted class so a caller in another namespace reads
        // the type this one imported, not its own `:use` table's.
        $metaMap = TagCanonicalizer::meta($metaMap, $this->analyzer, $nameSymbol->getStartLocation()?->getFile());

        if (GlobalVarNode::marksRebindable($metaMap)) {
            // Before its body, so that a recursive call there is looked up, too.
            $this->analyzer->setCompileTimeMeta($namespace, $nameSymbol, $metaMap);
        }

        $rewriter = new MacroFormRewriter();
        $isMacro = $metaMap[Keyword::create('macro')] === true;
        if ($isMacro) {
            $init = $rewriter->injectImplicitParams($init);
        }

        $init = $rewriter->injectReturnTypeFromMeta($init, $metaMap);

        $initNode = $this->analyzeInit($init, $env, $namespace, $nameSymbol, $metaMap);
        $skip = $isMacro ? self::MACRO_IMPLICIT_PARAMS : 0;

        if ($initNode instanceof FnNode) {
            $initNode->markAsDefinition();
            $metaMap = $metaMap->put('min-arity', max(0, $initNode->getMinArity() - $skip));
            $metaMap = $metaMap->put('is-variadic', $initNode->isVariadic());
            $metaMap = $this->withArglists($metaMap, new DefArglistBuilder()->buildFnNodeArglists($initNode, $skip));
            if (!$isMacro) {
                $metaMap = $this->withParamTags($metaMap, $initNode);
            }
        } elseif ($initNode instanceof MultiFnNode) {
            $metaMap = $metaMap->put('min-arity', max(0, $initNode->getMinArity() - $skip));
            $metaMap = $metaMap->put('is-variadic', $initNode->isVariadic());
            $maxArity = $initNode->getMaxArity();
            $metaMap = $metaMap->put('max-arity', $maxArity === null ? null : max(0, $maxArity - $skip));
            $metaMap = $this->withArglists($metaMap, new DefArglistBuilder()->buildMultiFnNodeArglists($initNode, $skip));
        }

        $metaMap = $this->withInferredReturnTag($metaMap, $isMacro ? null : $this->inferredReturnTypeOf($initNode), $namespace);

        $this->analyzer->setCompileTimeMeta($namespace, $nameSymbol, $metaMap);

        $meta = $this->analyzer->analyze($metaMap, $env->withExpressionContext());
        assert($meta instanceof MapNode);

        return new DefNode(
            $env,
            $namespace,
            $nameSymbol,
            $meta,
            $initNode,
            $list->getStartLocation(),
            $this->defonce,
        );
    }

    /**
     * The meta map is analyzed as code, so the arglists go in quoted. An
     * `:arglists` the definition spells out itself wins, as in Clojure.
     *
     * @param PersistentMapInterface<mixed, mixed> $metaMap
     * @param PersistentListInterface<mixed>       $arglists
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function withArglists(PersistentMapInterface $metaMap, PersistentListInterface $arglists): PersistentMapInterface
    {
        $key = Keyword::create('arglists');
        if ($metaMap->contains($key)) {
            return $metaMap;
        }

        return $metaMap->put($key, Phel::list([Symbol::create(Symbol::NAME_QUOTE), $arglists]));
    }

    private function assertDefinedInCurrentNamespace(Symbol $nameSymbol, string $namespace): void
    {
        $symbolNamespace = $nameSymbol->getNamespace();
        if ($symbolNamespace === null
            || $nameSymbol->getName() === ''
            || Munge::canonicalNs($symbolNamespace) === Munge::canonicalNs($namespace)
        ) {
            return;
        }

        throw AnalyzerException::withLocation(
            sprintf(
                "Can't def %s outside the current namespace, %s. Use the bare name %s.",
                $nameSymbol->getFullName(),
                Munge::displayNs($namespace),
                $nameSymbol->getName(),
            ),
            $nameSymbol,
        );
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private function verifySizeOfTuple(PersistentListInterface $list): void
    {
        $listSize = count($list);

        if (!isset(self::POSSIBLE_TUPLE_SIZES[$listSize])) {
            throw AnalyzerException::withLocation(
                "Two or three arguments are required for 'def. Got " . $listSize,
                $list,
                errorCode: ErrorCode::ARITY_ERROR,
            );
        }
    }

    /**
     * Separates the def's compile-time metadata from its init expression.
     *
     * Returns `[$metaMap, $init]`. The meta map normalizes the explicit
     * metadata form (string `:doc`, keyword flag, or map), then folds in
     * flags attached to the name symbol (e.g. `^:dynamic`, `^:private`),
     * any list-level meta, and the def's start/end source locations so
     * runtime code and the emitter can read them off the var.
     *
     * @param PersistentListInterface<mixed> $list
     *
     * @return array{0:PersistentMapInterface<mixed, mixed>, 1:mixed}
     */
    private function createMetaMapAndInit(PersistentListInterface $list): array
    {
        [$meta, $init] = $this->getInitialMetaAndInit($list);

        if (!is_object($init)
            && !is_scalar($init)
            && $init !== null
        ) {
            throw AnalyzerException::withLocation('$init must be an object, a scalar or null', $list);
        }

        $meta = $this->normalizeMeta($meta, $list);

        // `^:dynamic`, `^:private`, etc. attach to the name symbol
        // (`(def ^:dynamic *x* 1)`). Merge those flags into the def's
        // metadata map so runtime code can read them off the var.
        $nameForm = $list->get(1);
        if ($nameForm instanceof Symbol) {
            $known = ExpandedTagFilter::definitionName($nameForm, $list, $this->analyzer);
            if ($known !== $nameForm) {
                // `defn` has copied the metadata of the name.
                $meta = $meta->remove(Keyword::create('tag'));
                $nameForm = $known;
            }
        }

        $nameMeta = $nameForm instanceof Symbol ? $nameForm->getMeta() : null;
        if ($nameMeta instanceof PersistentMapInterface) {
            foreach ($nameMeta->getIterator() as $key => $value) {
                if ($key !== null) {
                    $meta = $meta->put($key, $this->normalizeMetaValue($key, $value));
                }
            }
        }

        $listMeta = $list->getMeta();
        if ($listMeta instanceof PersistentMapInterface) {
            foreach ($listMeta->getIterator() as $key => $value) {
                if ($key !== null) {
                    $meta = $meta->put($key, $value);
                }
            }
        }

        $startLocation = $list->getStartLocation();
        if ($startLocation instanceof SourceLocation) {
            $meta = $meta->put(Keyword::create('start-location'), Phel::map(
                Keyword::create('file'),
                $startLocation->getFile(),
                Keyword::create('line'),
                $startLocation->getLine(),
                Keyword::create('column'),
                $startLocation->getColumn(),
            ));
        }

        $endLocation = $list->getEndLocation();
        if ($endLocation instanceof SourceLocation) {
            $meta = $meta->put(Keyword::create('end-location'), Phel::map(
                Keyword::create('file'),
                $endLocation->getFile(),
                Keyword::create('line'),
                $endLocation->getLine(),
                Keyword::create('column'),
                $endLocation->getColumn(),
            ));
        }

        return [$meta, $init];
    }

    /**
     * `:tag` carries a PHP type expression used by the emitter for return-type
     * declarations. The reader hands it in as a `Symbol` (`^int x`) or `String`
     * (`^"?int" x`); store it as a string in the runtime meta map so the
     * compiled `\Phel::map(:tag, ...)` literal does not resolve `int` against
     * the global environment as a var reference.
     */
    private function normalizeMetaValue(mixed $key, mixed $value): mixed
    {
        if ($key instanceof Keyword && $key->getName() === 'tag' && $value instanceof Symbol) {
            return $value->getName();
        }

        return $value;
    }

    /**
     * @param PersistentListInterface<mixed> $list
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function normalizeMeta(mixed $meta, PersistentListInterface $list): PersistentMapInterface
    {
        if (is_string($meta)) {
            $key = (Keyword::create('doc'))->copyLocationFrom($list);

            return Phel::map($key, $meta)
                ->copyLocationFrom($list);
        }

        if ($meta instanceof Keyword) {
            return Phel::map($meta, true)
                ->copyLocationFrom($meta);
        }

        if ($meta instanceof PersistentMapInterface) {
            return $meta;
        }

        throw AnalyzerException::wrongArgumentType('Metadata', ['String', 'Keyword', 'Map'], $meta, $list);
    }

    /**
     * @param PersistentListInterface<mixed> $list
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function getInitialMetaAndInit(PersistentListInterface $list): array
    {
        if (count($list) === 2) {
            return [Phel::map(), null];
        }

        if (count($list) === 3) {
            return [Phel::map(), $list->get(2)];
        }

        return [$list->get(2), $list->get(3)];
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    private function analyzeInit(
        mixed $init,
        NodeEnvironmentInterface $env,
        string $namespace,
        Symbol $nameSymbol,
        PersistentMapInterface $meta,
    ): AbstractNode {
        $initEnv = $env
            ->withExpressionContext()
            ->withDisallowRecurFrame();

        // The self-call shortcut keys off boundTo. It is only sound when the
        // init form IS the fn: the fn then compiles to an invokable class
        // whose `$this` is the def value (closures nested inside its body
        // inherit that `$this`). For memoised defs and any wrapped init like
        // `(def f (wrap (fn ...)))` the def value is the wrapper, not the fn
        // — and the fn compiles to a plain closure whose `$this` is not the
        // def value — so leave boundTo unset to keep recursion routed
        // through the registry.
        if (!$this->isMemoised($meta) && $this->isDirectFnForm($init)) {
            $initEnv = $initEnv->withBoundTo($namespace . '\\' . $nameSymbol->__toString());
        }

        return $this->analyzer->analyze($init, $initEnv);
    }

    private function isDirectFnForm(mixed $init): bool
    {
        if (!$init instanceof PersistentListInterface) {
            return false;
        }

        $head = $init->get(0);

        return $head instanceof Symbol && $head->getName() === Symbol::NAME_FN;
    }

    /**
     * Matches the Phel-truthy check `defn-builder` uses on the same keys, so
     * a literal `^{:memoize false}` does not flip the wrapper on.
     *
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    private function isMemoised(PersistentMapInterface $meta): bool
    {
        if ((bool) $meta[Keyword::create('memoize')]) {
            return true;
        }

        return (bool) $meta[Keyword::create('memoize-lru')];
    }

    /**
     * Callers rely on the `:tag` of a definition. A type that the compiler read
     * from the body holds until `with-redefs`, `binding` or a mock replaces the
     * function, so it goes there only for the library, and at level 2, where a
     * function that a program replaces has to be `^:redef`.
     *
     * @param PersistentMapInterface<mixed, mixed> $metaMap
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function withInferredReturnTag(PersistentMapInterface $metaMap, ?string $returnType, string $namespace): PersistentMapInterface
    {
        if ($returnType === null || $returnType === '' || $metaMap->find(Keyword::create('tag')) !== null) {
            return $metaMap;
        }

        $isLasting = BundledNamespace::contains($namespace) || $this->analyzer->getOptimizationLevel() >= 2;
        if (!$isLasting || GlobalVarNode::marksRebindable($metaMap)) {
            return $metaMap;
        }

        return $metaMap->put(Keyword::create('tag'), $returnType);
    }

    /**
     * Single source of truth for the inferred return type used to
     * stamp `:tag` on the def's runtime meta. Single-arity surfaces
     * its FnNode return type directly; multi-arity surfaces a return
     * type only when every arity agrees, mirroring how the inferrer
     * bails on `if` branches that disagree.
     */
    private function inferredReturnTypeOf(?AbstractNode $initNode): ?string
    {
        if ($initNode instanceof FnNode) {
            return $initNode->getReturnType();
        }

        if (!$initNode instanceof MultiFnNode) {
            return null;
        }

        $shared = null;
        foreach ($initNode->getFnNodes() as $fnNode) {
            $type = $fnNode->getReturnType();
            if ($type === null) {
                return null;
            }

            if ($shared === null) {
                $shared = $type;
                continue;
            }

            if ($shared !== $type) {
                return null;
            }
        }

        return $shared;
    }

    /**
     * Keeps the type that the author gave to each parameter, `null` for one
     * without. A call is checked against them, also when the definition comes from
     * the compile cache.
     *
     * @param PersistentMapInterface<mixed, mixed> $metaMap
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function withParamTags(PersistentMapInterface $metaMap, FnNode $fnNode): PersistentMapInterface
    {
        $params = $fnNode->getParams();
        if ($fnNode->isVariadic()) {
            // The type of a rest parameter describes one argument, not the vector.
            array_pop($params);
        }

        $tags = array_map(TagCompatibility::extractParamTag(...), $params);
        if (array_all($tags, static fn(?string $tag): bool => $tag === null)) {
            return $metaMap;
        }

        return $metaMap->put(Keyword::create('param-tags'), Phel::vector($tags));
    }
}
