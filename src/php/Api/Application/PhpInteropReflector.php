<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Transfer\PhpInteropClass;
use Phel\Api\Transfer\PhpInteropSignature;
use Phel\Api\Transfer\PhpInteropType;
use Phel\Shared\Api\Completion;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

use function array_key_exists;
use function array_keys;
use function function_exists;
use function get_declared_classes;
use function get_defined_functions;
use function getcwd;
use function implode;
use function interface_exists;
use function is_array;
use function is_file;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * Reflection-backed catalog for PHP interop completion, hover, and signature
 * help. Every lookup degrades gracefully: an unknown class, an unloadable
 * symbol, or any reflection failure yields an empty result rather than an
 * error, so the editor never sees a crash or a bogus diagnostic.
 *
 * @internal
 */
final class PhpInteropReflector
{
    /** @var list<class-string>|null */
    private ?array $classmapCache = null;

    private readonly PhpReflectionRenderer $renderer;

    private readonly PhpMethodReturnTypeResolver $returnTypes;

    public function __construct(
        private readonly ?string $projectRoot = null,
    ) {
        $this->renderer = new PhpReflectionRenderer();
        $this->returnTypes = new PhpMethodReturnTypeResolver();
    }

    /**
     * Public instance methods and properties of a class, prefix-filtered.
     * Used after `(php/-> receiver ...)`.
     *
     * @return list<Completion>
     */
    public function instanceMembers(string $class, string $prefix = ''): array
    {
        if ($this->isComposite($class)) {
            return $this->compositeMembers($class, $prefix);
        }

        $reflection = PhpClassReflection::find($class);
        if (!$reflection instanceof ReflectionClass) {
            return [];
        }

        $completions = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }

            if (str_starts_with($method->getName(), '__')) {
                continue;
            }

