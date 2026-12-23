<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Munge;

use function str_starts_with;
use function strpos;
use function substr;

/**
 * A file that starts with `in-ns` uses the aliases, `:refer`s and imports of the
 * file with the `ns` form.
 *
 * @internal
 */
final readonly class RequiredNames
{
    /**
     * @param string                                                                                                     $ownNamespace with dots
     * @param array{aliases: array<string, string>, refers: array<string, string>, imports?: array<string, string>}|null $requires     null when the file has the `ns` form itself
     */
    public function __construct(
        private string $ownNamespace,
        private ?array $requires,
    ) {}

    /**
     * `app\calc/add` and `app.calc/add` name one function. `\app\shapes\Point`
     * stays as it is, and an imported name becomes such a class.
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
        if (Munge::canonicalNs($namespace) !== $this->ownNamespace) {
            return Munge::canonicalNs($this->requires['aliases'][$namespace] ?? $namespace) . '/' . $name;
        }

        return $this->requires['imports'][$name] ?? Munge::canonicalNs($this->requires['refers'][$name] ?? $namespace) . '/' . $name;
    }
}
