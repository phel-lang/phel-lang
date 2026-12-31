<?php

declare(strict_types=1);

namespace PhelTest\Support;

use BackedEnum;
use Phel\Api\ApiFacade;
use Phel\Balance\BalanceFacade;
use Phel\Fiber\FiberFacade;
use Phel\Lang\Collections\LazySeq\ArrayBlock;
use Phel\Lang\Collections\LazySeq\ChunkedSeq;
use Phel\Lang\Collections\LazySeq\GeneratorReleaseAnchor;
use Phel\Lang\Collections\LazySeq\LazySeq;
use Phel\Lang\Collections\LazySeq\MemoizedThunk;
use Phel\Lang\Collections\LazySeq\ReleaseQueueTrait;
use Phel\Lang\Collections\LinkedList\PersistentList;
use Phel\Lang\Collections\LinkedList\ReleaseAnchorList;
use Phel\Lang\Collections\ReleaseErrors;
use Phel\Lang\Collections\SortedMap\SortedArrayHelper;
use Phel\Lang\Collections\SortedSet\PersistentSortedSet;
use Phel\Lang\Comparison;
use Phel\Lang\Keyword;
use Phel\Lang\RegexDelimiter;
use Phel\Lang\Seq;
use Phel\Lint\LintFacade;
use Phel\Lsp\LspFacade;
use Phel\Mcp\McpFacade;
use Phel\Mutate\MutateFacade;
use Phel\Nrepl\NreplFacade;
use Phel\Profile\ProfileFacade;
use Phel\Run\RunFacade;
use Phel\Shared\Binding\IterationHead;
use Phel\Shared\EnvVar;
use Phel\Shared\Exceptions\Hint\ClassNotFoundHint;
use Phel\Shared\Exceptions\SourceMappedErrorHandler;
use Phel\Shared\ExistingPaths;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\FloatFormatter;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\InvocationError;
use Phel\Shared\Lint\LintRuleExplainerInterface;
use Phel\Shared\LoadedSourceLocator;
use Phel\Shared\NamespaceFileNames;
use Phel\Shared\NamespaceFiles;
use Phel\Shared\NoColor;
use Phel\Shared\NumericOption;
use Phel\Shared\OptimizationLevel;
use Phel\Shared\PathContainment;
use Phel\Shared\PhelFiles;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\PhpErrorOutput;
use Phel\Shared\Process\CpuCountDetector;
use Phel\Shared\Process\ExternalProgram;
use Phel\Shared\Process\WorkerFrame;
use Phel\Shared\Process\WorkerStreams;
use Phel\Shared\ProjectRootResolver;
use Phel\Shared\PromptNames;
use Phel\Shared\SourceMap\SupersededSourceMaps;
use Phel\Shared\StandardError;
use Phel\Shared\SymbolicLink;
use Phel\Shared\VersionFinder;
use Phel\Watch\WatchFacade;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use SplFileInfo;
use UnitEnum;

use function dirname;
use function implode;
use function in_array;
use function is_array;
use function is_object;
use function preg_match;
use function sprintf;
use function str_starts_with;

/**
 * Renders the public PHP API as a stable, diffable text snapshot.
 *
 * The rules encoded in {@see isPublicSymbol()} are the machine-readable half of
 * `docs/stability.md`. Everything they match is covered by semver from 1.0 on;
 * everything they reject is internal and free to change in a patch.
 *
 * Inherited members are attributed to whichever entry a consumer can actually
 * reach them through: a public parent gets its own entry, an internal Phel parent
 * is folded into its child, and a vendor parent is left alone so the snapshot does
 * not churn every time a dependency moves a base class.
 */
