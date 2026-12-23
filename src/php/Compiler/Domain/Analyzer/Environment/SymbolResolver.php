<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\SourcePathNode;
use Phel\Compiler\Domain\Analyzer\BareHostClass;
use Phel\Compiler\Domain\Analyzer\PhpClassLike;
use Phel\Compiler\Domain\Analyzer\PhpIdentifier;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Lang\Symbol;
use Phel\Shared\CompilerConstants;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\PromptNames;
use RuntimeException;

use function strlen;

/**
 * @internal
 */
final readonly class SymbolResolver
{
    /**
     * Renames where the Phel class name diverges from its `clojure.lang.X`
     * counterpart. Names that match 1:1 (e.g. `Symbol`, `Keyword`) are picked
     * up by the auto-resolution fallback below and need no entry here.
     */
    private const array CLOJURE_CLASS_RENAMES = [
        'BigInt' => 'BigInt',
        'Ratio' => 'Ratio',
    ];

    private const string CLOJURE_LANG_PREFIX = 'clojure.lang.';

    private const string PHEL_LANG_NAMESPACE = '\\Phel\\Lang\\';

    public function __construct(
        private GlobalEnvironment $globalEnv,
        private MagicConstantResolver $magicConstantResolver,
        private ?BackslashSeparatorDeprecator $backslashDeprecator = null,
        private ?DeprecatedDefinitionWarner $deprecatedDefinitionWarner = null,
    ) {}

    public function resolve(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        $this->backslashDeprecator?->maybeWarn($name);
        $strName = $name->getName();

        if ($strName === '__DIR__') {
            return new SourcePathNode(
                $env,
                $this->magicConstantResolver->resolveDir($name->getStartLocation()),
                true,
                $name->getStartLocation(),
            );
        }

        if ($strName === '__FILE__') {
            return new SourcePathNode(
                $env,
                $this->magicConstantResolver->resolveFile($name->getStartLocation()),
                false,
                $name->getStartLocation(),
            );
        }

        if (str_starts_with($strName, '\\')) {
            PhpIdentifier::assertClassName($name, $strName);
            return new PhpClassNameNode($env, $name, $name->getStartLocation());
        }

        if ($name->getNamespace() === null) {
            $clojureClassFqn = $this->remapClojureClassFqn($strName);
            if ($clojureClassFqn !== null) {
                $fqn = Symbol::create($clojureClassFqn);
                $fqn->copyLocationFrom($name);

                return new PhpClassNameNode($env, $fqn, $name->getStartLocation());
            }
        }

        if ($name->getNamespace() === null && $this->looksLikeDotSeparatedClassFqn($strName)) {
            $fqn = Symbol::create('\\' . str_replace('.', '\\', $strName));
            $fqn->copyLocationFrom($name);

            return new PhpClassNameNode($env, $fqn, $name->getStartLocation());
        }

        if ($name->getNamespace() === null) {
            $ownNode = $this->resolveInterfaceOrDefinitionForCurrentNs($name, $env, $this->globalEnv->getNs());
            if ($ownNode instanceof AbstractNode) {
                return $ownNode;
            }

            $useAliasNode = $this->resolveFromUseAlias($name, $env);
            if ($useAliasNode instanceof AbstractNode) {
                return $useAliasNode;
            }
        }

        $resolved = ($name->getNamespace() !== null)
            ? $this->resolveWithAlias($name, $env)
            : $this->resolveWithoutAlias($name, $env);

        if ($resolved instanceof AbstractNode) {
            return $resolved;
        }

        if ($name->getNamespace() === null) {
            return $this->resolvePromptName($name, $env)
                ?? $this->resolveBareHostSymbol($name, $env)
                ?? $this->resolveTypeByClassName($name, $env);
        }

        return null;
    }

    /**
     * `(doc map)` and `(require 'my.ns)` work in each namespace at a prompt.
     * They come after all that a file defines or imports itself, so it means
     * the same there as in a program (#4310).
     */
    private function resolvePromptName(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        return PromptNames::has($name->getName())
            ? $this->resolveInterfaceOrDefinition($name, $env, PromptNames::LIBRARY)
            : null;
    }

    /**
     * Host fallback for a bare name Phel itself could not resolve. Running last
     * means locals and definitions keep winning, and `php/NAME` bypasses this
     * resolver entirely, so it stays the explicit escape hatch.
     *
     * An all-caps name reads as the global constant, always. It used to read as
     * a class whenever one happened to be loadable, which made the emitted PHP
     * depend on what the compiling process had autoloaded: the same source
     * compiled to a direct `\WP_CLI::log()` under WP-CLI and to a dynamic call
     * through an undefined constant everywhere else, and the compiled-code
     * cache then froze whichever ran first (#3064). Class position says so
     * lexically instead; see {@see BareHostClass}.
     */
    private function resolveBareHostSymbol(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        $strName = $name->getName();

        if ($this->looksLikePhpConstantName($strName)) {
            return new PhpVarNode($env, $strName, $name->getStartLocation());
        }

        if ($this->looksLikeBareClassName($strName)) {
            $fqn = Symbol::create('\\' . $strName)->copyLocationFrom($name);

            return new PhpClassNameNode($env, $fqn, $name->getStartLocation());
        }

        return null;
    }

    /**
     * `my-app.shapes.Point`, the class of a type that another namespace
     * defines. It has to be loaded, so that a typo stays an unknown name.
     */
    private function resolveTypeByClassName(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        if (preg_match('/^[a-z_][\w-]*(?:\.[\w-]+)+$/', $name->getName()) !== 1) {
            return null;
        }

        $class = new Munge()->encodePhpNs($name->getName());
        if (!PhpClassLike::exists($class)) {
            return null;
        }

        return new PhpClassNameNode($env, Symbol::create('\\' . $class)->copyLocationFrom($name), $name->getStartLocation());
    }

    private function resolveFromUseAlias(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        $currentNs = $this->globalEnv->getNs();
        $useAliases = $this->globalEnv->getUseAliases($currentNs);
        $strName = $name->getName();

        if (!isset($useAliases[$strName])) {
            return null;
        }

        return BareHostClass::fromUseAlias($useAliases[$strName], $name, $env);
    }

    private function resolveWithAlias(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        $alias = $name->getNamespace();
        if ($alias === null) {
            throw new RuntimeException('resolveWithAlias called with a Symbol without namespace');
        }

        // The namespace part is dropped, but the call-site location must ride
        // along: it feeds the source map and the deprecation notices raised
        // when the resolved definition turns out to be deprecated.
        $finalName = Symbol::create($name->getName());
        $finalName->copyLocationFrom($name);

        // A leading backslash marks a PHP class FQN (e.g. `\DateTimeImmutable/foo`).
        // Don't translate those — let the alias pass through verbatim so static
        // method calls keep their backslash form.
        if (str_starts_with($alias, '\\')) {
            return $this->resolveInterfaceOrDefinition($finalName, $env, $alias);
        }

        $normalizedAlias = str_replace('\\', '.', $alias);
        $normalizedAlias = $this->remapClojureAlias($normalizedAlias);

        $ns = $this->globalEnv->resolveAlias($normalizedAlias) ?? $normalizedAlias;

        $resolved = $this->resolveInterfaceOrDefinition($finalName, $env, $ns);
        if ($resolved instanceof AbstractNode) {
            return $resolved;
        }

        // A fully qualified reference to a bundled `phel.*` namespace that the
        // REPL did not seed eagerly resolves once the namespace is loaded on
        // demand. Retry after a successful load so the user never sees a
        // spurious "not defined" for an unloaded bundle.
        if ($this->loadBundledNamespaceOnDemand($ns)) {
            return $this->resolveInterfaceOrDefinition($finalName, $env, $ns);
        }

        return null;
    }

    private function loadBundledNamespaceOnDemand(string $namespace): bool
    {
        $resolver = $this->globalEnv->getBundledNamespaceResolver();
        if (!$resolver instanceof BundledNamespaceResolverInterface) {
            return false;
        }

        $callerNamespace = $this->globalEnv->getNs();
        $registry = Registry::getInstance();
        $callerDefinitions = [];
        foreach (['*ns*', '*file*'] as $name) {
            if ($registry->isDefined(CompilerConstants::PHEL_CORE_NAMESPACE, $name)) {
                $callerDefinitions[$name] = [
                    $registry->getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, $name),
                    $registry->getDefinitionMetaData(CompilerConstants::PHEL_CORE_NAMESPACE, $name),
                ];
            }
        }

        try {
            return $resolver->resolveBundledNamespace($namespace);
        } finally {
            $this->globalEnv->setNs($callerNamespace);
            foreach ($callerDefinitions as $name => [$value, $meta]) {
                $registry->addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, $name, $value, $meta);
            }
        }
    }

    /**
     * Accept `Foo.Bar.Baz` as an alias for the PHP class FQN `\Foo\Bar\Baz`,
     * matching Clojure's class-reference syntax in `.cljc` code. Only applies
     * to names that look like class FQNs (contain a dot, start uppercase) so
     * plain Phel symbols are left to the normal resolution path.
     */
    private function looksLikeDotSeparatedClassFqn(string $name): bool
    {
        return preg_match('/^[A-Z]\w*(\.[A-Za-z_]\w*)+$/', $name) === 1;
    }

    /**
     * Accept bare uppercase identifiers as root-namespace PHP class FQN
     * aliases, so `Exception` resolves the same as `\Exception`.
     *
     * The second branch probes {@see PhpClassLike}, and by the time it runs an
     * all-caps name has already been read as a constant, so what reaches it is
     * a lowercase-initial name (`stdClass`). There the alternative to the class
     * is not another reading but an unresolved-symbol error, so the probe
     * decides between "works" and "fails loudly" rather than between two
     * different meanings (#3064).
     */
    private function looksLikeBareClassName(string $name): bool
    {
        if (preg_match('/^[A-Z]\w*$/', $name) === 1 && preg_match('/[a-z]/', $name) === 1) {
            return true;
        }

        return preg_match('/^[A-Za-z_]\w*$/', $name) === 1
            && PhpClassLike::exists($name);
    }

    private function looksLikePhpConstantName(string $name): bool
    {
        return preg_match('/^[A-Z_][A-Z0-9_]*$/', $name) === 1;
    }

    /**
     * Maps `clojure.lang.X` references to the matching Phel runtime class.
     * Auto-resolves when `\Phel\Lang\X` exists (covers `Symbol`, `Keyword`,
     * `Atom`, etc.); a small rename table handles cases where Phel
     * diverged from the Clojure name (`BigInt` vs `BigInt`, `Ratio` vs
     * `Ratio`). Returns null when no Phel counterpart exists.
     */
    private function remapClojureClassFqn(string $name): ?string
    {
        if (!str_starts_with($name, self::CLOJURE_LANG_PREFIX)) {
            return null;
        }

        $shortName = substr($name, strlen(self::CLOJURE_LANG_PREFIX));
        if ($shortName === '' || str_contains($shortName, '.')) {
            return null;
        }

        $phelShortName = self::CLOJURE_CLASS_RENAMES[$shortName] ?? $shortName;
        $fqn = self::PHEL_LANG_NAMESPACE . $phelShortName;

        if (!PhpClassLike::exists($fqn)) {
            return null;
        }

        return $fqn;
    }

    private function remapClojureAlias(string $alias): string
    {
        $targetNs = FrameworkNamespaces::clojureTarget($alias);
        if ($targetNs === null) {
            return $alias;
        }

        $mungedNs = str_replace('-', '_', $targetNs);

        if (Registry::getInstance()->getDefinitionInNamespace($mungedNs) === []) {
            return $alias;
        }

        return $targetNs;
    }

    private function resolveWithoutAlias(Symbol $name, NodeEnvironmentInterface $env): ?AbstractNode
    {
        $currentNs = $this->globalEnv->getNs();

        $refers = $this->globalEnv->getRefers($currentNs);
        if (isset($refers[$name->getName()])) {
            $referNs = $refers[$name->getName()]->getName();

            return $this->resolveInterfaceOrDefinition($name, $env, $referNs)
                ?? $this->resolveCoreName($name, $env, $currentNs);
        }

        return $this->resolveCoreName($name, $env, $currentNs);
    }

    private function resolveCoreName(Symbol $name, NodeEnvironmentInterface $env, string $currentNs): ?AbstractNode
    {
        if (!$this->globalEnv->isCoreNameReferred($currentNs, $name->getName())) {
            return null;
        }

        return $this->resolveInterfaceOrDefinition($name, $env, CompilerConstants::PHEL_CORE_NAMESPACE);
    }

    /**
     * It also includes private definitions from the current namespace.
     */
    private function resolveInterfaceOrDefinitionForCurrentNs(
        Symbol $name,
        NodeEnvironmentInterface $env,
        string $ns,
    ): ?AbstractNode {
        $interfaceNode = $this->resolveInterface($name, $env, $ns);
        if ($interfaceNode instanceof PhpClassNameNode) {
            return $interfaceNode;
        }

        $def = $this->globalEnv->getDefinition($ns, $name);
        if ($def instanceof PersistentMapInterface) {
            return $this->globalVarNode($env, $ns, $name, $def);
        }

        return null;
    }

    /**
     * It ignores private definitions (if they're not allowed) from the namespace.
     */
    private function resolveInterfaceOrDefinition(
        Symbol $name,
        NodeEnvironmentInterface $env,
        string $ns,
    ): ?AbstractNode {
        $interfaceNode = $this->resolveInterface($name, $env, $ns);
        if ($interfaceNode instanceof PhpClassNameNode) {
            return $interfaceNode;
        }

        $def = $this->globalEnv->getDefinition($ns, $name);
        if (!$def instanceof PersistentMapInterface) {
            return null;
        }

        if (!$this->isPrivateDefinitionAllowed($def)) {
            return null;
        }

        return $this->globalVarNode($env, $ns, $name, $def);
    }

    /**
     * Single construction point for {@see GlobalVarNode}, so every resolved
     * definition passes the `:deprecated`-metadata check exactly once and is
     * noted as used.
     *
     * The parameter types of a library function are for the library alone. They
     * are inferred from its body, and with a new one, source that has compiled
     * would not any more.
     *
     * @param PersistentMapInterface<mixed, mixed> $def
     */
    private function globalVarNode(
        NodeEnvironmentInterface $env,
        string $ns,
        Symbol $name,
        PersistentMapInterface $def,
    ): GlobalVarNode {
        $this->deprecatedDefinitionWarner?->maybeWarn($ns, $name, $def);
        $this->globalEnv->noteUse($ns);
        $paramTags = Keyword::create('param-tags');
        if ($def->contains($paramTags) && FrameworkNamespaces::isPhel($ns) && !FrameworkNamespaces::isPhel($this->globalEnv->getNs())) {
            $def = $def->remove($paramTags);
        }

        return new GlobalVarNode($env, $ns, $name, $def, $name->getStartLocation());
    }

    private function resolveInterface(
        Symbol $name,
        NodeEnvironmentInterface $env,
        string $ns,
    ): ?PhpClassNameNode {
        $interfaces = $this->globalEnv->getInterfaces($ns);
        if (!isset($interfaces[$name->getName()])) {
            return null;
        }

        $this->globalEnv->noteUse($ns);

        return new PhpClassNameNode(
            $env,
            Symbol::createForNamespace($ns, $name->getName()),
            $name->getStartLocation(),
        );
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     */
    private function isPrivateDefinitionAllowed(PersistentMapInterface $meta): bool
    {
        if ($this->globalEnv->isPrivateAccessAllowed()) {
            return true;
        }

        return !$meta[Keyword::create('private')];
    }
}
