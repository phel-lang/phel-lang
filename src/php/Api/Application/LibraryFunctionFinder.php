<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\PhelFnNormalizerInterface;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;

use function file;
use function in_array;
use function is_file;
use function max;
use function mb_strlen;
use function mb_strpos;
use function mb_substr;
use function str_contains;
use function strlen;
use function substr;

/**
 * The functions, macros and special forms that come with Phel.
 *
 * @internal
 */
final class LibraryFunctionFinder
{
    /** @var array<string, array<string, PhelFunction>> by namespace and name, a server asks for each word */
    private array $found = [];

    /**
     * @param list<string> $namespaces       all that have documentation
     * @param string       $packageDirectory where `src/phel/` is
     */
    public function __construct(
        private readonly PhelFnNormalizerInterface $functions,
        private readonly array $namespaces,
        private readonly string $packageDirectory,
    ) {}

    public function find(string $namespace, string $name): ?PhelFunction
    {
        $namespace = FrameworkNamespaces::clojureTarget($namespace) ?? Munge::canonicalNs($namespace);
        if (!in_array($namespace, $this->namespaces, true)) {
            return null;
        }

        $this->found[$namespace] ??= $this->functionsOf($namespace);

        return $this->found[$namespace][$name] ?? null;
    }

    /**
     * Null when no editor can open the file, as inside of `phel.phar`, or when
     * there is none, as for a special form.
     */
    public function locationOf(PhelFunction $function): ?Location
    {
        $file = $this->packageDirectory . '/' . $function->file;
        if ($function->line === 0 || str_contains($file, '://') || !is_file($file)) {
            return null;
        }

        $line = (file($file) ?: [])[$function->line - 1] ?? '';
        // After the head of the form, `(defn trim` or `(defmacro when`.
        $head = (int) mb_strpos($line, ' ');
        $column = $head + max(0, (int) mb_strpos(mb_substr($line, $head), $function->name)) + 1;

        return new Location($file, $function->line, $column, $function->line, $column + mb_strlen($function->name));
    }

    /**
     * @return array<string, PhelFunction>
     */
    private function functionsOf(string $namespace): array
    {
        // The documentation leaves `phel.` out, and lists what is loaded besides.
        $displayed = substr($namespace, strlen(FrameworkNamespaces::PHEL_PREFIX));
        $functions = [];
        foreach ($this->functions->getPhelFunctions([$namespace]) as $function) {
            if ($function->namespace === $displayed) {
                $functions[$function->name] = $function;
            }
        }

        return $functions;
    }
}