final readonly class PublicApiSurface
{
    /**
     * Namespaces whose symbols are public unless explicitly excluded.
     *
     * These are the namespaces a consumer cannot avoid: the values that cross a
     * facade boundary, the contracts those facades speak in, and the object a
     * project's own `phel-config.php` constructs.
     *
     * @var list<string>
     */
    private const array PUBLIC_NAMESPACES = [
        'Phel\\Config\\',
        'Phel\\Lang\\',
        'Phel\\Shared\\',
    ];

    /**
     * PHP hosts and version-matched generated artifacts call the global `Phel` class.
     *
     * Its `Phel\Phel` base is *not* public: it is annotated "@internal use \Phel
     * instead". The members it declares still reach a consumer through the child,
     * so {@see foldedAncestorsOf()} folds them into this entry rather than giving
     * the base one of its own.
     */
    private const string RUNTIME_CLASS = 'Phel';

    /**
     * Constant *values* are part of the surface, not just their names: several
     * are the literal keys Gacela reads out of a project's `phel-config.php`, so
     * changing one silently changes what an existing config file means.
     *
     * @return list<string>
     */
    /**
     * Constants whose *value* moves on a schedule of its own, rendered with a
     * placeholder instead.
     *
     * The snapshot exists to catch a symbol that was removed or narrowed. A
     * version string moving is neither, but it is a public constant, so every
     * release used to leave this test failing until somebody ran
     * `composer api-surface:update`. `tools/release.sh` bumps the constant and
     * does not regenerate the snapshot, so `main` went red on the release
     * commit itself: v0.50.0 did exactly that (#3168).
     *
     * The symbol stays in the surface, so removing or renaming it is still
     * caught. Only the literal is elided. Contrast the `phel-config.php` keys
     * described below, whose values *are* the contract and must stay pinned.
     *
     * @var array<string, true>
     */
    private const array VOLATILE_CONSTANT_VALUES = [
        VersionFinder::class . '::LATEST_VERSION' => true,
    ];

    public function __construct(
        private string $repositoryRoot,
    ) {}

    public static function fromRepositoryRoot(string $repositoryRoot): self
    {
        return new self($repositoryRoot);
    }

    public function render(): string
    {
        $lines = [
            '# Phel public PHP API surface.',
            '#',
            '# Generated by `composer api-surface:update`; the rules live in',
            '# tests/php/Support/PublicApiSurface.php and are documented in docs/stability.md.',
            '# A diff here is a backward-compatibility review, not a formatting change.',
            '',
        ];

        foreach ($this->publicClassNames() as $className) {
            foreach ($this->renderClass(new ReflectionClass($className)) as $line) {
                $lines[] = $line;
            }

            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<class-string>
     */
    public function publicClassNames(): array
    {
        $names = [];

        foreach ($this->declaredClassNames() as $className) {
            if (!$this->isPublicSymbol($className)) {
                continue;
            }

            if (!class_exists($className) && !interface_exists($className) && !enum_exists($className)) {
                continue;
            }

            $names[] = $className;
        }

        sort($names);

        return $names;
    }

    /**
     * A symbol is public if and only if it matches one of the six rules in
     * `docs/stability.md`. The order here mirrors the order there.
     */
    public function isPublicSymbol(string $className): bool
    {
        if ($this->isInternalSymbol($className)) {
            return false;
        }

        if ($className === self::RUNTIME_CLASS) {
            return true;
        }

        foreach (self::PUBLIC_NAMESPACES as $namespace) {
            if (str_starts_with($className, $namespace)) {
                return true;
            }
        }

        return $this->isModuleFacade($className);
    }

    public function isInternalSymbol(string $className): bool
    {
        if (str_starts_with($className, 'Phel\\Shared\\Performance\\')) {
            return true;
        }

        return in_array($className, [
            LintFacade::class,
            MutateFacade::class,
            ProfileFacade::class,
            RunFacade::class,
            FiberFacade::class,
            LspFacade::class,
            NreplFacade::class,
            ApiFacade::class,
            BalanceFacade::class,
            WatchFacade::class,
            McpFacade::class,
            ApiFacadeInterface::class,
            RunFacadeInterface::class,
            SupersededSourceMaps::class,
            LintRuleExplainerInterface::class,
            LoadedSourceLocator::class,
            NamespaceFiles::class,
            PromptNames::class,
            InvocationError::class,
            NamespaceFileNames::class,
            StandardError::class,
            EnvVar::class,
            FloatFormatter::class,
            NumericOption::class,
            PathContainment::class,
            PhelFiles::class,
            PhpErrorOutput::class,
            SymbolicLink::class,
            ExternalProgram::class,
            WorkerStreams::class,
            SourceMappedErrorHandler::class,
            RegexDelimiter::class,
            ReleaseQueueTrait::class,
            ReleaseAnchorList::class,
            ReleaseErrors::class,
            ArrayBlock::class,
            GeneratorReleaseAnchor::class,
        ], true);
    }

    public function isInternalMember(string $className, string $memberName): bool
    {
        return in_array($className . '::' . $memberName, [
            OptimizationLevel::class . '::pin',
            PhelProjectDirectory::class . '::cacheDirOverride',
            PhelProjectDirectory::class . '::dirOverride',
            PhelProjectDirectory::class . '::isAbsolutePath',
            PhelProjectDirectory::class . '::keepElsewhere',
            PhelProjectDirectory::class . '::leaveClean',
            PhelProjectDirectory::class . '::staysClean',
            ProjectRootResolver::class . '::isProjectRoot',
            NoColor::class . '::followOutput',
            ExistingPaths::class . '::reportMissing',
            CpuCountDetector::class . '::fromEnv',
            WorkerFrame::class . '::takeFrom',
            ClassNotFoundHint::class . '::javaClassHint',
            IterationHead::class . '::forStep',
            FrameworkNamespaces::class . '::clojureTarget',
            FrameworkNamespaces::class . '::isPhel',
            Keyword::class . '::hasCopies',
            Keyword::class . '::__unserialize',
            Keyword::class . '::__clone',
            LazySeq::class . '::fromCons',
            LazySeq::class . '::realizedCell',
            LazySeq::class . '::realizedValue',
            ChunkedSeq::class . '::realizedStep',
            ChunkedSeq::class . '::__clone',
            MemoizedThunk::class . '::isRealized',
            LazySeq::class . '::__destruct',
            MemoizedThunk::class . '::__destruct',
            PersistentList::class . '::detachRest',
            PersistentSortedSet::class . '::getUserComparator',
            SortedArrayHelper::class . '::lookup',
            Seq::class . '::implodeOrNull',
            Comparison::class . '::compareSequentialLast',
        ], true);
    }

    public static function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    public static function snapshotPath(): string
    {
        return self::repositoryRoot() . '/tests/php/Unit/Architecture/public-api.snapshot.txt';
    }

    /**
     * `Phel\Compiler\CompilerFacade`, but
     * not `Phel\Run\Infrastructure\Command\SomethingFacade`: a facade is public
     * only when it sits directly under its module root and is named after it.
     */
    private function isModuleFacade(string $className): bool
    {
        if (preg_match('/^Phel\\\\(\w+)\\\\(\w+)(Facade|FacadeInterface)$/', $className, $matches) !== 1) {
            return false;
        }

        return $matches[1] === $matches[2];
    }

    /**
     * Every class-like symbol declared under `src/`, derived from the PSR-4 path
     * rather than from `get_declared_classes()`, so the result does not depend on
     * what the autoloader happened to touch first.
     *
     * @return list<class-string>
     */
    private function declaredClassNames(): array
    {
        $names = [self::RUNTIME_CLASS];
        $baseDir = $this->repositoryRoot . '/src/php';

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir)) as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace([Paths::slashes($baseDir) . '/', '.php'], '', Paths::slashes($file->getPathname()));
            $names[] = 'Phel\\' . str_replace('/', '\\', $relative);
        }

        return $names;
    }

    /**
     * The class itself plus every ancestor whose members reach a consumer only
     * through it: a Phel ancestor that is not public in its own right.
     *
     * The walk stops at the first public ancestor, which has its own entry, and
     * at the first vendor ancestor, whose contract is that vendor's to keep. The
     * one case in the repository is `Phel extends Phel\Phel`.
     *
     * @return list<string> declaring-class names, in walk order
     */
    private function foldedAncestorsOf(ReflectionClass $class): array
    {
        $names = [$class->getName()];

        for ($parent = $class->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            $name = $parent->getName();

            if ($this->isPublicSymbol($name)) {
                break;
            }

            if ($name !== self::RUNTIME_CLASS && !str_starts_with($name, 'Phel\\')) {
                break;
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function renderClass(ReflectionClass $class): array
    {
        $lines = [$this->renderClassHeader($class)];

        foreach ($this->renderEnumCases($class) as $line) {
            $lines[] = $line;
        }

        foreach ($this->renderConstants($class) as $line) {
            $lines[] = $line;
        }

        foreach ($this->renderProperties($class) as $line) {
            $lines[] = $line;
        }

        foreach ($this->renderMethods($class) as $line) {
            $lines[] = $line;
        }

        return $lines;
    }

    private function renderClassHeader(ReflectionClass $class): string
    {
        $modifiers = [];

        if ($class->isFinal() && !$class->isEnum()) {
            $modifiers[] = 'final';
        } elseif ($this->isFinalByDocblock($class)) {
            $modifiers[] = '@final';
        }

        if ($class->isAbstract() && !$class->isInterface()) {
            $modifiers[] = 'abstract';
        }

        if ($class->isReadOnly()) {
            $modifiers[] = 'readonly';
        }

        $kind = match (true) {
            $class->isInterface() => 'interface',
            $class->isEnum() => 'enum',
            $class->isTrait() => 'trait',
            default => 'class',
        };

        $header = sprintf('%s%s %s', $modifiers === [] ? '' : implode(' ', $modifiers) . ' ', $kind, $class->getName());

        if ($class->isEnum()) {
            $backing = new ReflectionEnum($class->getName())->getBackingType();
            if ($backing instanceof ReflectionType) {
                $header .= ': ' . $this->renderType($backing);
            }
        }

        $parent = $class->getParentClass();
        if ($parent !== false) {
            $header .= ' extends ' . $parent->getName();
        }

        // `getInterfaceNames()` is transitive and unordered; both would make the
        // snapshot churn on unrelated edits, so it is narrowed and sorted.
        $interfaces = $this->directInterfaceNames($class);
        if ($interfaces !== []) {
            $header .= ' implements ' . implode(', ', $interfaces);
        }

        return $header;
    }

    /**
     * @return list<string>
     */
    private function directInterfaceNames(ReflectionClass $class): array
    {
        $parent = $class->getParentClass();
        $inherited = $parent === false ? [] : $parent->getInterfaceNames();

        $direct = [];

        foreach ($class->getInterfaceNames() as $interface) {
            if (in_array($interface, $inherited, true)) {
                continue;
            }

            if ($class->isEnum() && in_array($interface, [UnitEnum::class, BackedEnum::class], true)) {
                continue;
            }

            $direct[] = $interface;
        }

        // A transitively implemented interface is already implied by the one that
        // extends it, so listing it adds noise without adding a contract.
        $implied = [];
        foreach ($direct as $interface) {
            foreach (class_implements($interface) ?: [] as $parentInterface) {
                $implied[$parentInterface] = true;
            }
        }

        $names = array_values(array_filter($direct, static fn(string $i): bool => !isset($implied[$i])));
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function renderEnumCases(ReflectionClass $class): array
    {
        if (!$class->isEnum()) {
            return [];
        }

        $lines = [];

        foreach (new ReflectionEnum($class->getName())->getCases() as $case) {
            $value = $case->getBackingValue();
            $lines[] = sprintf(
                '  case %s%s',
                $case->getName(),
                $value === null ? '' : ' = ' . var_export($value, true),
            );
        }

        sort($lines);

        return $lines;
    }

    private function renderConstants(ReflectionClass $class): array
    {
        $declaredBy = $this->foldedAncestorsOf($class);
        $lines = [];

        foreach ($class->getReflectionConstants() as $constant) {
            if (!in_array($constant->getDeclaringClass()->getName(), $declaredBy, true)) {
                continue;
            }

            if (!$this->isVisibleMember($class, $constant)) {
                continue;
            }

            // Reflection reports every enum case as a class constant too;
            // renderEnumCases() already covers them, with their backing values.
            if ($constant->isEnumCase()) {
                continue;
            }

            $type = $constant->getType();
            $qualified = $constant->getDeclaringClass()->getName() . '::' . $constant->getName();

            $lines[] = sprintf(
                '  %s const %s%s = %s',
                $this->visibilityOf($constant),
                $type instanceof ReflectionType ? $this->renderType($type) . ' ' : '',
                $constant->getName(),
                isset(self::VOLATILE_CONSTANT_VALUES[$qualified])
                    ? '<volatile>'
                    : $this->renderValue($constant->getValue()),
            );
        }

        sort($lines);

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function renderProperties(ReflectionClass $class): array
    {
        $declaredBy = $this->foldedAncestorsOf($class);
        $lines = [];

        foreach ($class->getProperties() as $property) {
            if (!in_array($property->getDeclaringClass()->getName(), $declaredBy, true)) {
                continue;
            }

            if (!$this->isVisibleMember($class, $property)) {
                continue;
            }

            $type = $property->getType();

            $lines[] = sprintf(
                '  %s%s%s %s$%s',
                $this->visibilityOf($property),
                $property->isStatic() ? ' static' : '',
                $property->isReadOnly() ? ' readonly' : '',
                $type instanceof ReflectionType ? $this->renderType($type) . ' ' : '',
                $property->getName(),
            );
        }

        sort($lines);

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function renderMethods(ReflectionClass $class): array
    {
        $declaredBy = $this->foldedAncestorsOf($class);
        $lines = [];

        foreach ($class->getMethods() as $method) {
            if (!in_array($method->getDeclaringClass()->getName(), $declaredBy, true)) {
                continue;
            }

            if (!$this->isVisibleMember($class, $method)) {
                continue;
            }

            $lines[] = $this->renderMethod($class, $method);
        }

        sort($lines);

        return $lines;
    }

    private function renderMethod(ReflectionClass $class, ReflectionMethod $method): string
    {
        $modifiers = [$this->visibilityOf($method)];

        if ($method->isStatic()) {
            $modifiers[] = 'static';
        }

        if ($method->isAbstract() && !$class->isInterface()) {
            $modifiers[] = 'abstract';
        }

        if ($method->isFinal()) {
            $modifiers[] = 'final';
        }

        $parameters = array_map(
            $this->renderParameter(...),
            $method->getParameters(),
        );

        $returnType = $method->getReturnType();

        return sprintf(
            '  %s function %s(%s)%s',
            implode(' ', $modifiers),
            $method->getName(),
            implode(', ', $parameters),
            $returnType instanceof ReflectionType ? ': ' . $this->renderType($returnType) : '',
        );
    }

    private function renderParameter(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();

        $rendered = sprintf(
            '%s%s%s$%s',
            $type instanceof ReflectionType ? $this->renderType($type) . ' ' : '',
            $parameter->isPassedByReference() ? '&' : '',
            $parameter->isVariadic() ? '...' : '',
            $parameter->getName(),
        );

        if ($parameter->isVariadic()) {
            return $rendered;
        }

        if (!$parameter->isDefaultValueAvailable()) {
            return $rendered;
        }

        // Dropping a default is as breaking as adding a required parameter, and
        // changing one changes behaviour for every call site that omits it.
        return $rendered . ' = ' . $this->renderValue($parameter->getDefaultValue());
    }

    /**
     * Protected members are part of the contract only where they can be reached:
     * a `final` class cannot be extended, so nothing outside it can ever see one.
     */
    private function isVisibleMember(
        ReflectionClass $class,
        ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member,
    ): bool {
        if ($this->isInternalMember($member->getDeclaringClass()->getName(), $member->getName())) {
            return false;
        }

        if ($member->isPublic()) {
            return true;
        }

        if (!$member->isProtected()) {
            return false;
        }

        return !$class->isFinal() && !$this->isFinalByDocblock($class);
    }

    /**
     * `docs/stability.md` counts a class marked `@final` as final: it is open only for
     * an internal subclass.
     */
    private function isFinalByDocblock(ReflectionClass $class): bool
    {
        return preg_match('/^\s*\*\s*@final\b/m', (string) $class->getDocComment()) === 1;
    }

    private function visibilityOf(
        ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member,
    ): string {
        return $member->isProtected() ? 'protected' : 'public';
    }

    private function renderType(ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();

            return $type->allowsNull() && $name !== 'mixed' && $name !== 'null'
                ? '?' . $name
                : $name;
        }

        if ($type instanceof ReflectionUnionType) {
            $names = array_map(
                $this->renderType(...),
                $type->getTypes(),
            );
            sort($names);

            return implode('|', $names);
        }

        // Intersection types keep their declared order: `A&B` and `B&A` are the
        // same type, but there is no ordering to normalise against for the rest.
        return (string) $type;
    }

    private function renderValue(mixed $value): string
    {
        if ($value instanceof UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if (is_object($value)) {
            return 'object(' . $value::class . ')';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_array($value)) {
            return $this->renderArray($value);
        }

        return var_export($value, true);
    }

    /**
     * `var_export()` renders an array across several lines with PHP 5 syntax.
     * Neither survives being embedded in a one-line signature, so arrays get a
     * compact rendering of their own.
     *
     * @param array<array-key, mixed> $value
     */
    private function renderArray(array $value): string
    {
        if ($value === []) {
            return '[]';
        }

        $isList = array_is_list($value);
        $parts = [];

        foreach ($value as $key => $item) {
            $parts[] = $isList
                ? $this->renderValue($item)
                : var_export($key, true) . ' => ' . $this->renderValue($item);
        }

        return '[' . implode(', ', $parts) . ']';
    }
}
