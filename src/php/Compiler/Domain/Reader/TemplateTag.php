<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\PhpClassLike;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;

use function array_map;
use function array_values;
use function is_string;
use function ltrim;
use function preg_replace_callback;
use function str_contains;

/**
 * The type tag of a form in a template. A type that the namespace of the
 * template imports, declares or refers is not known where the macro is used, so
 * the tag names its class. Any other name stays as it is written: `String`, a
 * type that the template itself defines, one that comes later.
 *
 * @internal
 */
final readonly class TemplateTag
{
    public function __construct(
        private GlobalEnvironmentInterface $env,
    ) {}

    public function resolve(mixed $tag): mixed
    {
        if ($tag instanceof PersistentListInterface) {
            return Phel::list(array_values(array_map($this->resolve(...), $tag->toArray())));
        }

        if ($tag instanceof PersistentVectorInterface) {
            return Phel::vector(array_values(array_map($this->resolve(...), $tag->toArray())));
        }

        if (!$tag instanceof Symbol && !is_string($tag)) {
            return $tag;
        }

        $written = $tag instanceof Symbol ? $tag->getFullName() : $tag;
        $resolved = preg_replace_callback(
            '/[^|&?()\s]+/',
            fn(array $match): string => $this->classOf($match[0]) ?? $match[0],
            $written,
        );
        if ($resolved === null || $resolved === $written) {
            return $tag;
        }

        return $tag instanceof Symbol ? Symbol::create($resolved) : $resolved;
    }

    private function classOf(string $name): ?string
    {
        if (str_contains($name, '\\') || str_contains($name, '.')) {
            return null;
        }

        $namespace = $this->env->getNs();
        if (str_contains($name, '/')) {
            $node = $this->env->resolve(Symbol::create($name), NodeEnvironment::empty());

            return match (true) {
                $node instanceof PhpClassNameNode => $node->getAbsolutePhpName(),
                $node instanceof GlobalVarNode => $this->declaredClass($node->getNamespace(), $node->getName()->getName()),
                default => null,
            };
        }

        $import = $this->env->getUseAliases($namespace)[$name] ?? null;
        if ($import instanceof Symbol) {
            return '\\' . ltrim($import->getName(), '\\');
        }

        $referred = $this->env->getRefers($namespace)[$name] ?? null;

        return $this->declaredClass($namespace, $name)
            ?? ($referred instanceof Symbol ? $this->declaredClass($referred->getName(), $name) : null);
    }

    private function declaredClass(string $namespace, string $name): ?string
    {
        $munge = new Munge();
        $class = $munge->encodePhpNs($namespace) . '\\' . $munge->encode($name);

        return PhpClassLike::exists($class) ? '\\' . $class : null;
    }
}
