<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel;
use Phel\Api\ApiConfig;
use Phel\Api\Domain\RegistryNamespace;
use Phel\Shared\Api\PhelFunction;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\ScalarCoercion;

use function array_flip;
use function array_map;
use function in_array;
use function max;
use function preg_replace;
use function round;
use function similar_text;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function usort;

/**
 * The similarity search behind `phel doc` (text table and `--format=json`)
 * and the MCP `doc` tool: a function matches when its `namespace/name` is at
 * least 45% similar to the search, best match first.
 *
 * @phpstan-import-type FunctionDoc from ApiFacadeInterface
 *
 * @internal
 */
final class FunctionDocSearch
{
    private const int MIN_SIMILARITY_PERCENT = 45;

    private const string INTEROP_LABEL = 'php';

    /**
     * A short `--ns` name means the bundled `phel.<name>` namespace when one
     * exists: `string` for `phel.string`, the label a match carries.
     *
     * @param list<string> $namespaces
     *
     * @return list<string>
     */
    public static function normalizeNamespaces(array $namespaces): array
    {
        $bundled = ApiConfig::allNamespaces();

        return array_map(
            static fn(string $ns): string => in_array('phel.' . $ns, $bundled, true) ? 'phel.' . $ns : $ns,
            $namespaces,
        );
    }

    /**
     * The namespaces a search loads: the `--ns` names when given; else, when
     * `$alsoNamespaces` names some, the standard library and those; else none,
     * which means the standard library.
     *
     * @param list<string> $namespaces
     * @param list<string> $alsoNamespaces
     * @param list<string> $standardLibrary
     *
     * @return list<string>
     */
    public static function searchedNamespaces(array $namespaces, array $alsoNamespaces, array $standardLibrary): array
    {
        if ($namespaces !== [] || $alsoNamespaces === []) {
            return self::normalizeNamespaces($namespaces);
        }

        return [...$standardLibrary, ...$alsoNamespaces];
    }

    /**
     * @param list<PhelFunction> $phelFunctions
     *
     * @return list<FunctionDoc>
     */
    public function search(array $phelFunctions, string $search): array
    {
        $matches = [];
        $loadedNamespaces = array_flip(array_map(RegistryNamespace::sourceName(...), Phel::getNamespaces()));

        foreach ($phelFunctions as $phelFunction) {
            $fnName = $phelFunction->namespace . '/' . $phelFunction->name;
            $requireNs = $this->requireNamespace($phelFunction->namespace, $loadedNamespaces);
            $percent = $this->similarity($fnName, $phelFunction->name, $search, $this->isProjectNamespace($requireNs));
            if ($search !== '' && $percent < self::MIN_SIMILARITY_PERCENT) {
                continue;
            }

            $matches[] = [(int) round($percent), [
                'namespace' => $phelFunction->namespace,
                'name' => $fnName,
                'requireNs' => $requireNs,
                'require' => $requireNs === null || $requireNs === CompilerConstants::PHEL_CORE_NAMESPACE
                    ? null
                    : sprintf('(:require %s :refer [%s])', $requireNs, $phelFunction->name),
                'signatures' => $phelFunction->signatures,
                'doc' => $phelFunction->doc,
                'description' => preg_replace('/\r?\n/', '', $phelFunction->description) ?? '',
                'example' => ScalarCoercion::toString($phelFunction->meta['example'] ?? null),
                'githubUrl' => $phelFunction->githubUrl,
                'docUrl' => $phelFunction->docUrl,
            ]];
        }

        usort($matches, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        return array_map(static fn(array $match): array => $match[1], $matches);
    }

    /**
     * How close `$search` is to `namespace/name`, or, for a project function
     * when the search names no namespace, to the bare name: `add` finds
     * `app.calc/add` at 100%. Standard library matches keep the `phel doc`
     * scoring, whose short labels (`core/`) already rank them by name.
     */
    private function similarity(string $fnName, string $name, string $search, bool $byBareName): float
    {
        $percent = 0.0;
        similar_text($fnName, $search, $percent);
        if (!$byBareName || str_contains($search, '/')) {
            return $percent;
        }

        $bare = 0.0;
        similar_text($name, $search, $bare);

        return max($percent, $bare);
    }

    private function isProjectNamespace(?string $requireNs): bool
    {
        return $requireNs !== null && !str_starts_with($requireNs, 'phel.');
    }

    /**
     * The `namespace` label drops the `phel.` prefix of the stdlib (`string`
     * for `phel.string`), and a `php/...` special form has nothing to require.
     *
     * @param array<string, int> $loadedNamespaces
     */
    private function requireNamespace(string $label, array $loadedNamespaces): ?string
    {
        if ($label === self::INTEROP_LABEL) {
            return null;
        }

        if ($label === 'core') {
            return CompilerConstants::PHEL_CORE_NAMESPACE;
        }

        $stdlib = 'phel.' . $label;

        return isset($loadedNamespaces[$stdlib]) ? $stdlib : $label;
    }
}