            if ($this->matches($method->getName(), $prefix)) {
                $completions[] = $this->methodCompletion($method);
            }
        }

        foreach ($reflection->getProperties() as $property) {
            if (!$property->isPublic()) {
                continue;
            }

            if ($property->isStatic()) {
                continue;
            }

            if ($this->matches($property->getName(), $prefix)) {
                $completions[] = new Completion(
                    label: $property->getName(),
                    kind: Completion::KIND_LOCAL,
                    detail: $this->renderer->renderType($property->getType()) . ' property',
                );
            }
        }

        return $completions;
    }

    /**
     * Public static methods and constants of a class, prefix-filtered.
     * Used after `(php/:: Class ...)`.
     *
     * @return list<Completion>
     */
    public function staticMembers(string $class, string $prefix = ''): array
    {
        $reflection = PhpClassReflection::find($class);
        if (!$reflection instanceof ReflectionClass) {
            return [];
        }

        $completions = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isStatic()) {
                continue;
            }

            if (str_starts_with($method->getName(), '__')) {
                continue;
            }

            if ($this->matches($method->getName(), $prefix)) {
                $completions[] = $this->methodCompletion($method);
            }
        }

        foreach ($reflection->getReflectionConstants() as $constant) {
            if (!$constant->isPublic()) {
                continue;
            }

            if ($this->matches($constant->getName(), $prefix)) {
                $completions[] = new Completion(
                    label: $constant->getName(),
                    kind: Completion::KIND_KEYWORD,
                    detail: $constant->isEnumCase() ? 'enum case' : 'constant',
                );
            }
        }

        // A static property is spelled with the sigil (`\Foo/$prop`), which is
        // also what tells it from a same-named constant, so the label carries
        // one and the prefix is matched with or without it (ADR 0013).
        $propertyPrefix = ltrim($prefix, '$');

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (!$property->isStatic()) {
                continue;
            }

            if ($this->matches($property->getName(), $propertyPrefix)) {
                $completions[] = new Completion(
                    label: '$' . $property->getName(),
                    kind: Completion::KIND_VARIABLE,
                    detail: $this->renderer->renderType($property->getType()) . ' static property',
                );
            }
        }

        return $completions;
    }

    /**
     * PHP class and interface names matching a prefix, drawn from the
     * already-declared classes/interfaces plus the project's composer classmap
     * when present.
     *
     * @return list<Completion>
     */
    public function classNames(string $prefix = ''): array
    {
        $normalized = ltrim($prefix, '\\');
        $seen = [];
        $completions = [];

        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...$this->classmap()] as $class) {
            if ($this->matches($class, $normalized) && !array_key_exists($class, $seen)) {
                $seen[$class] = true;
                $completions[] = new Completion(
                    label: $class,
                    kind: Completion::KIND_GLOBAL,
                    detail: interface_exists($class) ? 'interface' : 'class',
                );
            }
        }

        return $completions;
    }

    /**
     * PHP global (internal + user) functions matching a prefix. Used after
     * the `php/` prefix when it is not one of the interop special forms.
     *
     * @return list<Completion>
     */
    public function globalFunctions(string $prefix = ''): array
    {
        $defined = get_defined_functions();
        $completions = [];

        foreach ([...$defined['internal'], ...$defined['user']] as $function) {
            if ($this->matches($function, $prefix)) {
                $completions[] = new Completion(
                    label: $function,
                    kind: Completion::KIND_GLOBAL,
                    detail: $this->functionSignature($function) ?? 'function',
                );
            }
        }

        return $completions;
    }

    /**
     * PHP superglobal variables matching a prefix. Used after the `php/$`
     * prefix; the set is language-defined, so unlike functions and classes
     * there is nothing to reflect over.
     *
     * @return list<Completion>
     */
    public function globalVariables(string $prefix = ''): array
    {
        $completions = [];

        foreach (PhpSymbolCatalog::SUPERGLOBALS as $variable => $documentation) {
            if ($this->matches($variable, $prefix)) {
                $completions[] = new Completion(
                    label: $variable,
                    kind: Completion::KIND_VARIABLE,
                    detail: 'PHP superglobal',
                    documentation: $documentation,
                );
            }
        }

        return $completions;
    }

    /**
     * `name(params): return` for a class method, or null when unresolvable.
     */
    public function methodSignature(string $class, string $method): ?string
    {
        return $this->methodSignatureInfo($class, $method)?->label;
    }

    /**
     * Structured signature (label, per-parameter substrings, phpdoc) for a class
     * method, or null when unresolvable. Used for signature help.
     */
    public function methodSignatureInfo(string $class, string $method): ?PhpInteropSignature
    {
        $signatures = $this->methodSignatureAlternatives($class, $method);
        if ($signatures === []) {
            return null;
        }

        return new PhpInteropSignature(
            implode("\n", array_column($signatures, 'label')),
            $signatures[0]->parameters,
            $signatures[0]->documentation,
        );
    }

    /**
     * @return list<PhpInteropSignature>
     */
    public function methodSignatureAlternatives(string $class, string $method): array
    {
        if ($this->isComposite($class) && !$this->hasInstanceMethod($class, $method)) {
            return [];
        }

        $signatures = [];
        foreach ($this->objectAlternatives($class) as $classes) {
            foreach ($classes as $name) {
                try {
                    $reflection = PhpClassReflection::find($name);
                    if (!$reflection instanceof ReflectionClass || !$reflection->hasMethod($method)) {
                        continue;
                    }

                    $reflectedMethod = $reflection->getMethod($method);
                    if ($this->isComposite($class) && (!$reflectedMethod->isPublic() || $reflectedMethod->isStatic())) {
                        continue;
                    }

                    $signature = $this->methodInfo($reflectedMethod);
                    $signatures[$signature->label] = $signature;
                } catch (ReflectionException) {
                    continue;
                }
            }
        }

        ksort($signatures);

        return array_values($signatures);
    }

    /**
     * Whether the given class or interface can be reflected.
     */
    public function classExists(string $class): bool
    {
        return PhpClassReflection::find($class) instanceof ReflectionClass;
    }

    /**
     * Whether the class can be instantiated with `new` (not an interface,
     * abstract class, or enum). False for unreflectable names.
     */
    public function isInstantiable(string $class): bool
    {
        $reflection = PhpClassReflection::find($class);

        return $reflection instanceof ReflectionClass && $reflection->isInstantiable();
    }

    public function methodReturnType(string $class, string $method): string
    {
        if ($this->isComposite($class) && !$this->hasInstanceMethod($class, $method)) {
            return '';
        }

        return $this->returnTypes->resolve($class, $method, $this->isComposite($class));
    }

    /**
     * `name(params): return` for a global function, or null when unresolvable.
     */
    public function functionSignature(string $function): ?string
    {
        return $this->functionSignatureInfo($function)?->label;
    }

    /**
     * Structured signature (label, per-parameter substrings, phpdoc) for a
     * global function, or null when unresolvable.
     */
    public function functionSignatureInfo(string $function): ?PhpInteropSignature
    {
        if (!function_exists($function)) {
            return null;
        }

        try {
            $reflection = new ReflectionFunction($function);
        } catch (ReflectionException) {
            return null;
        }

        return new PhpInteropSignature(
            sprintf(
                '%s(%s)%s',
                $function,
                $this->renderer->renderParameters($reflection->getParameters()),
                $this->renderer->renderReturn($reflection->getReturnType()),
            ),
            $this->renderer->parameterLabels($reflection->getParameters()),
            $this->renderer->cleanDoc($reflection->getDocComment()),
        );
    }

    /**
     * Hover signature for an instance member of a class: a non-static method or
     * a public instance property. Null when neither resolves.
     */
    public function instanceMemberInfo(string $class, string $member): ?PhpInteropSignature
    {
        $method = $this->methodSignatureInfo($class, $member);
        if ($method instanceof PhpInteropSignature) {
            return $method;
        }

        if ($this->isComposite($class)) {
            return $this->compositePropertyInfo($class, $member);
        }

        return $this->instancePropertyInfo($class, $member);
    }

    /**
     * Hover signature for a static member of a class: a static method, a class
     * constant, or an enum case. Null when none resolves.
     */
    public function staticMemberInfo(string $class, string $member): ?PhpInteropSignature
    {
        $method = $this->methodSignatureInfo($class, $member);
        if ($method instanceof PhpInteropSignature) {
            return $method;
        }

        $reflection = PhpClassReflection::find($class);
        if (!$reflection instanceof ReflectionClass) {
            return null;
        }

        if (str_starts_with($member, '$')) {
            return $this->staticPropertyInfo($reflection, substr($member, 1));
        }

        if (!$reflection->hasConstant($member)) {
            return null;
        }

        try {
            $constant = $reflection->getReflectionConstant($member);
        } catch (ReflectionException) {
            return null;
        }

        if ($constant === false || !$constant->isPublic()) {
            return null;
        }

        return new PhpInteropSignature(
            $this->renderer->renderConstant($constant),
            [],
            $this->renderer->cleanDoc($constant->getDocComment()),
        );
    }

    /**
     * Reflected class details for hover (kind, parent, interfaces, phpdoc,
     * constructor), or null when the class cannot be reflected.
     */
    public function classInfo(string $class): ?PhpInteropClass
    {
        $reflection = PhpClassReflection::find($class);
        if (!$reflection instanceof ReflectionClass) {
            return null;
        }

        $parent = $reflection->getParentClass();

        return new PhpInteropClass(
            $reflection->getName(),
            $this->renderer->classKind($reflection),
            $parent === false ? null : $parent->getName(),
            $reflection->getInterfaceNames(),
            $this->renderer->cleanDoc($reflection->getDocComment()),
            $this->methodSignatureInfo($class, '__construct'),
        );
    }

    private function instancePropertyInfo(string $class, string $member): ?PhpInteropSignature
    {
        $reflection = PhpClassReflection::find($class);
        if (!$reflection instanceof ReflectionClass || !$reflection->hasProperty($member)) {
            return null;
        }

        $property = $reflection->getProperty($member);
        if (!$property->isPublic() || $property->isStatic()) {
            return null;
        }

        $type = $this->renderer->renderType($property->getType());
        $label = ($type === '' ? '' : $type . ' ') . '$' . $property->getName();

        return new PhpInteropSignature($label, [], $this->renderer->cleanDoc($property->getDocComment()));
    }

    /**
     * Hover for the sigil spelling, `\Foo/$prop`. The member arrives with its
     * sigil, which is the only thing telling it from a constant of the same
     * name, so it is stripped before reflecting and put back in the label.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function staticPropertyInfo(ReflectionClass $reflection, string $name): ?PhpInteropSignature
    {
        if (!$reflection->hasProperty($name)) {
            return null;
        }

        $property = $reflection->getProperty($name);
        if (!$property->isPublic() || !$property->isStatic()) {
            return null;
        }

        $type = $this->renderer->renderType($property->getType());
        $label = ($type === '' ? '' : $type . ' ') . '$' . $property->getName();

        return new PhpInteropSignature($label, [], $this->renderer->cleanDoc($property->getDocComment()));
    }

    private function isComposite(string $class): bool
    {
        return strpbrk($class, '|&') !== false;
    }

    /**
     * @return list<list<string>>
     */
    private function objectAlternatives(string $class): array
    {
        return PhpInteropType::fromName($class)->objectAlternatives();
    }

    private function compositePropertyInfo(string $class, string $member): ?PhpInteropSignature
    {
        if (!array_any($this->instanceMembers($class), static fn(Completion $completion): bool => $completion->kind === Completion::KIND_LOCAL && $completion->label === $member)) {
            return null;
        }

        $signatures = [];
        foreach ($this->objectAlternatives($class) as $classes) {
            foreach ($classes as $name) {
                $info = $this->instancePropertyInfo($name, $member);
                if ($info instanceof PhpInteropSignature) {
                    $signatures[$info->label] = $info;
                }
            }
        }

        ksort($signatures);
        $first = array_first($signatures);

        return $first instanceof PhpInteropSignature
            ? new PhpInteropSignature(implode("\n", array_keys($signatures)), [], $first->documentation)
            : null;
    }

    private function hasInstanceMethod(string $class, string $method): bool
    {
        return array_any($this->instanceMembers($class), static fn(Completion $member): bool => $member->kind === Completion::KIND_MACRO && strcasecmp($member->label, $method) === 0);
    }

    /**
     * @return list<Completion>
     */
    private function compositeMembers(string $class, string $prefix): array
    {
        /** @var array<string, non-empty-list<Completion>>|null $common */
        $common = null;
        foreach ($this->objectAlternatives($class) as $classes) {
            /** @var array<string, non-empty-list<Completion>> $members */
            $members = [];
            foreach ($classes as $name) {
                foreach ($this->instanceMembers($name, $prefix) as $completion) {
                    $key = $completion->kind . ':' . ($completion->kind === Completion::KIND_MACRO ? strtolower($completion->label) : $completion->label);
                    $members[$key][] = $completion;
                }
            }

            if ($common === null) {
                $common = $members;
                continue;
            }

            $common = array_intersect_key($common, $members);
            foreach ($common as $key => $completions) {
                $common[$key] = [...$completions, ...$members[$key]];
            }
        }

        $result = [];
        $common ??= [];
        ksort($common);
        foreach ($common as $completions) {
            $first = $completions[0];
            $details = array_values(array_unique(array_column($completions, 'detail')));
            sort($details);
            $result[] = new Completion($first->label, $first->kind, $class . ': ' . implode(' | ', $details), $first->documentation);
        }

        return $result;
    }

    private function methodCompletion(ReflectionMethod $method): Completion
    {
        return new Completion(
            label: $method->getName(),
            kind: Completion::KIND_MACRO,
            detail: $this->renderer->renderMethod($method),
        );
    }

    private function methodInfo(ReflectionMethod $method): PhpInteropSignature
    {
        return new PhpInteropSignature(
            $this->renderer->renderMethod($method),
            $this->renderer->parameterLabels($method->getParameters()),
            $this->renderer->cleanDoc($method->getDocComment()),
        );
    }

    private function matches(string $candidate, string $prefix): bool
    {
        if ($prefix === '') {
            return true;
        }

        return str_starts_with(strtolower($candidate), strtolower($prefix));
    }

    /**
     * @return list<class-string>
     */
    private function classmap(): array
    {
        if ($this->classmapCache !== null) {
            return $this->classmapCache;
        }

        $this->classmapCache = [];

        $root = $this->projectRoot ?? (getcwd() ?: null);
        if ($root === null) {
            return $this->classmapCache;
        }

        $classmapFile = $root . '/vendor/composer/autoload_classmap.php';
        if (!is_file($classmapFile)) {
            return $this->classmapCache;
        }

        try {
            /** @var mixed $map */
            $map = require $classmapFile;
        } catch (Throwable) {
            return $this->classmapCache;
        }

        if (is_array($map)) {
            /** @var list<class-string> $keys */
            $keys = array_keys($map);
            $this->classmapCache = $keys;
        }

        return $this->classmapCache;
    }
}
