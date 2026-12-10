<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Transfer\PhpInteropSignature;
use Phel\Shared\Api\Completion;
use ReflectionException;
use ReflectionFunction;
use Throwable;

use function array_key_exists;
use function array_keys;
use function function_exists;
use function get_declared_classes;
use function get_defined_functions;
use function getcwd;
use function interface_exists;
use function is_array;
use function is_file;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 */
final class PhpGlobalSymbolCompleter
{
    /** @var list<class-string>|null */
    private ?array $classmapCache = null;

    public function __construct(
        private readonly ?string $projectRoot,
        private readonly PhpReflectionRenderer $renderer,
    ) {}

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
