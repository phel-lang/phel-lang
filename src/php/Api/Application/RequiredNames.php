<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Munge;

use function str_starts_with;
use function strpos;
use function substr;

/**
 * A file that starts with `in-ns` uses the aliases and `:refer`s of the file
 * with the `ns` form.
 *
 * @phpstan-import-type Requires from SymbolExtractor
 *
 * @internal
 */
final readonly class RequiredNames
{
    /**
     * @param string        $ownNamespace with dots
     * @param Requires|null $requires     null when the file has the `ns` form itself
     */
    public function __construct(
        private string $ownNamespace,
        private ?array $requires,
    ) {}

    /**
     * `app\calc/add` and `app.calc/add` name one function. A PHP class stays as it is.
     */
    public function resolve(string $key): string
    {
        if (str_starts_with($key, '\\')) {
            return $key;
        }

        $slash = strpos($key, '/');
        if ($this->requires === null || $slash === false) {
            return Munge::canonicalNs($key);
        }

        $namespace = substr($key, 0, $slash);
        $name = substr($key, $slash + 1);
        $namespace = Munge::canonicalNs($namespace) === $this->ownNamespace
            ? $this->requires['refers'][$name] ?? $namespace
            : $this->requires['aliases'][$namespace] ?? $namespace;

        return Munge::canonicalNs($namespace) . '/' . $name;
    }
}
